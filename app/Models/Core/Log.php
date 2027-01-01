<?php

namespace App\Models\Core;

use App\Casts\Json;
use App\Casts\LogContent;
use App\Models\Finances\PaymentSchedule;
use App\Models\Model;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\ColumnVisibility;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Log extends Model {
    use DataTable, HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'activity'     => LogContent::class,
        'data_before'  => Json::class,
        'data_after'   => Json::class,
        'comment_json' => 'array',
        'edited_at'    => 'datetime',
    ];
    protected $with        = ['user'];
    protected $appends     = ['code', 'loggable_type_label', 'activity_text'];
    public bool $canDelete = false;

    public function code(): Attribute {
        return new Attribute(
            get: function () {
                $userName  = $this->user?->name ?? 'System';
                $createdAt = $this->created_at
                    ?->copy()
                    ->setTimezone(app(FiscalPeriodService::class)->companyTimezone())
                    ->locale(app()->getLocale())
                    ->isoFormat('LL LTS') ?? '-';

                return $userName . ' (' . $createdAt . ')';
            },
        );
    }

    /**
     * `activity` (via LogContent cast) berupa objek {en, id} mentah — dipilih
     * konsumen sesuai locale. Untuk tampilan tabel (di mana konsumennya adalah
     * DataTable2 generik, bukan komponen custom seperti Comments.jsx), pilih
     * string sesuai locale aktif di sini, lalu ganti placeholder ":user" dengan
     * link ke profil pelaku — sama seperti Comments.jsx (baris 312-317), supaya
     * tampilan di halaman index konsisten dengan tampilan di panel Activity.
     */
    public function activityText(): Attribute {
        return Attribute::get(function () {
            $activity = $this->activity;
            if (is_object($activity)) {
                $locale  = app()->getLocale();
                $content = $activity->{$locale} ?? $activity->en ?? null;
            } else {
                $content = $activity;
            }

            if ($content === null) {
                return null;
            }

            $userLabel = $this->user
                ? '<a href="' . route('users.show', $this->user->id) . '" rel="noopener noreferrer" target="_blank">' . e($this->user->name) . '</a>'
                : __('core/form.system');

            return str_replace(':user', $userLabel, $content);
        });
    }

    /**
     * Relasi `logs` juga tercapai lewat lookup generik (`with`), jadi aturan berkas diterapkan di sana.
     */
    protected static function booted(): void {
        static::addGlobalScope('lookupFileLogs', function (Builder $builder): void {
            if (LookupGuard::isActive()) {
                app(CommandBranchScope::class)->constrainFileLogs($builder, $builder->qualifyColumn('loggable_type'), $builder->qualifyColumn('loggable_id'));
            }
        });
    }

    /**
     * Cache lookup label modul per-request, keyed by loggable_type, supaya
     * halaman index (banyak baris, loggable_type campuran) tidak N+1 query
     * ke tabel permissions.
     */
    private static array $loggableTypeLabelCache = [];

    public function loggableTypeLabel(): Attribute {
        return Attribute::get(function () {
            if (! $this->loggable_type) {
                return null;
            }

            return self::$loggableTypeLabelCache[$this->loggable_type] ??= Permission::where('model', $this->loggable_type)->value('name')
                ?? class_basename($this->loggable_type);
        });
    }

    /** Lampiran, tag, atau penugasan dilepas: dicatat di log dokumennya (W9B-A3). */
    public static function recordRemoval(string $type, string $id, string $en, string $idText, string $name): void {
        $name = '<strong>' . e($name) . '</strong>';

        self::create([
            'user_id'       => Auth::id(),
            'loggable_type' => $type,
            'loggable_id'   => $id,
            'action'        => 'updated',
            'activity'      => ['en' => "{$en} {$name}", 'id' => "{$idText} {$name}"],
        ]);
    }

    protected static function permissions(): array {
        return ['select', 'read'];
    }

    public $translateKey = 'core.log';

    public static function templateLink() {
        return ':code';
    }

    protected static array $searchScope = ['activity', 'user.name'];
    protected array $configColumns      = [
        // Disembunyikan dari tabel; hanya supaya kotak pencarian punya kolom teks.
        'activity' => [
            'type'  => 'string',
            'show'  => false,
            'order' => 8,
        ],
        'loggable' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'code' => [
            'show'      => true,
            'isLink'    => true,
            'dependsOn' => ['created_at', 'user.name'],
            'order'     => 1,
        ],
        'action' => [
            'valueTrans' => 'core.log.action.options',
            'show'       => true,
            'order'      => 2,
            'groupable'  => true,
        ],
        'activity_text' => [
            'type'      => 'html',
            'show'      => true,
            'order'     => 3,
            'dependsOn' => ['activity', 'user.name'],
        ],
        'loggable_type_label' => [
            // Nama modul diterjemahkan saat ditampilkan (`resources/js/lib/defaultLabel.js`).
            'defaultLabel' => true,
            'show'         => true,
            'order'        => 4,
            'dependsOn'    => ['loggable_type'],
        ],
        'type' => [
            'valueTrans' => 'core.log.type.options',
            'show'       => true,
            'order'      => 5,
        ],

        'user' => [
            'show'      => true,
            'order'     => 6,
            'groupable' => true,
        ],
        'created_at' => [
            'type'  => 'datetime',
            'show'  => true,
            'order' => 7,
        ],
        'data_before' => [
            'ignore' => true,
        ],
        'data_after' => [
            'ignore' => true,
        ],

    ];
    public $keyBreadcrumb = 'code';

    /** Kolom jenis morph disembunyikan relasi `loggable`; di sini dipasang lagi sebagai filter modul. */
    public static function computeColumnsFlat(bool $includeIgnore): array {
        $columns   = array_values(array_filter(parent::computeColumnsFlat($includeIgnore), fn (array $column) => $column['name'] !== 'loggable_type'));
        $columns[] = [
            'name'       => 'loggable_type',
            'type'       => 'enum',
            'sortable'   => false,
            'searchable' => true,
            'show'       => false,
            'titleTrans' => 'core.log.columns.loggable_type',
            'options'    => Permission::query()->orderBy('name')->get(['model', 'name'])->unique('model')
                ->map(fn (Permission $permission) => ['value' => $permission->model, 'label' => $permission->name])->values()->all(),
        ];

        return $columns;
    }

    /** Snapshot lama tetap tersimpan utuh; kolom `visibleFor` model yang dicatat dibuang saat dibaca pengguna. */
    public function getAttributeValue($key) {
        return $this->redactSnapshot($key, parent::getAttributeValue($key));
    }

    public function attributesToArray() {
        $attributes = parent::attributesToArray();
        foreach (['data_before', 'data_after'] as $key) {
            if (isset($attributes[$key])) {
                $attributes[$key] = $this->redactSnapshot($key, $attributes[$key]);
            }
        }

        return $attributes;
    }

    private function redactSnapshot(string $key, mixed $value): mixed {
        if (! \in_array($key, ['data_before', 'data_after'], true) || ! \is_array($value) || request()->user() === null) {
            return $value;
        }
        $model = (string) ($this->attributes['loggable_type'] ?? '');

        return ColumnVisibility::redactArray($model, $value, PermissionChecker::forUser(request()));
    }

    public function user() {
        return $this->belongsTo(User::class);
    }

    /** `morphWith` memuat relasi yang dirujuk `templateLink` dokumen; tanpanya label tampil sebagai token mentah. */
    public function loggable() {
        return $this->morphTo('loggable', 'loggable_type', 'loggable_id')->morphWith([
            ApprovalInstanceStep::class => ['approvalInstance.document'],
            PaymentSchedule::class      => ['referenceTo'],
        ]);
    }
}
