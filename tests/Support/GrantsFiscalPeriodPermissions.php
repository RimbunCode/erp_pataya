<?php

namespace Tests\Support;

use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;

/**
 * Memberi pengguna uji izin lewat peran di database (bukan sesi): penegakan periode dan transisi status membaca peran
 * pengguna (`FiscalPeriodService::userHolds()`), dan middleware menghitung ulang izin sesi dari database begitu
 * ada peran. Untuk `FiscalPeriod`, `FiscalPeriod::initPermissions()` sebaiknya sudah dijalankan (mis. lewat
 * `setUpFinanceFixtures([FiscalPeriod::class])`); model lain dibuatkan baris `Permission` bila belum ada.
 */
trait GrantsFiscalPeriodPermissions {
    /**
     * @param  list<string>  $permissions
     */
    protected function grantFiscalPeriodPermissions(User $user, array $permissions, bool $onlyCreator = false, bool $roleDisabled = false): Role {
        return $this->grantModelPermissions($user, FiscalPeriod::class, $permissions, $onlyCreator, $roleDisabled);
    }

    /**
     * @param  class-string  $model
     * @param  list<string>  $permissions
     */
    protected function grantModelPermissions(User $user, string $model, array $permissions, bool $onlyCreator = false, bool $roleDisabled = false): Role {
        $role = Role::create(['name' => 'test-role-' . uniqid(), 'is_disabled' => $roleDisabled]);
        $user->roles()->attach($role->id);

        $permission = Permission::query()->where('model', $model)->first() ?? Permission::create([
            'name'        => 'Test ' . class_basename($model),
            'model'       => $model,
            'module'      => 'Test',
            'permissions' => $permissions,
        ]);

        RolePermission::create([
            'role_id'       => $role->id,
            'permission_id' => $permission->id,
            'model'         => $model,
            'module'        => $permission->module,
            'name'          => $permission->name,
            'level'         => 0,
            'only_creator'  => $onlyCreator,
            'permissions'   => array_fill_keys($permissions, true),
        ]);

        return $role;
    }

    /** Menghapus semua peran pengguna (dan aturan izinnya) supaya izin berikutnya dihitung dari nol. */
    protected function revokeAllRoles(User $user): void {
        $roleIds = $user->roles()->pluck('roles.id')->all();
        $user->roles()->detach();
        RolePermission::query()->whereIn('role_id', $roleIds)->forceDelete();
        Role::query()->whereIn('id', $roleIds)->forceDelete();
    }

    /**
     * Soft close tanpa memedulikan urutan (D-23 dimatikan) oleh pengguna pembantu yang memegang `close_period`, untuk tes
     * yang hanya butuh "periode tertutup" (Finance Fase 6: siklus tiga status; tutup periode Fase 1 menjadi soft close).
     * Pengguna uji yang sedang login tidak diberi peran, sehingga ia tetap tanpa `post_in_soft_closed`.
     */
    protected function softClosePeriodForTest(FiscalPeriod $period, ?User $closer = null): FiscalPeriod {
        $this->setCloseSequential(false);
        if ($closer === null) {
            $closer = User::factory()->create();
            $this->grantFiscalPeriodPermissions($closer, ['close_period']);
        }
        $this->givePassingCheckRun($period);

        return app(FiscalPeriodService::class)->softClose($period, $closer);
    }

    /**
     * Putaran pemeriksaan terbaru yang selesai, segar, dan lulus untuk `$period` (gerbang soft close dan hard close,
     * Finance Fase 6 Requirement 2.5 dan 2.8): satu item `pass` untuk setiap check blocking terdaftar, ditulis langsung
     * (tanpa menjalankan check). Dimulai pada detik ini: jurnal yang diposting lebih dulu pada detik yang sama atau
     * sebelumnya tidak membuatnya kedaluwarsa, dan transisi sesudahnya memakainya. Pemanggil yang menguji gerbangnya
     * sendiri tidak memakai ini.
     */
    protected function givePassingCheckRun(FiscalPeriod $period, string $status = PeriodCloseRun::STATUS_PASS): PeriodCloseRun {
        $run = PeriodCloseRun::forceCreate([
            'fiscal_period_id' => $period->getKey(),
            'started_at'       => now(),
            'finished_at'      => now(),
            'status'           => $status,
            'stale'            => false,
        ]);

        foreach (app(PeriodCloseService::class)->blockingKeys() as $key) {
            PeriodCloseRunItem::forceCreate([
                'period_close_run_id' => $run->getKey(),
                'check_key'           => $key,
                'severity'            => 'blocking',
                'status'              => PeriodCloseRun::STATUS_PASS,
                'message'             => 'ok',
                'details'             => [],
            ]);
        }

        return $run;
    }

    protected function setCloseSequential(bool $sequential): void {
        app(SettingsService::class)->update(FinanceSetting::class, ['close_sequential' => $sequential]);
    }

    protected function switchPeriodEnforcement(bool $enforce = true): void {
        app(SettingsService::class)->update(FinanceSetting::class, ['enforce_fiscal_period' => $enforce]);
    }
}
