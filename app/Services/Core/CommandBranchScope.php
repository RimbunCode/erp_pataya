<?php

namespace App\Services\Core;

use App\Models\Core\Command;
use App\Models\Core\CommandRecent;
use App\Models\Scopes\DataTableScope;
use App\Models\User\Permission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Collection;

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
    /** @var list<class-string<EloquentModel>>|null */
    private ?array $guardedModels = null;

    /**
     * Saring baris indeks command: baris dokumen hanya lolos bila dokumen target dan dokumen sumbernya (bila model
     * ber-cabang) boleh dilihat menurut aturan daftar.
     *
     * @param  Builder<Command>  $builder
     */
    public function constrainRecords(Builder $builder): void {
        foreach ($this->guardedModels() as $class) {
            $idQuery = $this->listingIdQuery($class);

            foreach (['target', 'source'] as $side) {
                $builder->where(function (Builder $nested) use ($side, $class, $idQuery): void {
                    $nested->where('type', '!=', 'record')
                        ->orWhereNull("{$side}_model_type")
                        ->orWhere("{$side}_model_type", '!=', $class)
                        ->orWhereIn("{$side}_model_id", $idQuery);
                });
            }
        }
    }

    /**
     * Apakah satu baris indeks command boleh dilihat pengguna saat ini menurut aturan daftar.
     */
    public function canSee(Command $command): bool {
        return $this->canSeeReference($command->type, $command->target_model_type, $command->target_model_id)
            && $this->canSeeReference($command->type, $command->source_model_type, $command->source_model_id);
    }

    /**
     * Saring entri "terakhir dibuka" yang menunjuk dokumen di luar jangkauan cabang aktif (entri dihilangkan, bukan
     * ditampilkan tanpa judul).
     *
     * @param  Collection<int, CommandRecent>  $recents
     * @return Collection<int, CommandRecent>
     */
    public function filterRecents(Collection $recents): Collection {
        $idsByClass = [];
        foreach ($recents as $recent) {
            foreach (['target', 'source'] as $side) {
                $class = (string) $recent->{"{$side}_model_type"};
                $id    = (string) $recent->{"{$side}_model_id"};
                if ($id !== '' && $this->isGuarded($class)) {
                    $idsByClass[$class][$id] = $id;
                }
            }
        }

        if ($idsByClass === []) {
            return $recents;
        }

        $visible = [];
        foreach ($idsByClass as $class => $ids) {
            $visible[$class] = array_flip($this->visibleIds($class, array_values($ids)));
        }

        return $recents
            ->filter(function (CommandRecent $recent) use ($visible): bool {
                foreach (['target', 'source'] as $side) {
                    $class = (string) $recent->{"{$side}_model_type"};
                    $id    = (string) $recent->{"{$side}_model_id"};
                    if ($id !== '' && isset($visible[$class]) && ! isset($visible[$class][$id])) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    private function canSeeReference(?string $type, ?string $class, ?string $id): bool {
        if ($type !== 'record' || ! \is_string($class) || ! \is_string($id) || $id === '' || ! $this->isGuarded($class)) {
            return true;
        }

        return $this->visibleIds($class, [$id]) !== [];
    }

    /**
     * @param  class-string<EloquentModel>  $class
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function visibleIds(string $class, array $ids): array {
        $model = new $class;
        $query = $class::query();
        DataTableScope::applyBranchFilter($query);

        return $query->whereIn($model->getQualifiedKeyName(), $ids)
            ->pluck($model->getKeyName())
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @param  class-string<EloquentModel>  $class
     * @return Builder<EloquentModel>
     */
    private function listingIdQuery(string $class): Builder {
        $model = new $class;
        $query = $class::query();
        DataTableScope::applyBranchFilter($query);

        return $query->select($model->getQualifiedKeyName());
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
