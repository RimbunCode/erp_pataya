<?php

namespace App\Services\Core;

use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\Command;
use App\Models\Core\CommandRecent;
use App\Models\Core\File;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\Log;
use App\Models\Core\Todo;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Warehouse;
use App\Models\Scopes\DataTableScope;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\Lookup\LookupParentScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pembatasan cabang untuk pencarian command dan daftar "terakhir dibuka" (lanjutan SEC-10, 13 Desember 2026).
 *
 * Indeks command tidak punya kolom cabang, jadi baris dokumen (record) dinilai lewat dokumen yang ditunjuknya: dokumen
 * dari model ber-cabang hanya tampil bila dokumennya lolos aturan DAFTAR (`DataTableScope::applyBranchFilter`: cabang
 * aktif; cabang utama melihat semua yang ia punya; aturan finance ikut). Satu aturan dengan daftar, bukan aturan baru.
 * Model tanpa kolom cabang (dan Ticket Helpdesk, yang dikecualikan dari Aturan Cabang) tidak disaring. Baris navigasi
 * tidak punya dokumen sehingga tidak disaring.
 */
class CommandBranchScope {
    /**
     * Model anak tanpa kolom cabang dan nama relasi polimorfik ke dokumen induk yang menentukan cabangnya.
     *
     * @var array<class-string<EloquentModel>, string>
     */
    private const array CHILD_DOCUMENTS = [
        ApprovalInstance::class  => 'document',
        GlPostingStatus::class   => 'referenceable',
        PaymentSchedule::class   => 'payment_scheduleable',
        PaymentAllocation::class => 'allocatable',
    ];

    /** Tanpa kolom cabang, tetapi daftarnya mengikuti cabang gudang atau dokumen rujukan. */
    private const array LISTED_BY_PARENT = [StockLedgerEntry::class, Log::class, Todo::class];

    /** @var list<class-string<EloquentModel>>|null */
    private ?array $guardedModels = null;

    /**
     * Saring baris indeks command (atau entri "terakhir dibuka", kolomnya sama): baris dokumen hanya lolos bila dokumen
     * target dan dokumen sumbernya (bila model ber-cabang) boleh dilihat menurut aturan daftar. Model yang aturan
     * daftarnya tidak menambah syarat bagi pengguna ini (mis. pengguna cabang utama di cabang utama) dilewati.
     *
     * @param  Builder<Command>|Builder<CommandRecent>  $builder
     */
    public function constrainRecords(Builder $builder): void {
        // Berkas tidak punya halaman; namanya hanya untuk yang boleh membukanya (`FileAccess`), jadi tidak diindeks ke pencarian.
        $builder->where(fn (Builder $records) => $records->whereNull('target_model_type')->orWhere('target_model_type', '!=', File::class));
        // Log berkas juga tidak dicari sama sekali: menilainya per berkas terlalu mahal untuk tiap ketikan.
        $fileLogs = DB::table('logs')->select('id')->where('loggable_type', File::class);
        $builder->where(fn (Builder $records) => $records->whereNull('target_model_type')->orWhere('target_model_type', '!=', Log::class)->orWhereNotIn('target_model_id', $fileLogs));

        foreach ([...$this->guardedModels(), ...self::LISTED_BY_PARENT] as $class) {
            $idQuery = $this->commandIdQuery($class);
            if ($idQuery === null) {
                continue;
            }

            $builder->where(function (Builder $nested) use ($class, $idQuery): void {
                $nested->where('type', '!=', 'record')
                    ->orWhereNull('target_model_type')
                    ->orWhere('target_model_type', '!=', $class)
                    ->orWhereIn('target_model_id', $idQuery);
            });

            // Sisi sumber yang sama dengan target sudah dinilai di atas; subquery hanya untuk sumber yang berbeda.
            $builder->where(function (Builder $nested) use ($class, $idQuery): void {
                $nested->where('type', '!=', 'record')
                    ->orWhereNull('source_model_type')
                    ->orWhere('source_model_type', '!=', $class)
                    ->orWhere(fn (Builder $same) => $same->whereColumn('source_model_type', 'target_model_type')->whereColumn('source_model_id', 'target_model_id'))
                    ->orWhereIn('source_model_id', $idQuery);
            });
        }
    }

    /**
     * Saring tabel dengan pasangan kolom polimorfik (jenis, id) menurut aturan DAFTAR, mis. log aktivitas: baris yang
     * menunjuk dokumen ber-cabang hanya lolos bila dokumennya terlihat di daftar pengguna. Baris dengan jenis lain atau
     * tanpa dokumen tidak disaring. Data anak tanpa cabang sendiri (`CHILD_DOCUMENTS`) dinilai lewat dokumen
     * induknya.
     *
     * @param  Builder<EloquentModel>  $builder
     */
    public function constrainMorphed(Builder $builder, string $typeColumn, string $idColumn): void {
        // Sebelum jalan pintas cabang utama: log berkas mengikuti izin berkasnya untuk semua pengguna.
        if ($typeColumn === 'loggable_type') {
            $this->constrainFileLogs($builder, $typeColumn, $idColumn);
        }

        $this->constrainDocuments($builder, $typeColumn, $idColumn);
    }

    /** @param  Builder<covariant EloquentModel>  $builder */
    private function constrainDocuments(Builder $builder, string $typeColumn, string $idColumn): void {
        if (! $this->constrainGuarded($builder, $typeColumn, $idColumn)) {
            return;
        }

        $visible = [];
        foreach (self::CHILD_DOCUMENTS as $class => $morph) {
            $visible[$class] = $class::query()->withoutGlobalScopes()->select('id');
            $this->constrainGuarded($visible[$class], "{$morph}_type", "{$morph}_id");
        }
        // Alokasi juga memuat nilai pembayarannya, jadi Payment Entry-nya harus terlihat (sama dengan `FinanceBranchAccess::scopeAllocations`).
        $payments = $this->isGuarded(PaymentEntry::class) ? $this->listingIdQuery(PaymentEntry::class, true) : null;
        if ($payments !== null) {
            $visible[PaymentAllocation::class]->where(fn (Builder $paid) => $paid->whereNull('payment_entry_id')->orWhereIn('payment_entry_id', $payments));
        }
        // Tugas perawatan tidak punya kolom cabang: dinilai lewat maintenance induknya.
        $maintenances = $this->isGuarded(AssetMaintenance::class) ? $this->listingIdQuery(AssetMaintenance::class, true) : null;
        if ($maintenances !== null) {
            $visible[AssetMaintenanceTask::class] = AssetMaintenanceTask::withTrashed()->select('id')->whereIn('asset_maintenance_id', $maintenances);
        }
        // Kartu stok mengikuti cabang gudangnya, sama dengan halamannya.
        $warehouses = $this->isGuarded(Warehouse::class) ? $this->listingIdQuery(Warehouse::class, true) : null;
        if ($warehouses !== null) {
            $visible[StockLedgerEntry::class] = StockLedgerEntry::query()->withoutGlobalScopes()->select('id')->whereIn('warehouse_id', $warehouses);
        }
        $visible[ApprovalInstanceStep::class] = ApprovalInstanceStep::query()->withoutGlobalScopes()->select('id')
            ->whereIn('approval_instance_id', $visible[ApprovalInstance::class]);

        foreach ($visible as $class => $ids) {
            $builder->where(function (Builder $nested) use ($class, $ids, $typeColumn, $idColumn): void {
                $nested->whereNull($typeColumn)
                    ->orWhere($typeColumn, '!=', $class)
                    ->orWhereIn($idColumn, $ids);
            });
        }
    }

    /**
     * Dokumen yang menentukan cabang sebuah log: untuk data anak (`CHILD_DOCUMENTS`), dokumen induknya.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function loggedDocument(?string $class, ?string $id): array {
        if ($class === ApprovalInstanceStep::class) {
            [$class, $id] = [ApprovalInstance::class, ApprovalInstanceStep::withTrashed()->whereKey($id)->value('approval_instance_id')];
        }
        if ($class === AssetMaintenanceTask::class) {
            return [AssetMaintenance::class, AssetMaintenanceTask::withTrashed()->whereKey($id)->value('asset_maintenance_id')];
        }
        if ($class === StockLedgerEntry::class) {
            return [Warehouse::class, StockLedgerEntry::query()->withoutGlobalScopes()->whereKey($id)->value('warehouse_id')];
        }
        $morph = self::CHILD_DOCUMENTS[$class] ?? null;
        $row   = $morph === null ? null : $class::query()->withoutGlobalScopes()->whereKey($id)->toBase()->first(["{$morph}_type as type", "{$morph}_id as id"]);

        return $row === null ? [$class, $id] : [$row->type, $row->id];
    }

    /**
     * @param  Builder<covariant EloquentModel>  $builder
     * @return bool apakah ada syarat yang ditambahkan (pengguna cabang utama melihat semua)
     */
    private function constrainGuarded(Builder $builder, string $typeColumn, string $idColumn): bool {
        $constrained = false;
        foreach ($this->guardedModels() as $class) {
            $idQuery = $this->listingIdQuery($class, true);
            if ($idQuery === null) {
                continue;
            }

            $constrained = true;
            $builder->where(function (Builder $nested) use ($class, $idQuery, $typeColumn, $idColumn): void {
                $nested->whereNull($typeColumn)
                    ->orWhere($typeColumn, '!=', $class)
                    ->orWhereIn($idColumn, $idQuery);
            });
        }

        return $constrained;
    }

    /**
     * Apakah dokumen (jenis dan id) boleh dilihat pengguna saat ini menurut aturan daftar. Jenis tanpa kolom cabang atau
     * tanpa dokumen selalu boleh.
     */
    public function canSeeDocument(?string $class, ?string $id): bool {
        if ($class === File::class) {
            $file = File::withTrashed()->withoutGlobalScope('lookupOwnFiles')->find($id);

            return $file !== null && ($file->mime_type === 'folder' || FileAccess::allows($file, Auth::user(), session('currentBranch')));
        }

        return $this->canSeeReference('record', $class, $id, true);
    }

    /**
     * Log berkas hanya untuk yang boleh membuka berkasnya (folder selalu), sebagai satu subquery `FileAccess`.
     *
     * @param  Builder<covariant EloquentModel>  $builder
     */
    public function constrainFileLogs(Builder $builder, string $typeColumn = 'loggable_type', string $idColumn = 'loggable_id'): void {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }
        $logged = DB::table('logs')->select('loggable_id')->where('loggable_type', File::class);
        $files  = File::withTrashed()->withoutGlobalScope('lookupOwnFiles')->select('files.id')
            ->tap(fn (Builder $query) => FileAccess::constrainListing($query, $user, session('currentBranch'), $logged));

        $builder->where(fn (Builder $logs) => $logs->whereNull($typeColumn)->orWhere($typeColumn, '!=', File::class)->orWhereIn($idColumn, $files));
    }

    /**
     * Log alokasi memuat nilai pembayaran, jadi selain dokumen induknya, Payment Entry-nya juga harus terlihat (sama
     * dengan penyaringan daftar di `constrainMorphed`). Jenis lain selalu boleh.
     */
    public function canSeeAllocationPayment(?string $class, ?string $id): bool {
        return $class !== PaymentAllocation::class
            || $this->canSeeDocument(PaymentEntry::class, PaymentAllocation::query()->withoutGlobalScopes()->whereKey($id)->value('payment_entry_id'));
    }

    /**
     * Dari kumpulan id satu model, yang boleh dilihat pengguna saat ini menurut aturan daftar (urutan masukan dijaga).
     * Model tanpa kolom cabang tidak disaring.
     *
     * @param  class-string<EloquentModel>  $class
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function visibleDocumentIds(string $class, array $ids): array {
        if ($ids === [] || ! $this->isGuarded($class)) {
            return $ids;
        }
        $visible = array_flip($this->visibleIds($class, $ids, true));

        return array_values(array_filter($ids, fn (string $id): bool => isset($visible[$id])));
    }

    /**
     * Apakah satu baris indeks command boleh dilihat pengguna saat ini menurut aturan daftar.
     */
    public function canSee(Command $command): bool {
        return $this->canSeeSide($command->type, $command->target_model_type, $command->target_model_id)
            && $this->canSeeSide($command->type, $command->source_model_type, $command->source_model_id);
    }

    private function canSeeSide(?string $type, ?string $class, ?string $id): bool {
        if ($type === 'record' && \is_string($id) && \in_array($class, self::LISTED_BY_PARENT, true)) {
            $listed = $this->commandIdQuery($class);

            return $listed === null || $listed->whereKey($id)->exists();
        }

        return $this->canSeeReference($type, $class, $id);
    }

    /**
     * Id yang lolos aturan daftarnya, untuk pencarian command. Model tanpa kolom cabang di `LISTED_BY_PARENT` memakai
     * aturan daftar halamannya sendiri.
     *
     * @param  class-string<EloquentModel>  $class
     * @return Builder<EloquentModel>|null null bila aturan daftar tidak menambah syarat apa pun
     */
    private function commandIdQuery(string $class): ?Builder {
        if (! \in_array($class, self::LISTED_BY_PARENT, true)) {
            return $this->listingIdQuery($class);
        }

        $query = $class::query();
        match ($class) {
            StockLedgerEntry::class => LookupParentScope::whereParentVisible($query, 'warehouse'),
            Log::class              => $this->constrainDocuments($query, 'loggable_type', 'loggable_id'),
            Todo::class             => $this->constrainDocuments($query, 'reference_type', 'reference_id'),
        };

        return $query->getQuery()->wheres === [] ? null : $query->select((new $class)->getQualifiedKeyName());
    }

    private function canSeeReference(?string $type, ?string $class, ?string $id, bool $withTrashed = false): bool {
        if ($type !== 'record' || ! \is_string($class) || ! \is_string($id) || $id === '' || ! $this->isGuarded($class)) {
            return true;
        }

        return $this->visibleIds($class, [$id], $withTrashed) !== [];
    }

    /**
     * @param  class-string<EloquentModel>  $class
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function visibleIds(string $class, array $ids, bool $withTrashed = false): array {
        $model = new $class;
        $query = $this->baseQuery($class, $withTrashed);
        DataTableScope::applyBranchFilter($query);

        return $query->whereIn($model->getQualifiedKeyName(), $ids)
            ->pluck($model->getKeyName())
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @param  class-string<EloquentModel>  $class
     * @return Builder<EloquentModel>|null null bila aturan daftar tidak menambah syarat apa pun
     */
    private function listingIdQuery(string $class, bool $withTrashed = false): ?Builder {
        $model = new $class;
        $query = $this->baseQuery($class, $withTrashed);
        DataTableScope::applyBranchFilter($query);
        if ($query->getQuery()->wheres === []) {
            return null;
        }

        return $query->select($model->getQualifiedKeyName());
    }

    /**
     * Dokumen terhapus lunak tetap dinilai bila diminta (log aktivitas tetap menunjuk dokumen yang sudah dihapus).
     *
     * @param  class-string<EloquentModel>  $class
     * @return Builder<EloquentModel>
     */
    private function baseQuery(string $class, bool $withTrashed): Builder {
        $query = $class::query();
        if ($withTrashed && \in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }

        return $query;
    }

    private function isGuarded(string $class): bool {
        return \in_array($class, $this->guardedModels(), true);
    }

    /**
     * Model terdaftar di izin yang punya kolom cabang (himpunan yang sama dengan penjaga rincian `BranchAccess`).
     *
     * @return list<class-string<EloquentModel>>
     */
    private function guardedModels(): array {
        if ($this->guardedModels !== null) {
            return $this->guardedModels;
        }

        return $this->guardedModels = Permission::query()
            ->whereNotNull('model')
            ->pluck('model')
            ->filter(fn ($class) => \is_string($class) && $class !== '' && class_exists($class) && BranchAccess::isDocumentGuarded($class))
            ->unique()
            ->values()
            ->all();
    }
}
