<?php

namespace App\Console\Commands\User;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mengisi pivot `user_branch` pengguna lama dari cabang bawaannya (keputusan pemilik produk 5 Desember 2026, SEC-8).
 *
 * Tidak pernah memberi cabang utama, alamat pelanggan/pemasok, cabang terhapus, atau cabang nonaktif: kasus itu
 * dilaporkan untuk diisi manual. Aman dijalankan berulang, karena pengguna yang sudah punya afiliasi sah tidak disentuh.
 */
class BackfillUserBranchesCommand extends Command {
    protected $signature = 'users:backfill-branches
                            {--dry-run : Hanya tampilkan perubahan, tanpa menulis ke database}';
    protected $description = 'Isi afiliasi cabang pengguna lama dari cabang bawaannya';

    public function handle(): int {
        $dryRun = (bool) $this->option('dry-run');
        $added  = [];
        $manual = [];

        $this->withoutAffiliation()->chunkById(500, function ($users) use ($dryRun, &$added, &$manual) {
            $defaults = Branch::query()
                ->withoutGlobalScope('country')
                ->without(['billingCountry', 'shippingCountry'])
                ->withTrashed()
                ->whereKey($users->pluck('default_branch_id')->filter()->unique()->values()->all())
                ->get()
                ->keyBy('id');

            foreach ($users as $user) {
                $branch = $defaults->get($user->default_branch_id);
                $reason = $this->manualReason($user->default_branch_id, $branch);
                $who    = [$user->id, $user->username, $user->email];

                if ($reason !== null) {
                    $manual[] = [...$who, $branch?->name ?? $user->default_branch_id ?? '-', $reason];

                    continue;
                }

                if (! $dryRun) {
                    DB::table('user_branch')->insertOrIgnore([
                        'user_id'    => $user->id,
                        'branch_id'  => $branch->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $added[] = [...$who, $branch->id, $branch->code, $branch->name];
            }
        });

        if ($added !== []) {
            $this->info($dryRun ? 'Afiliasi yang akan ditambahkan:' : 'Afiliasi yang ditambahkan:');
            $this->table(['User ID', 'Username', 'Email', 'Cabang ID', 'Kode', 'Cabang'], $added);
        }

        if ($manual !== []) {
            $this->warn('Perlu diisi manual lewat menu Pengguna:');
            $this->table(['User ID', 'Username', 'Email', 'Cabang bawaan', 'Alasan'], $manual);
        }

        $skipped = User::withTrashed()
            ->where(fn (Builder $query) => $query->whereNotNull('deleted_at')->orWhere('status', FormStatus::INACTIVE->value))
            ->count();

        $this->line(($dryRun ? 'Akan ditambahkan: ' : 'Ditambahkan: ') . \count($added));
        $this->line('Perlu diisi manual: ' . \count($manual));
        $this->line("Dilewati (nonaktif atau terhapus): {$skipped}");

        if ($dryRun) {
            $this->warn('Dry-run: tidak ada data yang ditulis. Periksa daftar di atas, karena cabang bawaan bisa pernah diubah pengguna sendiri.');
        }

        return self::SUCCESS;
    }

    /**
     * Pengguna aktif (tidak nonaktif, tidak terhapus) tanpa satu pun afiliasi ke cabang perusahaan yang belum dihapus.
     *
     * @return Builder<User>
     */
    private function withoutAffiliation(): Builder {
        return User::query()
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhere('status', '!=', FormStatus::INACTIVE->value))
            ->whereDoesntHave('branches', fn (Builder $query) => $query->whereNull('branches.branchable_type')->whereNull('branches.branchable_id'));
    }

    /** Alasan cabang bawaan tidak boleh diberikan otomatis; null bila boleh. */
    private function manualReason(?string $defaultBranchId, ?Branch $branch): ?string {
        return match (true) {
            $defaultBranchId === null                                            => 'cabang bawaan kosong',
            $branch === null                                                     => 'cabang bawaan tidak ditemukan',
            $branch->trashed()                                                   => 'cabang bawaan terhapus',
            $branch->branchable_type !== null || $branch->branchable_id !== null => 'cabang bawaan milik pelanggan/pemasok',
            (bool) $branch->is_main_branch                                       => 'cabang bawaan adalah cabang utama',
            (bool) $branch->is_disabled                                          => 'cabang bawaan nonaktif',
            default                                                              => null,
        };
    }
}
