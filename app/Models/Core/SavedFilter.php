<?php

namespace App\Models\Core;

use App\Models\Model;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\DataTable\Group\GroupLevels;
use App\Traits\DataTable;
use Database\Factories\SavedFilterFactory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;

class SavedFilter extends Model {
    use DataTable, HasFactory, HasUlids;

    protected $guarded                = ['id'];
    protected $appends                = ['model_label'];
    private static array $modelLabels = [];

    // Filter sementara (belum diberi nama) tidak dicatat di log aktivitas.
    public bool $auditable = true;

    protected static function booted(): void {
        $flag = function (SavedFilter $filter): void {
            $filter->auditable = (bool) $filter->is_saved;
        };
        static::saving($flag);
        static::deleting($flag);
    }

    // Dipakai initPermissions() (trait DataTable) -> Permission.name = Str::plural($alias).
    public static string $alias = 'Filter Template';
    public string $translateKey = 'core.filterTemplate';

    // Kolom listing Filter Templates (halaman admin). Filter privat/ephemeral
    // tidak pernah lewat halaman ini (dibatasi scopeSharedListing), jadi kolom
    // is_shared/is_saved tidak perlu ditampilkan.
    protected array $configColumns = [
        'name' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        // Daftar menampilkan nama modulnya, bukan nama kelas.
        'model_label' => [
            'show'      => true,
            'order'     => 1,
            'dependsOn' => ['model'],
        ],
        'model' => [
            'show'  => false,
            'order' => 1,
            // Form Filter Template menyaring pilihan "Import dari Filter Lain" menurut model.
            'linkable' => true,
        ],
        'user' => [
            'show'  => true,
            'order' => 2,
        ],
        'is_default' => [
            'show'  => true,
            'order' => 3,
        ],
        'updated_at' => [
            'show'  => true,
            'order' => 4,
        ],
        // show:false (BUKAN ignore:true) — sembunyi dari listing tapi tetap
        // ada di getColumns() sehingga bisa di-fetch eksplisit via LinkModel
        // `fields` (field "Import dari Filter Lain" butuh nilai `filter`).
        // ignore:true akan MEMBUANG kolom dari getColumns() sama sekali,
        // membuatnya tidak bisa di-fetch lewat jalur manapun.
        'filter' => [
            'show'     => false,
            'linkable' => true,
        ],
        'sort' => [
            'show' => false,
        ],
        'group' => [
            'show' => false,
        ],
        'is_shared' => [
            'ignore' => true,
        ],
        'is_saved' => [
            'ignore' => true,
        ],
    ];

    protected static function newFactory(): Factory {
        return SavedFilterFactory::new();
    }

    protected function casts(): array {
        return [
            'filter'     => 'array',
            'is_saved'   => 'boolean',
            'is_shared'  => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /**
     * `group` = `Groups` (list level bertingkat, spec datatable2-group-tree).
     * Bukan cast `array` biasa: baris lama berbentuk objek `{column, ...}`
     * (1 level) dibaca sbg list 1 level, `Groups` kosong dibaca `null`
     * ("saved filter tak mengatur group" -- tak menimpa group aktif saat
     * diterapkan). Penulisan selalu menyimpan list (kosong -> NULL).
     *
     * @return Attribute<list<array{column: string, granularity: mixed, range: mixed}>|null, mixed>
     */
    protected function group(): Attribute {
        return Attribute::make(
            get: fn (mixed $value): ?array => GroupLevels::normalize(
                \is_string($value) ? \json_decode($value, true) : $value,
            ) ?: null,
            set: fn (mixed $value): ?string => ($levels = GroupLevels::normalize($value)) === []
                ? null
                : \json_encode($levels),
        );
    }

    /**
     * Aturan validasi BENTUK `group` (list `{column, granularity, range}`, maks
     * GroupLevels::MAX_LEVELS) -- satu sumber kebenaran dipakai bersama oleh
     * UpdateSavedFilterRequest, StoreFilterTemplateRequest,
     * UpdateFilterTemplateRequest (Requirement 3.3). Validasi bentuk SAJA; gate
     * `groupable` (kolom itu memang bisa di-group utk model target) tetap
     * dilakukan runtime di DataTableScope -- FormRequest di sini tidak punya
     * konteks kolom model target.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function groupValidationRules(): array {
        return [
            'group'               => ['nullable', 'array', 'max:' . GroupLevels::MAX_LEVELS],
            'group.*.column'      => ['required', 'string'],
            'group.*.granularity' => ['nullable', Rule::in(GroupLevels::GRANULARITIES)],
            'group.*.range'       => ['nullable', 'numeric', 'gt:0'],
        ];
    }

    public function user(): BelongsTo {
        return $this->belongsTo(User::class);
    }

    protected function modelLabel(): Attribute {
        return Attribute::get(function () {
            $model = $this->attributes['model'] ?? null;

            // Cache statis: daftar tidak memicu satu query per baris.
            return $model === null ? null : self::$modelLabels[$model] ??= Permission::where('model', $model)->value('name') ?? class_basename($model);
        });
    }

    /**
     * Relasi ke Permission berdasar kecocokan `model` (FQCN) — BUKAN FK id
     * standar, karena `saved_filters.model` sudah string FQCN sejak awal
     * (bukan `permission_id`). Dipakai FE (PermissionLinkModel picker) untuk
     * menampilkan model target saat edit.
     */
    public function permission(): BelongsTo {
        return $this->belongsTo(Permission::class, 'model', 'model');
    }

    protected static function loadRelationsOnShow() {
        return ['permission'];
    }

    /**
     * Nama route resource ('filterTemplate') BEDA dari nama class ('SavedFilter')
     * — override ini supaya breadcrumb (Controller::setBreadcrumbs) dan metadata
     * link kolom (DataTableScope::addDataTable, dikonsumsi DataTable2.jsx) mengarah
     * ke route filterTemplates.* yang benar-benar terdaftar. Pola sama persis
     * StockLedgerEntry::getNameClass() (app/Models/Inventory/StockLedgerEntry.php).
     * CATATAN: initPermissions() TIDAK memakai method ini (pakai nama class
     * mentah langsung), jadi kolom `permissions.route` akan tetap 'savedFilters'
     * — sama seperti StockLedgerEntry, dan tidak ada consumer runtime yang baca
     * kolom itu.
     */
    public function getNameClass() {
        return 'filterTemplate';
    }

    /**
     * Dipakai LinkModel (field "Import dari Filter Lain" di Filter Templates
     * Form) untuk menampilkan & mencari shared/private filter berdasar nama.
     */
    public static function templateLink() {
        return ':name';
    }

    /**
     * Scope ke model tertentu (FQCN).
     */
    public function scopeForModel(Builder $query, string $model): Builder {
        return $query->where('model', $model);
    }

    /**
     * Listing private: named filter milik user untuk sebuah model.
     */
    public function scopeOwnedListing(Builder $query, string $userId, string $model): Builder {
        return $query->where('is_saved', true)
            ->where('user_id', $userId)
            ->where('model', $model);
    }

    /**
     * Listing gabungan private+shared untuk dropdown filter di list page:
     * named filter milik user sendiri ATAU shared filter untuk model tsb.
     */
    public function scopeVisibleTo(Builder $query, string $userId, string $model): Builder {
        return $query->where('is_saved', true)
            ->where('model', $model)
            ->where(fn (Builder $q) => $q->where('user_id', $userId)->orWhere('is_shared', true));
    }

    /**
     * Listing admin (Filter Templates): semua shared filter, lintas model bila
     * $model null.
     */
    public function scopeSharedListing(Builder $query, ?string $model = null): Builder {
        $query->where('is_shared', true);

        return $model ? $query->where('model', $model) : $query;
    }

    /**
     * Shared filter yang jadi default untuk sebuah model (maksimal satu).
     */
    public function scopeDefaultFor(Builder $query, string $model): Builder {
        return $query->where('model', $model)
            ->where('is_shared', true)
            ->where('is_default', true);
    }
}
