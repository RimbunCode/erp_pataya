<?php

namespace App\Traits;

use App\Events\Core\AuditableModelSaved;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\FormatingSeries;
use App\Models\Core\Log;
use App\Models\Core\ModelConnection;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use App\Models\Model;
use App\Models\User\Permission;
use App\Services\Asset\MovedAssetNames;
use App\Services\Core\BufferedAttachmentService;
use App\Services\Core\Connection\ConnectionAccess;
use App\Services\Core\Connection\RelationPanelService;
use App\Services\Core\DataTable\Group\GroupLevels;
use App\Services\Finances\Posting\AccountPanel\PanelSourceRegistry;
use App\Services\Finances\Posting\AccountPanel\PostedAccountPanel;
use App\Services\Finances\Tax\TaxBreakdownPanel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\Uid\Ulid;

/**
 * @method static void dataTable(\Illuminate\Http\Request $request)
 * @method void dataTable(\Illuminate\Http\Request $request)
 */
trait DataTable {
    use HasExampleData;

    public const DOCUMENT_META_DEFER_GROUP = 'documentMeta';

    /**
     * Kolom sort default untuk halaman List/DataTable (dibaca
     * DataTableScope::addDataTable() sebagai fallback saat request tidak
     * kirim `?sort=`). Null berarti pakai default macro ('created_at').
     * Override di model yang butuh kolom lain lebih representatif sebagai
     * urutan kronologis transaksi (mis. `transaction_date` di GeneralLedger/
     * StockLedgerEntry, di mana created_at bisa beda dari waktu transaksi
     * sebenarnya -- lihat Requirement 2.4 spec event-listener-migration-phase-3).
     */
    protected static ?string $defaultSortColumn = null;

    public static function getDefaultSortColumn(): string {
        return static::$defaultSortColumn ?? 'created_at';
    }

    /**
     * Group default (bertingkat) halaman List/DataTable -- dibaca
     * DataTableScope sebagai fallback saat request TIDAK mengirim param `group`
     * sama sekali. Model mengaturnya dgn mendeklarasikan di kelas model-nya
     * sendiri, salah satu dari tiga bentuk:
     *
     *     protected static array|string|null $defaultGroups = 'account_type';
     *     protected static array|string|null $defaultGroups = ['category', 'status'];
     *     protected static array|string|null $defaultGroups = [
     *         ['column' => 'order_date', 'granularity' => 'month'],
     *         'status',
     *     ];
     *
     * Urutan = urutan nesting (level pertama = terluar), maks 4 level. Tiap
     * kolom harus `groupable: true` di $configColumns -- kalau tidak, level itu
     * diabaikan diam-diam. Sengaja TIDAK dideklarasikan sbg properti trait
     * (beda dgn $defaultSortColumn): PHP fatal saat kelas yg `use` trait
     * mendeklarasi ulang properti statis trait dgn nilai berbeda.
     *
     * @return list<array{column: string, granularity: mixed, range: mixed}>
     */
    public static function getDefaultGroups(): array {
        return \property_exists(static::class, 'defaultGroups')
            ? GroupLevels::normalize(static::$defaultGroups)
            : [];
    }

    /**
     * Kolom pencarian teks bebas (Search Bar) halaman List/DataTable -- dibaca
     * DataTableScope::addDataTable() sebagai kolom yang dicari saat user
     * mengetik teks bebas (chip "Cari"). Model mengaturnya dgn mendeklarasikan
     * di kelas model-nya sendiri, mendukung dot-notation relasi:
     *
     *     protected static array $searchScope = ['code', 'customer.name'];
     *
     * Kosong (tidak dideklarasikan) berarti FE fallback ke Kolom tampil ∩
     * searchable ∩ bertipe string level-atas. Backend hanya men-share entri
     * yang lolos sanitasi (DataTableScope::sanitizeSearchScope() -- ter-resolve,
     * searchable, tipe akhir string); entri lain dibuang diam-diam. Sengaja
     * TIDAK dideklarasikan sbg properti trait (pola sama dgn
     * $defaultGroups): PHP fatal saat kelas yg `use` trait mendeklarasi
     * ulang properti statis trait dgn nilai berbeda.
     *
     * @return list<string>
     */
    public static function getSearchScope(): array {
        return \property_exists(static::class, 'searchScope') ? static::$searchScope : [];
    }

    public function initializeDataTable() {
        $this->mergeCasts([
            'have_transactions' => 'boolean',
        ]);
    }

    public static function bootDataTable() {
        self::saved(function ($model) {
            if (! $model->deleted_at) {
                return;
            }
            ModelConnection::where(column: function ($query) use ($model) {
                $query->where(function ($query) use ($model) {
                    $query->where('model_type', \get_class($model));
                    $query->where('model_id', $model->id);
                });
                $query->orWhere(function ($query) use ($model) {

                    $query->where('reference_type', \get_class($model));
                    $query->where('reference_id', $model->id);
                });
            })
                ->update([
                    'deleted_at' => now(),
                ]);
        });

        static::created(function ($model) {
            // Log model sendiri: skip TOTAL (audit dispatch DAN attachment check).
            // Log::create() dipanggil dari dalam RecordAuditLog listener (event
            // AuditableModelSaved, queue sync di test) — tanpa early return ini,
            // request yang masih bind `buffered_assignees` (dari flow model lain
            // yang sedang dibuat) akan lolos ke BufferedAttachmentService::attach(),
            // yang bisa membuat Todo baru → Todo::created() dispatch event lagi →
            // Log::create() lagi → rekursi tak henti antara Log dan Todo.
            if (get_class($model) === Log::class) {
                return;
            }

            // Audit log: dispatch event untuk semua model DataTable lainnya.
            // Tercatat juga saat tidak ada user terautentikasi (mis. seeder/
            // artisan/job) -- RecordAuditLog listener pakai Auth::id() (null-safe),
            // Log::user_id nullable, FE (Log::code()/activityText() accessor)
            // sudah fallback "System"/:user -> 'System' saat user null.
            //
            // CATATAN (2026-09-02): percobaan sebelumnya menghapus guard ini
            // TAPI tetap memanggil loadRelations()/fresh() untuk snapshot data
            // menyebabkan cache relasi $model ter-mutasi prematur (atau
            // instance fresh() beda state dari $model asli) -- merusak business
            // logic lain yang baca relasi $model yang SAMA setelahnya (lihat
            // riwayat commit, [[project_audit_log_auth_guard_revert]]). Fix di
            // sini: HANYA panggil loadRelations() saat authenticated (jalur yang
            // sudah stabil/teruji, tidak diubah). Saat tidak authenticated,
            // snapshot pakai getAttributes() mentah (kolom DB polos, zero query
            // relasi, zero sentuh cache) -- trade-off: log tanpa-auth tidak
            // memuat nama relasi (mis. nama customer), hanya kolom FK id.
            $keys = $model->logableFields();
            if (Auth::id()) {
                $model->loadRelations();
                $dataAfter = \array_replace(
                    \array_fill_keys($keys, null),
                    \array_intersect_key($model->toArray(), array_flip($keys)),
                );
            } else {
                $dataAfter = \array_replace(
                    \array_fill_keys($keys, null),
                    \array_intersect_key($model->getAttributes(), array_flip($keys)),
                );
            }
            event(new AuditableModelSaved($model, 'created', dataAfter: $dataAfter));

            if (! app()->bound('request')) {
                return;
            }
            // Jangan attach ke entitas attachment itu sendiri. File use DataTable;
            // tanpa guard ini, membuat File saat request punya `files`/`filesId`
            // akan memicu attach → uploadFile → buat File lagi → rekursi tak henti.
            if ($model instanceof File) {
                return;
            }
            // Model bisa opt-out dari auto-attach dengan $skipAttachmentOnCreate = true.
            if (property_exists($model, 'skipAttachmentOnCreate') && $model->skipAttachmentOnCreate) {
                return;
            }
            $request = request();
            if (
                ! $request->hasAny(['buffered_tags', 'buffered_files', 'filesId', 'buffered_assignees'])
                && ! $request->hasFile('files')
            ) {
                return;
            }
            BufferedAttachmentService::attach($model, $request);
        });

        static::updated(function ($model) {
            // Guard: skip Log model sendiri (anti-rekursi), dan skip jika
            // dataBefore kosong — artinya model tidak di-update lewat
            // fillForUpdate() yang memanggil recordLogs() untuk snapshot.
            // Tidak lagi skip semata karena tidak authenticated -- lihat
            // catatan lengkap di hook created() di atas.
            if (get_class($model) === Log::class || ! $model->dataBefore) {
                return;
            }
            $keys = $model->logableFields();
            if (Auth::id()) {
                $model->loadRelations();
                $dataAfter = \array_replace(
                    \array_fill_keys($keys, null),
                    \array_intersect_key($model->toArray(), array_flip($keys)),
                );
            } else {
                $dataAfter = \array_replace(
                    \array_fill_keys($keys, null),
                    \array_intersect_key($model->getAttributes(), array_flip($keys)),
                );
            }
            event(new AuditableModelSaved(
                $model,
                'updated',
                dataBefore: \array_replace(
                    \array_fill_keys($keys, null),
                    \array_intersect_key($model->dataBefore, array_flip($keys)),
                ),
                dataAfter: $dataAfter,
            ));
        });
    }

    public function fillForUpdate(array $attributes, bool $fillOnly = false) {
        $this->recordLogs();

        $this->fill($attributes);
        if ($fillOnly) {
            return $this;
        }

        if ($this->isDirty()) {
            $this->fireModelEvent('saving', true);
            $this->fireModelEvent('updating', true);
        }

        return $this->save();
    }

    public function logForCreated() {
        if (get_class($this) == Log::class) {
            return;
        }
        $this->loadRelations();
        $keys            = $this->logableFields();
        $this->dataAfter = \array_replace(
            \array_fill_keys($keys, null),
            \array_intersect_key($this->toArray(), array_flip($keys)),
        );
        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->getKey(),
            'loggable_type' => get_class($this),
            'action'        => 'created',
            'activity'      => [
                'en' => ':user created this',
                'id' => ':user telah membuat ini',
            ],
            'data_before' => $this->dataBefore ?? null,
            'data_after'  => $this->dataAfter,
        ]);
    }

    public function logForUpdated() {
        if (get_class($this) == Log::class) {
            return;
        }
        if (! $this->dataBefore) {
            return;
        }
        $this->loadRelations();
        $keys            = $this->logableFields();
        $this->dataAfter = \array_replace(
            \array_fill_keys($keys, null),
            \array_intersect_key($this->toArray(), array_flip($keys)),
        );
        $this->dataBefore = \array_replace(
            \array_fill_keys($keys, null),
            \array_intersect_key($this->dataBefore, array_flip($keys)),
        );

        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->getKey(),
            'loggable_type' => get_class($this),
            'action'        => 'updated',
            'activity'      => [
                'en' => ':user updated this',
                'id' => ':user memperbarui ini',
            ],
            'data_before' => $this->dataBefore,
            'data_after'  => $this->dataAfter,
        ]);
    }

    public function logForDeleted() {
        if (get_class($this) == Log::class) {
            return;
        }
        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->getKey(),
            'loggable_type' => get_class($this),
            'action'        => 'deleted',
            'activity'      => [
                'en' => ':user deleted this',
                'id' => ':user menghapus ini',
            ],
        ]);
    }

    public function logForRestore() {
        if (get_class($this) == Log::class) {
            return;
        }
        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->id,
            'loggable_type' => get_class($this),
            'action'        => 'restored',
            'activity'      => [
                'en' => ':user restored this',
                'id' => ':user mengembalikan ini',
            ],
        ]);
    }

    public function logForSubmitted() {
        if (get_class($this) == Log::class) {
            return;
        }

        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->id,
            'loggable_type' => get_class($this),
            'action'        => 'submitted',
            'activity'      => [
                'en' => ':user submitted this',
                'id' => ':user telah mengajukan ini',
            ],
        ]);
    }

    public function logForCancelled() {
        if (get_class($this) == Log::class) {
            return;
        }
        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->id,
            'loggable_type' => get_class($this),
            'action'        => 'cancelled',
            'activity'      => [
                'en' => ':user canceled this',
                'id' => ':user telah membatalkan',
            ],
        ]);
    }

    public function logForAmended() {
        if (get_class($this) == Log::class) {
            return;
        }
        Log::create([
            'user_id'       => Auth::user()->id,
            'loggable_id'   => $this->id,
            'loggable_type' => get_class($this),
            'action'        => 'amended',
            'activity'      => [
                'en' => ':user amended this',
                'id' => ':user telah mengembalikan ini',
            ],
        ]);
    }

    private array $dataBefore = [];

    private function recordLogs(): void {
        $this->loadRelations();
        $this->dataBefore = $this->toArray();
    }

    protected function getDefaultLogableField(array $except = []) {
        $except = array_merge($except, ['id', 'created_at', 'updated_at']);
        if ($this->exists) {
            $keys = array_keys($this->toArray());
        } else {
            $keysRelations = [];
            foreach (static::loadRelationsOnShow() ?? [] as $key => $value) {
                if (\is_int($key)) {
                    $keysRelations[] = $value;

                    continue;
                }
                $keysRelations[] = $key;
            }
            $keys = array_merge(
                Schema::getColumnListing($this->getTable()),
                array_keys($this->attributesToArray()),
                $keysRelations,
            );
        }

        return array_values(array_diff($keys, $except));
    }

    public function logableFields() {
        return $this->getDefaultLogableField();
    }

    /**
     * Eager load relations on the model.
     *
     * @param  array|string  $relations
     * @return $this
     */
    public function loadRelations($relations = [], bool $withTrashed = false) {
        $toLoad = $this->preloadRelationsInBatch(static::getRelationKeys(false, $relations), $withTrashed);

        if (! $withTrashed) {
            $this->load($toLoad);
            MovedAssetNames::apply($this);

            return;
        }

        // withTrashed: relasi ber-SoftDeletes tetap dimuat walau record-nya sudah
        // dihapus, agar Show/Edit tidak kehilangan nama relasi historis dan bisa
        // menandai (via deleted_at) bahwa data terkait sudah tidak aktif. Dilewati
        // untuk relasi yang method-nya sendiri sudah memanggil withTrashed() —
        // pola sama seperti DataTableScope::relationDefinesOwnWithTrashed().
        foreach ($toLoad as $key => $relation) {
            $relationName = \is_int($key) ? $relation : $key;
            if (! \method_exists($this, $relationName) || $this->relationDefinesOwnWithTrashed($relationName)) {
                $this->load([$key => $relation]);

                continue;
            }

            $this->load([$relationName => function ($relationQuery) {
                $relatedModel = $relationQuery instanceof Relation
                    ? $relationQuery->getRelated()
                    : $relationQuery->getModel();
                if (\in_array(SoftDeletes::class, class_uses_recursive($relatedModel))) {
                    $relationQuery->withTrashed();
                }
            }]);
        }
        MovedAssetNames::apply($this);
    }

    /**
     * Kait bagi model yang punya beberapa relasi ke tabel yang sama (mis. akun asal dan akun tujuan): model memuat
     * relasi itu sekaligus dalam satu query, mengisinya lewat `setRelation`, lalu mengembalikan sisa relasi yang
     * masih harus dimuat. Bawaannya tidak mengubah apa pun.
     *
     * @param  array<int|string, mixed>  $toLoad
     * @return array<int|string, mixed>
     */
    protected function preloadRelationsInBatch(array $toLoad, bool $withTrashed): array {
        return $toLoad;
    }

    /**
     * True bila method relasi sudah memanggil withTrashed() sendiri di source-nya
     * — loadRelations(withTrashed: true) tidak boleh ikut campur di relasi ini.
     */
    private function relationDefinesOwnWithTrashed(string $relationName): bool {
        if (! \method_exists($this, $relationName)) {
            return false;
        }

        try {
            $reflection = new \ReflectionMethod($this, $relationName);
            $file       = $reflection->getFileName();
            if ($file === false) {
                return false;
            }
            $lines = \array_slice(\file($file), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1);

            return \str_contains(\implode('', $lines), 'withTrashed');
        } catch (\ReflectionException) {
            return false;
        }
    }

    /**
     * Berikan nama module untuk model ini
     *
     * @var string
     */
    // protected static string|null $module;
    /**
     * @var string
     */
    // protected static string|null $alias;
    /**
     * Custom permissions for this model
        select,
        read,
        write,
        create,
        delete,
        submit,
        cancel,
        amend,
        print,
        import,
        export,
        share,
     * @return string[]
     */
    final protected static function permissions(): array {
        return [
            'select',
            'read',
            'write',
            'create',
            'delete',
            'import',
            'export',
            'share',
        ];
    }

    /**
     * Permission key tambahan khusus model ini, di luar key standar dari
     * permissions(). Override di model, JANGAN override permissions()
     * itu sendiri (final, agar key standar tidak bisa hilang tak sengaja).
     *
     * @return string[]
     */
    protected static function extraPermissions(): array {
        return [];
    }

    private static function getShortName() {
        return substr(static::class, strrpos(static::class, '\\') + 1);
    }

    private static function getModule() {
        $shortName = static::getShortName();
        // Hapus prefix "App\Models\"
        $trimmed = str_replace('App\\Models\\', '', static::class);

        // Hapus bagian terakhir dari namespace (shortName)
        $list = explode('\\', $trimmed);
        array_pop($list); // Menghapus elemen terakhir

        $module = implode('\\', $list);

        return $module ?: null;
    }

    public static function initPermissions() {
        $tableName = static::getTableName();
        $nameModel = Str::afterLast(static::class, '\\');
        $alias     = static::$alias ??
            \ucwords(str_replace(['_', '-'], ' ', Str::snake($nameModel)));
        $module = static::$module ?? Str::afterLast(Str::beforeLast(static::class, '\\' . $nameModel), '\\');
        if (! $module) {
            \print_r("\e[39m" . static::class . " \e[91m(Module name not found) \e[39m" . \PHP_EOL);

            return;
        }

        // Add is_example column for example data system (Requirement 8.1)
        if (! Schema::hasColumn($tableName, 'is_example')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->boolean('is_example')->default(false);
                $table->index('is_example');
            });
        }
        if ((static::$is_submitable ?? false) || (static::$generateCodeSeries ?? false)) {
            FormatingSeries::ensureFor(static::class, $alias, static::$defaultFormatCode ?? '@[iiii]');
            if (! Schema::hasColumn($tableName, 'code')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('code')->unique();
                });
            }
        }
        if (static::$is_submitable ?? false) {
            if (! Schema::hasColumn($tableName, 'branch_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignUlid('branch_id')->nullable()->references('id')->on('branches')->nullOnDelete();
                });
            }

            if (! Schema::hasColumn($tableName, 'status')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->json('status')->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'created_by_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignUlid('created_by_id')->references('id')->on('users')->restrictOnDelete();
                });
            }
            if (! Schema::hasColumn($tableName, 'submitted_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->timestamp('submitted_at')->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'canceled_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->timestamp('canceled_at')->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'revision_number')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedTinyInteger('revision_number')->default(0);
                });
            }
            if (! Schema::hasColumn($tableName, 'amended_from_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->foreignUlid('amended_from_id')->nullable()->references('id')->on($tableName)->nullOnDelete();
                });
            }
            if (! Schema::hasColumn($tableName, 'additional_data')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->json('additional_data')->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'submitted_format')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('submitted_format')->nullable();
                });
            }

            if (Schema::hasColumn($tableName, 'have_transactions')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('have_transactions');
                });
            }
        } else {
            if (app()->isLocal()) {
                // if (Schema::hasColumn($tableName, 'created_by_id')) {
                //   Schema::table($tableName, function (Blueprint $table) {
                //     $table->dropColumn('created_by_id');
                //   });
                // }
                if (Schema::hasColumn($tableName, 'submitted_at')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('submitted_at');
                    });
                }
                if (Schema::hasColumn($tableName, 'canceled_at')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('canceled_at');
                    });
                }
                if (Schema::hasColumn($tableName, 'revision_number')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('revision_number');
                    });
                }

                if (Schema::hasColumn($tableName, 'amended_from_id')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('amended_from_id');
                    });
                }
                if (Schema::hasColumn($tableName, 'additional_data')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('additional_data');
                    });
                }
                if (Schema::hasColumn($tableName, 'submitted_format')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('submitted_format');
                    });
                }
            }

            if (! Schema::hasColumn($tableName, 'have_transactions')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->boolean('have_transactions')->default(false);
                });
            }
        }
        if (static::$is_tree_view ?? false) {
            if (! Schema::hasColumn($tableName, 'parent_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->foreignUlid('parent_id')->nullable()->references('id')->on($tableName)->nullOnDelete();
                });
            }
            if (! Schema::hasColumns($tableName, ['lft', 'rgt', 'depth'])) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedInteger('lft')->default(0);
                    $table->unsignedInteger('rgt')->default(0);
                    $table->unsignedInteger('depth')->default(0);
                    $table->index('lft', 'lft_index');
                    $table->index('rgt', 'rgt_index');
                    $table->index('depth', 'depth_index');
                    $table->index(['depth', 'lft'], 'idx_depth_lft');
                    $table->index(['parent_id', 'lft'], 'idx_parent_lft');
                });
            }
        } else {
            if (app()->isLocal()) {
                if (Schema::hasColumn($tableName, 'parent_id')) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropColumn('parent_id');
                    });
                }
                if (Schema::hasColumns($tableName, ['lft', 'rgt', 'depth'])) {
                    Schema::table($tableName, function (Blueprint $table) {
                        $table->dropIndex('lft_index');
                        $table->dropIndex('rgt_index');
                        $table->dropIndex('depth_index');
                        $table->dropIndex('idx_depth_lft');
                        $table->dropIndex('idx_parent_lft');
                        $table->dropColumn(['lft', 'rgt', 'depth']);
                    });
                }
            }
        }

        Permission::withoutGlobalScope('exclude_example_data')
            ->updateOrCreate([
                'model' => static::class,
            ], [
                'module'      => $module,
                'name'        => Str::plural($alias),
                'route'       => Str::plural(Str::camel($nameModel)),
                'permissions' => [
                    ...((static::$is_submitable ?? false) ? [...static::permissions(), 'submit', 'cancel', 'amend', 'print'] : static::permissions()),
                    ...static::extraPermissions(),
                ],
                'is_submitable'      => (static::$is_submitable ?? false),
                'allow_only_creator' => (static::$allow_only_creator ?? static::$is_submitable ?? false),
                'ignore_permission'  => (static::$ignorePermission ?? false),
            ]);
        print_r("\e[39m" . static::class . " \e[92m(SUCCESS) \e[39m" . \PHP_EOL);
    }

    /**
     * Apakah halaman show model ini memuat panel "Rincian Pajak" (deferred prop `taxBreakdown`). Ditimpa oleh
     * Sales/Purchase Invoice.
     */
    public static function hasTaxBreakdownPanel(): bool {
        return false;
    }

    public function showDetail() {
        $this->markAsShowContext();

        if (static::$is_submitable ?? false) {
            Inertia::share([
                'prints' => Inertia::defer(
                    fn () => PrintTemplate::where('model', static::class)->get(),
                ),
                'emailTemplates' => Inertia::defer(
                    fn () => EmailTemplate::where('model', static::class)->get(),
                ),
            ]);
        }
        // Panel baca-saja "Akun pencatatan" (Finance Fase 2, Task 12.4): hanya untuk dokumen yang diposting engine, dan
        // hanya ikut respons halaman show (yang sudah lolos otorisasi), tidak lewat endpoint terpisah.
        // Cek statis dulu agar model lain tidak me-resolve PostedAccountPanel beserta dependensinya dari container.
        if (app(PanelSourceRegistry::class)->handles(static::class)) {
            Inertia::share([
                'postedAccounts' => Inertia::defer(
                    fn () => app(PostedAccountPanel::class)->build($this),
                    'postedAccounts',
                ),
            ]);
        }
        // Panel baca-saja "Rincian Pajak" (Finance Fase 3, Task 8.2): hanya model yang menyatakannya (invoice), ikut
        // respons halaman show yang sudah lolos otorisasi.
        if (static::hasTaxBreakdownPanel()) {
            Inertia::share([
                'taxBreakdown' => Inertia::defer(
                    fn () => app(TaxBreakdownPanel::class)->build($this),
                    'taxBreakdown',
                ),
            ]);
        }
        Inertia::share([
            'translateKey' => $this->translateKey ?? null,
            'connections'  => Inertia::defer(
                function () {
                    $data = \collect(
                        ModelConnection::search(static::class, $this->getKey())
                            ->get()
                            ->toArray(),
                    )
                        // Baris audit memakai reference_type penanda bebas
                        // (mis. 'sync', 'mark_done'), bukan nama kelas model.
                        // Tanpa filter ini `new $reference_type` di bawah melempar Error.
                        ->filter(fn ($connection) => is_subclass_of($connection['reference_type'] ?? '', Model::class))
                        ->groupBy('reference_type')
                        ->map(function ($connections) {
                            $reference_type = $connections[0]['reference_type'];
                            $model          = new $reference_type;
                            $nameModel      = isset($model->connectionTitleKey)
                                ? __($model->connectionTitleKey)
                                : Str::title(Str::replace('_', ' ', Str::snake(value: $model->getNameClass())));
                            $connections = $connections->unique('reference_id');
                            // Semua dokumen terhubung disebut; yang tidak bisa dibuka hanya membawa namanya.
                            $openable = array_flip(app(ConnectionAccess::class)->openableIds($reference_type, $connections->pluck('reference_id')->all()));

                            return [
                                'reference_type' => $reference_type,
                                'model'          => $nameModel,
                                'count'          => count($connections),
                                'route'          => Str::plural($model->getNameClass()) . '.index',
                                'query'          => [],
                                'items'          => $connections->values()->map(function ($connection) use ($openable) {
                                    if (! isset($openable[$connection['reference_id']])) {
                                        return [...Arr::only($connection, ['id', 'reference_type', 'reference_id', 'reference_display']), 'can_open' => false];
                                    }
                                    $model = new $connection['reference_type'];

                                    return [
                                        ...((array) $connection),
                                        'can_open' => true,
                                        'route'    => Str::plural($model->getNameClass()) . '.show',
                                    ];
                                }),
                            ];
                        })
                        ->values();

                    return $data;
                    // return \array_map
                    // ->map(function ($connection) {
                    //   $model = new $connection->reference_type;
                    //   return [
                    //     ...((array) $connection),
                    //     'model' => $model->getNameClass(),
                    //     'route' => Str::plural($model->getNameClass()).".index",
                    //     'query' => []
                    //   ];
                    //   });
                },
            ),
            // Panel relasi berkolom (spec document-relation-panels). Grup defer
            // sendiri, terpisah dari `connections` di atas: tree sidebar tetap
            // ringan dan kedua fitur bisa gagal independen. Hanya untuk turunan
            // AppModelsModel; User memakai trait ini tanpa turunan Model, jadi
            // tidak ada prop (dan tidak ada request tambahan) untuknya.
            ...($this instanceof Model ? [
                'relationPanels' => Inertia::defer(
                    fn () => app(RelationPanelService::class)->build($this),
                    'relationPanels',
                ),
            ] : []),
            // Empat prop sidebar ringan (logs, tags, attachments, assignees) satu grup defer = satu request
            // (V-19). connections, relationPanels, postedAccounts, dan taxBreakdown tetap grup sendiri agar yang
            // berat tidak menahan yang ringan dan bisa gagal sendiri.
            'logs' => Inertia::defer(
                fn () => Log::with('user')
                    ->where('loggable_type', static::class)
                    ->where('loggable_id', operator: $this->id)
                    ->orderByDesc('created_at')
                    ->get(),
                self::DOCUMENT_META_DEFER_GROUP,
            ),
            // Konteks dokumen utk autocomplete mention di Comments: dikirim balik ke
            // users.index supaya kandidat dibatasi ke user yang boleh membaca dokumen ini.
            'mentionContext' => [
                'model' => static::class,
                'id'    => $this->id,
            ],
            'tags' => Inertia::defer(
                fn () => $this->tags()->get(['id', 'name']),
                self::DOCUMENT_META_DEFER_GROUP,
            ),
            'attachments' => Inertia::defer(
                fn () => $this->files()->get(['id', 'name']),
                self::DOCUMENT_META_DEFER_GROUP,
            ),
            'assignees' => Inertia::defer(
                fn () => Todo::where('reference_type', static::class)
                    ->where('reference_id', $this->id)
                    ->with('allocatedTo:id,type,name')
                    ->get(['id', 'allocated_to_id', 'status', 'type'])
                    ->map(fn ($todo) => [
                        'id'              => $todo->id,
                        'allocated_to_id' => $todo->allocated_to_id,
                        'type'            => $todo->type?->value,
                        'name'            => $todo->allocatedTo?->name,
                        'status'          => $todo->status,
                    ]),
                self::DOCUMENT_META_DEFER_GROUP,
            ),
        ]);
    }

    public function logs() {
        return $this->morphMany(Log::class, 'loggable');
    }

    public function tags() {
        return $this->morphToMany(Tag::class, 'taggable')
            ->whereNull('taggables.deleted_at');
    }

    public function files() {
        return $this->morphToMany(File::class, 'fileable')
            ->whereNull('fileables.deleted_at');
    }

    public function syncRelationData(string $relation, array $data): void {
        // Pastikan payload relation tersedia, contoh: $data['items'].
        if (! isset($data[$relation]) || ! \is_array($data[$relation])) {
            return;
        }

        $rows = $data[$relation];
        // Ambil id yang valid ULID dari payload untuk menandai record existing.
        $existingIds = array_values(array_filter(
            array_column($rows, 'id'),
            fn ($id) => Ulid::isValid((string) $id),
        ));

        $relationQuery = $this->{$relation}();
        // Jika tidak ada id existing pada payload, hapus semua detail relation.
        // Jika ada, hapus hanya detail yang id-nya tidak ikut terkirim.
        if (empty($existingIds)) {
            $relationQuery->delete();
        } else {
            $relationQuery->whereNotIn('id', $existingIds)->delete();
        }

        // Hook formatter per relation, contoh `fillItemRelations` untuk `items`.
        $fillRelationMethod = 'fill' . Str::studly(Str::singular($relation)) . 'Relations';
        foreach ($rows as $row) {
            if (! \is_array($row)) {
                continue;
            }

            if (method_exists($this, $fillRelationMethod)) {
                $row = $this->{$fillRelationMethod}($row);
            } elseif (method_exists($this, 'fillItemRelations')) {
                $row = $this->fillItemRelations($row);
            }

            // Jika id valid ULID maka update, jika tidak maka create data baru.
            if (isset($row['id']) && Ulid::isValid((string) $row['id'])) {
                $relationQuery->find($row['id'])?->update($row);

                continue;
            }

            $relationQuery->create($row);
        }
    }

    /**
     * Summary of checkPermission
     *
     * @param  string|string[]  $action
     * @return bool
     */
    public function checkPermission($action, int $level = 0) {
        return static::_checkPermission($action, $level);
    }

    public static function ignoresPermission(): bool {
        return (bool) (static::$ignorePermission ?? false);
    }

    /**
     * Summary of _checkPermission
     *
     * @param  string|string[]  $action
     * @return bool
     */
    public static function _checkPermission(array|string $action, int $level = 0) {
        $permissions      = Session::get('permissions');
        $modelPermissions = $permissions[static::class] ?? null;
        $levelPermissions = $modelPermissions[$level] ?? null;
        if ($levelPermissions === null) {
            abort(403);
        }

        // Izin paling longgar menang (keputusan pemilik produk 11 Desember 2026): hasil `true` (dibatasi ke dokumen
        // buatan sendiri) hanya bila SEMUA entri yang memberi aksi bersifat only_creator. Satu entri tanpa only_creator
        // yang memberi aksi membuat hasilnya `false`, apa pun urutan barisnya. Sama dengan PermissionChecker::isOnlyCreator().
        $allowed     = false;
        $onlyCreator = true;
        foreach ($levelPermissions as $levelPermission) {
            $check = \is_array($action)
                ? \array_any($action, fn ($value) => $levelPermission['permissions'][$value] ?? false)
                : ($levelPermission['permissions'][$action] ?? false);

            if (! $check) {
                continue;
            }

            $allowed = true;
            if (! $levelPermission['only_creator']) {
                $onlyCreator = false;
            }
        }
        if (! $allowed) {
            abort(403);
        }

        return $onlyCreator;
    }
}
