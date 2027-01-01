<?php

namespace App\Traits;

use App\Casts\FormStatusCast;
use App\Casts\FormStatusesCast;
use App\Casts\Json;
use App\Enums\FormStatus;
use App\Models\Core\ModelConnection;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\CommandSearchIndexService;
use App\Services\Core\DataTable\Template\ExpressionSql;
use App\Services\Core\DataTable\Template\TemplateDependencyExtractor;
use App\Services\Core\DataTableColumnSelector;
use App\Services\Core\DataTableConfigCache;
use App\Services\Core\HaveTransactionsSyncService;
use App\Utils;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait LinkModel {
    protected $defaultConfigColumns = [];

    /**
     * Menandai instance ini sedang diserialize sbg model ROOT halaman show.
     * Attribute canUpdate/disabledOn HANYA di-append (lih. getAppends())
     * ketika flag ini true — di-set via markAsShowContext(), dipanggil dari
     * DataTable::showDetail() (titik generic dilalui semua controller show()).
     */
    protected bool $isShowContext = false;

    public function markAsShowContext(): static {
        $this->isShowContext = true;

        return $this;
    }

    protected static function bootLinkModel() {
        static::addGlobalScope(new DataTableScope);

        static::saved(function (EloquentModel $model): void {
            app(HaveTransactionsSyncService::class)->syncFromModel($model);
            app(CommandSearchIndexService::class)->syncFromModel($model);
        });

        static::deleted(function (EloquentModel $model): void {
            app(HaveTransactionsSyncService::class)->syncFromModel($model);
            app(CommandSearchIndexService::class)->syncFromModel($model);
        });

        if (\in_array(SoftDeletes::class, \class_uses_recursive(static::class), true)) {
            static::restored(function (EloquentModel $model): void {
                app(HaveTransactionsSyncService::class)->syncFromModel($model);
                app(CommandSearchIndexService::class)->syncFromModel($model);
            });
        }

        static::deleting(function (EloquentModel $model): void {
            if (! config('have_transactions.enforce_delete_guard', true)) {
                return;
            }

            if (($model->canDelete ?? true) === true) {
                return;
            }

            throw ValidationException::withMessages([
                'delete' => 'Data tidak dapat dihapus karena sudah memiliki transaksi atau status tidak mengizinkan.',
            ]);
        });
    }

    public function initializeLinkModel() {
        $this->defaultConfigColumns = array_merge([
            'is_example' => [
                'ignore' => true,
            ],
            'created_at' => [
                'titleTrans' => 'core.form.created_at',
            ],
            'updated_at' => [
                'titleTrans' => 'core.form.updated_at',
            ],
            'deleted_at' => [
                'titleTrans'  => 'core.form.deleted_at',
                'forceSelect' => true,
            ],
            'canceled_at' => [
                'titleTrans' => 'core.form.canceled_at',
            ],
            'submitted_at' => [
                'titleTrans' => 'core.form.submitted_at',
            ],
            'logs' => [
                'titleTrans' => 'core.form.logs',
                'filter'     => [
                    'type' => 'comment',
                ],
            ],
            'tags' => [
                'titleTrans' => 'core.form.tags',
            ],
            'files' => [
                'titleTrans' => 'core.form.files',
            ],
            'have_transactions' => [
                'ignore' => true,
            ],
            'submitted_format' => [
                'ignore' => true,
            ],
            'createdBy' => [
                'titleTrans' => 'core.form.created_by',
                'groupable'  => true,
            ],
            'status' => [
                'titleTrans' => 'core.form.status',
                'width'      => 'minimum',
                'valueTrans' => 'status',
                // Kolom `status` (Submitable: array FormStatus; non-Submitable:
                // FormStatus tunggal / string) selalu jadi opsi "Group by".
                // Config ini hanya berlaku utk model yg tabelnya punya kolom
                // `status`; tipe tak didukung (json/mixed) ditolak DataTableScope.
                // Model bisa menonaktifkan via $configColumns
                // (`'status' => ['groupable' => false]`).
                'groupable' => true,
            ],
            'branch' => [
                'titleTrans' => 'core.branch.branch',
                'groupable'  => true,
            ],
            // Flag aktif/nonaktif master data (Item, Customer, Supplier, Role, Branch,
            // Account, Desk, dst) -- kardinalitas 2, selalu boolean.
            'is_disabled' => [
                'groupable' => true,
            ],
            'templateLink' => [
                'ignore' => true,
            ],
            'additional_data' => [
                'ignore' => true,
            ],
            'amendedFrom' => [
                'titleTrans' => 'core.form.amended_from',
            ],
            'revision_number' => [
                'ignore' => true,
            ],
            'lft' => [
                'ignore' => true,
            ],
            'rgt' => [
                'ignore' => true,
            ],
            'depth' => [
                'ignore' => true,
            ],
            'appendStatus' => [
                'ignore' => true,
            ],
        ]);
    }

    /**
     * Jika model ini untuk form yang submitable
     *
     * @var bool
     */
    // protected static bool $is_submitable;
    public function isSubmitable() {
        return static::$is_submitable ?? false;
    }

    protected static function loadRelationsOnShow() {
        return [];
    }

    /**
     * Relasi yang dideklarasikan developer di luar `configColumns`, dipakai daftar-izin `LookupRelations`. Hanya
     * membaca daftar; tidak ada method relasi yang dipanggil.
     *
     * @return list<string>
     */
    public static function developerRelationPaths(): array {
        $paths = [];
        foreach (static::loadRelationsOnShow() ?? [] as $key => $relation) {
            $paths[] = \is_int($key) ? $relation : $key;
        }

        return \array_values(\array_filter([
            ...$paths,
            ...\array_values((new static)->with),
            ...((static::$is_submitable ?? false) ? ['approvalable', 'amendedFrom'] : []),
            static::$parentRelation ?? null,
        ], 'is_string'));
    }

    public static function getRelationKeys(bool $filterCustomRelation = true, array $relations = []) {
        $defaultRelations = [
            ...static::loadRelationsOnShow() ?? [],
            ...((static::$is_submitable ?? false) ? ['approvalable', 'amendedFrom'] : []),
        ];
        $relations = (\is_string($relations) ? [$relations] : ($relations ?? []));
        $relations = [...$defaultRelations, ...$relations];

        $instance = new static;
        $toLoad   = [];

        $alreadyLoaded = [];

        foreach ($relations as $key => $relation) {
            $relationName = \is_int($key) ? $relation : $key;
            if (isset($alreadyLoaded[$relationName])) {
                continue;
            }
            $alreadyLoaded[$relationName] = true;

            if (! method_exists($instance, $relationName)) {
                $toLoad[$key] = $relation;

                continue;
            }

            $result = $instance->$relationName();

            if ($result instanceof Relation) {
                $toLoad[$key] = $relation;
            } elseif (! $filterCustomRelation) {
                $instance->setRelation($relationName, $result);
            }
        }

        return $toLoad;
    }

    public function updateHaveTransactions(bool $value = true, bool $save = true) {
        $this->have_transactions = $value;
        if ($save) {
            $this->save();
        }
    }

    public function getAppends() {
        return array_values(array_unique(array_merge(
            $this->appends,
            ['route', 'canDelete', 'keyModel', 'appendStatus', 'thisModel'],
            method_exists(static::class, 'templateLink') ? ['templateLink'] : [],
            (static::$is_submitable ?? false) ? ['canCancel'] : [],
            $this->isShowContext ? ['canUpdate', 'disabledOn'] : [],
        )));
    }

    protected function getArrayableAppends() {
        $this->appends = $this->getAppends();

        return parent::getArrayableAppends();
    }

    protected function getThisModelAttribute() {
        return static::class;
    }

    /**
     * Summary of appendStatus
     *
     * @return FormStatus | FormStatus[]
     */
    protected function appendStatus() {
        return [];
    }

    /**
     * Summary of replaceStatus
     *
     * @return array<string, FormStatus|array<FormStatus>|array{
     *     values: array<FormStatus>,
     *     forceReplace?: bool
     * }>
     * */
    protected function replaceStatus() {
        return [];
    }

    protected function getAppendStatusAttribute() {
        $baseStatus = $this->status;
        $baseStatus = $baseStatus instanceof FormStatus ? [$baseStatus] : ($baseStatus ?? []);

        $append     = $this->appendStatus();
        $append     = $append instanceof FormStatus ? [$append] : ($append ?? []);
        $mergeValue = collect($baseStatus)
            ->merge($append)
            ->filter()
            ->map(fn ($s) => $s instanceof FormStatus ? $s->value : $s)
            ->unique()
            ->values();

        $flipedValues = $mergeValue->mapWithKeys(fn ($k) => [$k => $k]);
        $result       = [];
        $replaces     = $this->replaceStatus();

        foreach ($replaces as $key => $replace) {
            $forceReplace = false;
            $result       = [];
            if (\is_array($replace)) {
                if (\array_any(\array_keys($replace), fn ($v) => \is_string($v))) {
                    $forceReplace = $replace['forceReplace'] ?? false;
                    $result       = $replace['values'] ?? [];
                } else {
                    $result = [...$result, ...$replace];
                }
            } else {
                $result = $replace;
            }

            if ($flipedValues->get($key)) {
                $flipedValues->put($key, $result);
            } elseif ($forceReplace) {
                $flipedValues->put(Utils::generateRandom(5), $result);
            }
        }

        return $flipedValues
            ->values()
            ->flatten()
            ->map(fn ($s) => $s instanceof FormStatus ? $s->value : $s)
            ->unique();

    }

    /**
     * Atribut accessor yang WAJIB selalu ikut ter-SELECT di DataTable (dipakai
     * kondisi `enabled` row action di frontend), terlepas dari kolom visible.
     *
     * @return list<string>
     */
    public static function getRowActionAttributes(): array {
        return property_exists(static::class, 'rowActionAttributes') ? static::$rowActionAttributes : [];
    }

    protected function getKeyModelAttribute() {
        return \get_class($this) . '-' . $this->id;
    }

    protected function getCanDeleteAttribute(): bool {
        $condition = (static::$is_submitable ?? false) ? \in_array(FormStatus::DRAFT, (array) $this->status) : ! ($this->have_transactions ?? false);
        if (! \method_exists(static::class, 'canDelete')) {
            return $condition;
        }

        return $condition && $this->canDelete();
    }

    protected function getTemplateLinkAttribute(): string {
        if (! \method_exists(static::class, 'templateLink')) {
            return '';
        }

        return static::templateLink();
    }

    /**
     * Override canUpdate yang di-attach dari LUAR instance ini (oleh parent,
     * lewat closure level-relasi — lihat getCanUpdateAttribute()). Property
     * PHP biasa (BUKAN Eloquent attribute) — child yang juga memakai
     * LinkModel punya getCanUpdateAttribute()-nya sendiri, sehingga
     * setAttribute('canUpdate', ...) akan diabaikan magic getter (accessor
     * SELALU menang atas raw attribute bernama sama). Property terpisah ini
     * menghindari bentrok itu.
     */
    private bool|array|null $canUpdateOverride = null;

    public function setCanUpdateOverride(bool|array $value): static {
        $this->canUpdateOverride = $value;

        return $this;
    }

    /**
     * Field-level permission (canUpdate) — bool blanket, atau map
     * {fieldName: bool|array|Closure}. Field yang tidak disebut dianggap
     * allowed. Closure di dalam struktur (level-field maupun level-relasi
     * many) dievaluasi di sini, HASIL AKHIR yang dikirim ke FE tidak pernah
     * mengandung Closure. Hanya ter-append (dan hanya dipanggil sama sekali)
     * ketika instance sedang dalam show context (lihat getAppends()).
     */
    protected function getCanUpdateAttribute(): bool|array {
        if ($this->canUpdateOverride !== null) {
            return $this->canUpdateOverride;
        }

        $raw = \method_exists(static::class, 'canUpdate') ? $this->canUpdate() : true;
        if (! \is_array($raw)) {
            return $raw;
        }

        $resolved = [];
        foreach ($raw as $key => $value) {
            // canUpdate() ditulis snake_case (konsisten field data lain di
            // response), TAPI Eloquent relationLoaded()/getRelation() butuh
            // nama method PHP asli (camelCase). Normalisasi HANYA untuk cek
            // ini — key di payload ($resolved) tetap pakai $key asli.
            $relationMethod = Str::camel($key);
            $relationValue  = $this->relationLoaded($relationMethod) ? $this->getRelation($relationMethod) : null;
            $isManyRelation = $relationValue instanceof Collection
                && ($value instanceof \Closure || \is_array($value));

            if ($isManyRelation) {
                $relationValue->each(function ($childRow) use ($value) {
                    $childRow->setCanUpdateOverride($this->resolveCanUpdateValue($value, $childRow));
                    $childRow->append('canUpdate');
                });
                $resolved[$key] = true;

                continue;
            }

            $resolved[$key] = $this->resolveCanUpdateValue($value, $this);
        }

        return $resolved;
    }

    /**
     * Evaluasi rekursif satu node canUpdate terhadap $row (instance model
     * yang relevan — parent utk field biasa, child utk closure level-relasi
     * yang sudah di-dispatch per row oleh pemanggil).
     */
    private function resolveCanUpdateValue(bool|array|\Closure $value, EloquentModel $row): bool|array {
        if ($value instanceof \Closure) {
            $value = $value($row);
        }
        if (! \is_array($value)) {
            return $value;
        }

        return \array_map(
            fn ($v) => $this->resolveCanUpdateValue($v, $row),
            $value,
        );
    }

    /**
     * disabledOn — boolean whole-form. Non-submitable: default false,
     * override (bila ada) replace total. Submitable: draft → false;
     * canceled/rejected → SELALU true, override TIDAK dipanggil
     * (short-circuit mutlak); status lain → default true, override replace
     * murni. Hanya ter-append (dan hanya dipanggil sama sekali) ketika
     * instance sedang dalam show context (lihat getAppends()).
     */
    protected function getDisabledOnAttribute(): bool {
        if (! (static::$is_submitable ?? false)) {
            return \method_exists(static::class, 'disabledOn') ? $this->disabledOn() : false;
        }

        $status = (array) $this->status;
        if (\in_array(FormStatus::CANCELED, $status, true) || \in_array(FormStatus::REJECTED, $status, true)) {
            return true;
        }

        $baseline = ! \in_array(FormStatus::DRAFT, $status, true);

        return \method_exists(static::class, 'disabledOn') ? $this->disabledOn() : $baseline;
    }

    protected function getRouteAttribute() {
        return Str::plural($this->getNameClass());
    }

    public function getNameClass() {
        return Str::camel(Str::afterLast(static::class, '\\'));
    }

    public static function getTableName() {
        return with(new static)->getTable();
    }

    /**
     * Relasi ke dokumen induk, berdasarkan static $parentRelation.
     *
     * Model yang tidak mendefinisikan $parentRelation (umumnya model header,
     * bukan model item) mengembalikan BelongsTo yang tidak pernah cocok.
     * Mengembalikan null di sini membuat akses sebagai atribut
     * ($model->parentRelation) melempar LogicException, karena Eloquent
     * mewajibkan method relasi mengembalikan instance Relation.
     */
    public function parentRelation() {
        $relation = static::$parentRelation ?? false;
        if ($relation) {
            return $this->$relation();
        }

        return $this->belongsTo(static::class, $this->getKeyName())
            ->whereRaw('1 = 0');
    }

    public function connections() {
        if ($this->getKey() === null) {
            return ModelConnection::query()->whereRaw('1 = 0');
        }

        return ModelConnection::search(static::class, $this->getKey());
    }

    protected static function parseColumnType(array $dataColumn, array $casts) {
        $definition = $dataColumn['type'];
        // Regex:
        // - Group 1: nama tipe (varchar, int, enum, dll)
        // - Group 2: isi di dalam kurung (bisa angka atau opsi enum/set)
        // - Group 3: unsigned (opsional)
        preg_match('/^([a-zA-Z]+)(?:\((.*?)\))?(?:\s+unsigned)?$/i', $definition, $matches);

        $type     = strtolower($matches[1] ?? 'unknown');
        $inside   = $matches[2] ?? '';
        $unsigned = str_contains(strtolower($definition), 'unsigned');

        $length    = 0;
        $precision = 0;
        $scale     = 0;
        $options   = [];

        if ($inside !== '') {
            if (in_array($type, ['enum', 'set'])) {
                // Pecah opsi enum/set jadi array
                preg_match_all("/'([^']*)'/", $inside, $optMatches);
                $options = $optMatches[1] ?? [];
            } elseif (preg_match('/^(\d+)(?:,(\d+))?$/', $inside, $numMatch)) {
                // Numeric (precision, scale)
                $length    = (int) ($numMatch[1] ?? 0);
                $precision = $length;
                $scale     = (int) ($numMatch[2] ?? 0);
            }
        }
        // Mapping pakai match
        $phpType = match ($type) {
            'int', 'tinyint', 'smallint', 'mediumint', 'bigint', 'decimal', 'float', 'double', 'real', 'year' => 'number',
            'varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'enum', 'set'                    => 'string',
            'date'                                                                                            => 'date',
            'datetime', 'timestamp'                                                                           => 'datetime',
            'time'                                                                                            => 'time',
            'blob', 'binary', 'varbinary'                                                                     => 'binary',
            default                                                                                           => 'mixed',
        };

        $cast = $casts[$dataColumn['name']] ?? null;
        if ($cast) {
            if ($cast == 'hashed' || str_starts_with($cast, 'encrypted')) {
                return null;
            } elseif (str_starts_with($cast, 'decimal')) {
                $phpType = 'number';
            } elseif (
                \in_array($cast, [
                    'array',
                    'json',
                    'collection',
                    'boolean',
                    'immutable_date',
                    'immutable_datetime',
                    'date',
                    'datetime',
                    'timestamp',
                    'time',
                    'year',
                    'integer',
                    'decimal',
                    'float',
                    'double',
                    'real',
                    'string',
                    Json::class,
                    FormStatusCast::class,
                    FormStatusesCast::class,
                ])
            ) {
                $phpType = match ($cast) {
                    Json::class                                             => 'json',
                    FormStatusCast::class                                   => 'formStatus',
                    FormStatusesCast::class                                 => 'formStatuses',
                    'integer', 'decimal', 'float', 'double', 'real', 'year' => 'number',
                    'immutable_date', 'date'                                => 'date',
                    'immutable_datetime', 'datetime', 'timestamp'           => 'datetime',
                    'time'                                                  => 'time',
                    default                                                 => $cast,
                };
            }
        }

        return [
            // "db_type"   => $type,
            'name' => $dataColumn['name'],
            // "length"    => $length,    // alias precision untuk decimal/float
            // "precision" => $precision, // panjang digit total
            // "scale"     => $scale,     // digit setelah koma (0 kalau tidak ada)
            'type'    => $phpType,
            'options' => $options,
        ];
    }

    /**
     * Opsi kolom bertipe formStatus/formStatuses: `options` di $configColumns
     * (daftar FormStatus atau string) MENDAFTARKAN/MEMBATASI status yg relevan
     * utk dokumen itu; tanpa itu -> seluruh case enum FormStatus. `valueTrans`
     * default `status` (label `status.<nilai>`, sama dgn FormStatus::label()).
     *
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    protected static function withStatusOptions(array $column): array {
        $configured = \collect($column['options'] ?? [])
            ->map(fn ($status) => $status instanceof FormStatus ? $status->value : $status)
            ->filter(fn ($status) => \is_string($status) && $status !== '')
            ->unique()
            ->values()
            ->all();

        $column['options'] = $configured !== []
            ? $configured
            : \array_map(fn (FormStatus $status) => $status->value, FormStatus::cases());
        $column['valueTrans'] ??= 'status';

        return $column;
    }

    protected static function getColumnConfig(&$columns, $key): array {
        foreach ($columns as $keyCol => $column) {
            if (\is_numeric($keyCol) && $column == $key) {
                unset($columns[$keyCol]);

                return [];
            }
            if (\is_string($keyCol) && $keyCol == $key) {
                if (\is_array($column)) {
                    unset($columns[$key]);
                    if (($column['type'] ?? '') == 'image') {
                        $column['sortable']   = false;
                        $column['searchable'] = false;
                    }

                    return $column;
                }
                unset($columns[$key]);

                return [];
            }
        }

        return [];
    }

    protected static function mergeConfigColumns(array ...$configs) {
        $newConfigs = [];
        foreach ($configs as $config) {
            foreach ($config as $key => $value) {
                $newKey   = \is_string($key) ? $key : $value;
                $newValue = is_array($value) ? $value : [];

                $newConfigs[$newKey] = array_merge(($newConfigs[$newKey] ?? []), $newValue);
            }
        }

        return $newConfigs;
    }

    /**
     * `dependsOn` gabungan (manual + hasil ekstraksi `template`) untuk entri yang
     * punya `template`; array kosong bila tanpa template (entri tak berubah).
     * `$physical` = entri adalah kolom DB nyata: ditandai `physical: true` supaya `dependsOn`
     * hasil template tidak dianggap penanda accessor (lihat DataTableColumnSelector::isAppendColumn).
     *
     * @param  array<string, mixed>  $config
     * @return array{dependsOn?: list<string>, physical?: bool}
     */
    protected static function templateDependsOnEntry(array $config, bool $physical = false): array {
        $template = $config['template'] ?? null;
        if (! \is_string($template) || $template === '') {
            return [];
        }

        return [
            'dependsOn' => array_values(array_unique([
                ...($config['dependsOn'] ?? []),
                ...TemplateDependencyExtractor::extract($template),
            ])),
            ...($physical ? ['physical' => true] : []),
        ];
    }

    /**
     * `searchable` + `searchVia` kolom Attribute/virtual (Keputusan D1).
     *
     * - Kolom ber-`expression` valid (number/currency/progress): searchable default,
     *   dimatikan dengan `searchable: false`; `searchVia = 'expression'`.
     * - Tanpa expression: opt-in `searchable: true` DAN `dependsOn` terisi; string/attribute
     *   -> `dependsOn` (matches/set di semua kolom dependsOn), number/currency dengan tepat
     *   satu dependsOn kolom lokal -> `single`. Tanpa mekanisme pencarian -> tak searchable.
     * - `searchVia` hanya terisi bila searchable true.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $deps
     * @return array{searchable: bool, searchVia: ?string}
     */
    protected static function resolveColumnSearch(array $config, string $type, array $deps, bool $ignored = false): array {
        $none = ['searchable' => false, 'searchVia' => null];
        if ($ignored) {
            return $none;
        }

        $effectiveType = \is_string($config['type'] ?? null) ? $config['type'] : $type;
        if (ExpressionSql::forColumn([...$config, 'type' => $effectiveType]) !== null) {
            return ($config['searchable'] ?? true) === false
                ? $none
                : ['searchable' => true, 'searchVia' => 'expression'];
        }

        if (($config['searchable'] ?? false) !== true || $deps === []) {
            return $none;
        }

        $via = null;
        if (\in_array($effectiveType, ['string', 'attribute'], true)) {
            $via = 'dependsOn';
        } elseif (\in_array($effectiveType, ['number', 'currency'], true) && \count($deps) === 1 && ! str_contains($deps[0], '.')) {
            $via = 'single';
        }

        return $via === null ? $none : ['searchable' => true, 'searchVia' => $via];
    }

    /**
     * Hitung kolom flat 1 model (tanpa rekursi ke relasi anak).
     * Entri relasi disertakan dengan `columns: []`.
     * Selalu dipanggil dengan includeIgnore=true untuk menyimpan superset ke cache.
     *
     * @return array<string, mixed>
     */
    public static function computeColumnsFlat(bool $includeIgnore): array {
        $ignoreFlags = ['ignore' => true, 'hidden' => true, 'searchable' => false, 'show' => false];

        $instance     = new static;
        $columns      = Schema::getColumns($instance->getTable());
        $columnNames  = \array_column($columns, 'name');
        $hasStatusCol = \in_array('status', $columnNames, true);
        $hasHtCol     = \in_array('have_transactions', $columnNames, true);
        $isPivot      = $instance instanceof Pivot;
        // Pivot FK hanya diketahui dari konteks relasi parent, bukan dari instance standalone.
        // Untuk non-pivot: primaryKey scalar untuk metadata kolom.
        // Fallback ke kolom pertama jika getKeyName() tidak ada di tabel.
        $pkName = \in_array($instance->getKeyName(), $columnNames, true)
            ? $instance->getKeyName()
            : ($columnNames[0] ?? $instance->getKeyName());
        // Untuk dependsOn fallback: Pivot butuh semua kolom tabel karena FK-nya
        // hanya diketahui dari konteks relasi parent (tidak ada di instance standalone).
        $pkDepends = $isPivot
            ? ($columnNames ?: [$pkName])
            : [$pkName];
        $casts         = $instance->getCasts();
        $hiddens       = $instance->getHidden();
        $guardeds      = $instance->getGuarded();
        $appends       = $instance->getAppends();
        $configColumns = static::mergeConfigColumns(
            $instance->defaultConfigColumns ?? [],
            $instance->configColumns ?? [],
        );
        $translateKey = $instance->translateKey ?? null;

        $newColumns = [];

        foreach ($columns as $value) {
            $isHidden = \in_array($value['name'], $hiddens, true);
            $isGuard  = \in_array($value['name'], $guardeds, true);

            if ($isHidden) {
                continue;
            }

            $col      = static::parseColumnType($value, $casts);
            $config   = static::getColumnConfig($configColumns, $value['name']);
            $isIgnore = isset($config['ignore']) && $config['ignore'];

            if ($isIgnore && ! $includeIgnore) {
                continue;
            }
            if ($col) {
                $entry = [
                    'sortable'   => true,
                    'searchable' => true,
                    ...$col,
                    'titleTrans' => $translateKey ? ($translateKey . '.columns.' . $col['name']) : null,
                    ...$config,
                    ...static::templateDependsOnEntry($config, physical: true),
                    'primaryKey' => $pkName,
                    ...(($isIgnore || $isHidden) ? $ignoreFlags : []),
                    ...($isGuard ? ['ignore' => false] : []),
                ];

                $newColumns[$col['name']] = \in_array($entry['type'] ?? null, ['formStatus', 'formStatuses'], true)
                    ? static::withStatusOptions($entry)
                    : $entry;
            }
        }

        $forcedColumns = \array_filter($configColumns, fn ($col) => $col['forceAppend'] ?? false);
        foreach ($forcedColumns as $key => $config) {
            $isHidden = \in_array($key, $hiddens, true);

            if ($isHidden) {
                continue;
            }
            $key      = \is_string($key) ? $key : $config;
            $config   = \is_array($config) ? $config : [];
            $isIgnore = isset($config['ignore']) && $config['ignore'];

            if ($isIgnore && ! $includeIgnore) {
                continue;
            }
            $newColumns[$key] = [
                'name'       => $key,
                'sortable'   => true,
                'searchable' => true,
                'type'       => 'string',
                'titleTrans' => $translateKey ? ($translateKey . '.columns.' . $key) : null,
                ...$config,
                ...static::templateDependsOnEntry($config),
                'primaryKey' => $pkName,
                // forceAppend = kolom di luar tabel model (JOIN/accessor), bukan kolom
                // SQL model ini -- tak bisa di-GROUP BY.
                'derived' => true,
                ...(($isIgnore || $isHidden) ? $ignoreFlags : []),
            ];
        }

        foreach ($appends as $value) {
            $isHidden = \in_array($value, $hiddens, true);

            if ($isHidden) {
                continue;
            }
            $config   = static::getColumnConfig($configColumns, $value);
            $isIgnore = isset($config['ignore']) && $config['ignore'];

            if ($isIgnore && ! $includeIgnore) {
                continue;
            }

            $baselineDependsOn = null;
            if ($value === 'appendStatus') {
                $baselineDependsOn = $hasStatusCol ? ['status'] : $pkDepends;
            } elseif ($value === 'canDelete') {
                $isSubmitable = static::$is_submitable ?? false;
                if ($isSubmitable && $hasStatusCol) {
                    $baselineDependsOn = ['status'];
                } elseif (! $isSubmitable && $hasHtCol) {
                    $baselineDependsOn = ['have_transactions'];
                } else {
                    $baselineDependsOn = $pkDepends;
                }
            } elseif ($value === 'canCancel') {
                $baselineDependsOn = $hasStatusCol ? ['status'] : $pkDepends;
            } elseif (in_array($value, ['route', 'keyModel', 'thisModel', 'disabledOn'])) {
                $baselineDependsOn = $pkDepends;
            } elseif ($value === 'templateLink') {
                $baselineDependsOn = method_exists(static::class, 'templateLink')
                    ? DataTableColumnSelector::templateLinkPlaceholders(static::templateLink()) ?: $pkDepends
                    : $pkDepends;
            }

            // dependsOn model (configColumns) DITAMBAHKAN ke baseline, bukan
            // menimpa — mis. canDelete baseline butuh 'status', model bisa
            // menambah kolom lain yang dibaca method canDelete() override-nya
            // tanpa kehilangan dependency baseline.
            // Template kolom (`template`) menambah dependsOn hasil ekstraksi placeholder.
            $templateDeps    = TemplateDependencyExtractor::extract(\is_string($config['template'] ?? null) ? $config['template'] : null);
            $mergedDependsOn = array_values(array_unique([
                ...($baselineDependsOn ?? []),
                ...($config['dependsOn'] ?? []),
                ...$templateDeps,
            ]));
            $baselineDepends = $baselineDependsOn !== null || isset($config['dependsOn']) || $templateDeps !== []
                ? ['dependsOn' => $mergedDependsOn]
                : [];

            $newColumns[$value] = [
                'name'       => $value,
                'type'       => 'attribute',
                'sortable'   => false,
                'searchable' => false,
                'primaryKey' => $pkName,
                'titleTrans' => $translateKey ? $translateKey . '.columns.' . $value : null,
                ...$baselineDepends,
                ...array_diff_key($config, ['dependsOn' => true]),
                // Nilai dihitung (accessor/$appends), bukan kolom SQL -- tak bisa
                // di-GROUP BY (lihat GroupColumnGate::sanitizeColumns).
                'derived' => true,
                // Pencarian Attribute opt-in (Keputusan D1); kolom expression default searchable.
                ...static::resolveColumnSearch($config, 'attribute', $mergedDependsOn, $isIgnore || $isHidden),
                ...(($isIgnore || $isHidden) ? $ignoreFlags : []),
            ];
        }

        foreach ($configColumns as $key => $relation) {
            $key    = \is_string($key) ? $key : $relation;
            $config = \is_array($relation) ? $relation : [];

            if (! method_exists($instance, $key)) {
                continue;
            }

            $rel = $instance->$key();
            if (! $rel instanceof Relation) {
                continue;
            }

            $classRelation = \get_class($rel->getRelated());
            $type          = 'relations';
            $typeRelation  = 'basic';
            $morphType     = null;

            if ($rel instanceof MorphTo) {
                // Nama kolom snake_case seperti cabang relasi lain, sama dengan kunci serialisasi relasi (Eloquent men-snake-kan
                // nama relasi). Semua relasi morph yang ada bernama satu kata huruf kecil, jadi namanya tidak berubah.
                $newKey = Str::snake($rel->getRelationName());
                static::hideOrUnsetForeignKey($newColumns, $rel->getForeignKeyName(), $includeIgnore, $ignoreFlags);
                static::hideOrUnsetForeignKey($newColumns, $rel->getMorphType(), $includeIgnore, $ignoreFlags);
                $type         = 'relation';
                $typeRelation = 'morph';
                // Nama kolom tipe morph di baris induk (mis. `payment_scheduleable_type`): penyaringan lookup memakai ini
                // untuk menentukan kelas anak, karena kolomnya tidak selalu `<nama relasi>_type`.
                $morphType = $rel->getMorphType();
            } elseif ($rel instanceof BelongsTo) {
                static::hideOrUnsetForeignKey($newColumns, $rel->getForeignKeyName(), $includeIgnore, $ignoreFlags);
                $type   = 'relation';
                $route  = $rel->getRelated()->route;
                $newKey = Str::snake($key);
            } elseif ($rel instanceof HasOne || $rel instanceof MorphOne) {
                $type   = 'relation';
                $route  = $rel->getRelated()->route;
                $newKey = Str::snake($key);
            } elseif ($rel instanceof MorphMany) {
                // Beda dari MorphTo: class child FIXED (getRelated()), bukan bervariasi
                // per-row — jadi typeRelation basic spt MorphOne/HasOne, BUKAN morph.
                $newKey = Str::snake($key);
            } else {
                $newKey = Str::snake($key);
            }

            $isIgnore = isset($config['ignore']) && $config['ignore'];
            if ($isIgnore && ! $includeIgnore) {
                continue;
            }

            $newColumns[$newKey] = [
                'name'         => $newKey,
                'type'         => $type,
                'typeRelation' => $typeRelation,
                ...($morphType !== null ? ['morphType' => $morphType] : []),
                'nameOfFunction' => $key,
                'related'        => $classRelation,
                'route'          => isset($route) ? "$route.show" : null,
                'primaryKey'     => $rel->getRelated()->getKeyName(),
                'sortable'       => false,
                'searchable'     => true,
                'titleTrans'     => $translateKey ? "$translateKey.columns.$newKey" : null,
                'columns'        => [],
                ...$config,
                ...static::templateDependsOnEntry($config),
                ...($isIgnore ? $ignoreFlags : []),
            ];

            unset($route);
        }

        // Kolom virtual: key configColumns yang BUKAN kolom DB / $appends / relasi,
        // tetapi punya `template` atau `expression`. Kolom $hidden & kolom DB tak
        // pernah diekspos lewat jalur ini.
        foreach ($configColumns as $key => $config) {
            if (! \is_string($key) || ! \is_array($config)) {
                continue;
            }
            $hasTemplate   = \is_string($config['template'] ?? null) && $config['template'] !== '';
            $hasExpression = \is_string($config['expression'] ?? null) && trim($config['expression']) !== '';
            if (! $hasTemplate && ! $hasExpression) {
                continue;
            }
            if (\in_array($key, $hiddens, true) || \in_array($key, $columnNames, true) || isset($newColumns[$key])) {
                continue;
            }
            if (method_exists($instance, $key)) {
                try {
                    $isRelation = $instance->$key() instanceof Relation;
                } catch (\Throwable) {
                    $isRelation = false;
                }
                if ($isRelation) {
                    continue;
                }
            }

            $isIgnore = isset($config['ignore']) && $config['ignore'];
            if ($isIgnore && ! $includeIgnore) {
                continue;
            }

            $type = \is_string($config['type'] ?? null) ? $config['type'] : 'string';
            $deps = array_values(array_unique([
                ...($config['dependsOn'] ?? []),
                ...TemplateDependencyExtractor::extract($hasTemplate ? $config['template'] : null),
            ]));
            $isExpression = ExpressionSql::forColumn([...$config, 'type' => $type]) !== null;

            $newColumns[$key] = [
                'name'       => $key,
                'type'       => $type,
                'primaryKey' => $pkName,
                'titleTrans' => $translateKey ? "$translateKey.columns.$key" : null,
                ...array_diff_key($config, ['dependsOn' => true]),
                'dependsOn' => $deps,
                'virtual'   => true,
                // Nilai dihitung dari kolom lain / ekspresi, bukan kolom SQL -- tak bisa di-GROUP BY.
                'derived'  => true,
                'sortable' => $isExpression && ($config['sortable'] ?? true) !== false,
                ...static::resolveColumnSearch($config, $type, $deps, $isIgnore),
                ...($isIgnore ? $ignoreFlags : []),
            ];
        }

        // Kolom tanpa terjemahan memakai label umum atau namanya yang dirapikan, bukan kunci mentah.
        foreach ($newColumns as &$column) {
            $key = $column['titleTrans'] ?? null;
            if (isset($column['title']) || ($key !== null && Utils::translate($key) !== $key)) {
                continue;
            }
            $common               = \in_array($column['name'], ['id', 'position'], true);
            $column['titleTrans'] = $common ? 'core.form.' . $column['name'] : null;
            if (! $common) {
                $column['title'] = Str::headline($column['name']);
            }
        }
        unset($column);

        \usort($newColumns, fn ($a, $b) => $a['name'] <=> $b['name']);

        return $newColumns;
    }

    /**
     * Summary of getColumns
     *
     * @param  int  $maxDepth  0 = unlimited
     * @param  bool  $includeIgnore  true = sertakan FK + kolom `ignore` (ditandai
     *                               flag hidden/ignore/searchable:false/show:false)
     *                               agar FilterColumnResolver mengenalinya sebagai
     *                               bagian schema. UI tetap meng-gate flag tsb.
     *                               Default false = perilaku lama (FK ter-unset,
     *                               ignore ter-skip).
     * @param  array[]  $excepts
     */
    public static function getColumns(int $maxDepth = 0, bool $includeIgnore = false, ...$excepts): array {
        // Tidak ada memoization statis di layer ini (beda dari sebelumnya) — array
        // PHP statis polos bertahan sepanjang proses TANPA invalidasi apapun, jadi
        // sekali kena hasil korup (mis. race/reentrancy langka yg bikin
        // DataTableConfigCache::flat()/computeColumnsFlat() sesaat return parsial),
        // korupnya ikut permanen sepanjang sisa proses — kelas bug yg lolos dari
        // RefreshDatabase (tak ke-reset antar test) dan hanya kena di runner
        // paralel (paratest, banyak test class per proses worker). assembleNested()
        // murah (bukan query DB) & $flat sendiri SUDAH di-cache proper (schema-hash
        // aware, ter-reset per test lewat container) via DataTableConfigCache::flat()
        // di bawah — jadi aman dihitung ulang tiap panggilan.
        try {
            $flat = DataTableConfigCache::flat(static::class);
        } catch (\Throwable) {
            $flat = static::computeColumnsFlat(true);
        }

        if (! $includeIgnore) {
            $flat = \array_values(\array_filter($flat, fn ($col) => ! ($col['ignore'] ?? false) || ($col['forceSelect'] ?? false)));
        }

        return static::assembleNested($flat, $maxDepth, $includeIgnore, static::class, ...$excepts);
    }

    /**
     * Rakit struktur nested dari flat cache sesuai maxDepth dan excepts.
     *
     * @param  array<string, mixed>  $flat
     * @param  string[]  $excepts
     * @return array<string, mixed>
     */
    private static function assembleNested(array $flat, int $maxDepth, bool $includeIgnore, string $selfClass, ...$excepts): array {
        $isContinueGetRelationColumns = $maxDepth == 0 || $maxDepth > 1;
        $childDepth                   = $maxDepth > 1 ? $maxDepth - 1 : $maxDepth;

        $result = [];

        foreach ($flat as $col) {
            $isRelation = isset($col['nameOfFunction']);

            if (! $isRelation) {
                $result[$col['name']] = $col;

                continue;
            }

            $classRelation = $col['related'] ?? null;

            if ($classRelation && \in_array($classRelation, $excepts, true)) {
                continue;
            }

            $childColumns = [];
            if ($isContinueGetRelationColumns && $classRelation && \method_exists($classRelation, 'getColumns')) {
                $childColumns = $classRelation::getColumns($childDepth, $includeIgnore, $selfClass, ...$excepts);
            }

            $result[$col['name']] = [
                ...$col,
                'columns' => $childColumns,
            ];
        }

        return \array_values($result);
    }

    /**
     * Sembunyikan atau buang kolom FK relasi dari daftar getColumns.
     * - default (includeIgnore=false): unset kolom (perilaku lama — bersih utk UI).
     * - includeIgnore=true: pertahankan entri tapi tandai flag hidden agar
     *   FilterColumnResolver dapat me-resolve FK; UI tetap meng-gate flag hidden.
     *
     * @param  array<string,array<string,mixed>>  $newColumns
     * @param  array<string,mixed>  $ignoreFlags
     */
    private static function hideOrUnsetForeignKey(array &$newColumns, string $fkName, bool $includeIgnore, array $ignoreFlags): void {
        if (! isset($newColumns[$fkName])) {
            return;
        }
        if ($includeIgnore) {
            $newColumns[$fkName] = [...$newColumns[$fkName], ...$ignoreFlags];
        } else {
            unset($newColumns[$fkName]);
        }
    }
}
