<?php

namespace Database\Seeders;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdministratorSeeder extends Seeder {
    public const MIN_INITIAL_PASSWORD_LENGTH = 12;

    /**
     * Run the database seeds.
     */
    public function run(): void {
        DB::transaction(function (): void {
            $defaultBranch = Branch::query()
                ->where('is_main_branch', true)
                ->whereNull('branchable_type')
                ->whereNull('branchable_id')
                ->firstOrFail();

            $permissions = Permission::query()
                ->orderBy('module')
                ->orderBy('name')
                ->get();

            // Lingkungan lokal atau testing (BUKAN sekadar APP_DEBUG, yang kadang dinyalakan sementara di server): sandi tetap
            // `admin` untuk pengujian. Lingkungan lain: sandi dari env `ADMIN_INITIAL_PASSWORD`
            // (config `app.admin_initial_password`, minimal 12 karakter) atau acak. Sandi TIDAK PERNAH dicetak, supaya tidak
            // masuk log CI/Actions; operator mengatur sandi lewat `php artisan users:set-password admin`.
            $configuredPassword = (string) config('app.admin_initial_password');
            $isLocal            = app()->environment('local', 'testing');
            $useConfigured      = ! $isLocal && mb_strlen($configuredPassword) >= self::MIN_INITIAL_PASSWORD_LENGTH;
            $passwordAdmin      = $isLocal
                ? 'admin'
                : ($useConfigured ? $configuredPassword : Str::password(32));
            // Akun admin yang sengaja dihapus (soft delete) tidak dibuat ulang dan sandi baru tidak dicetak.
            $adminDeleted = User::withoutGlobalScope('exclude_example_data')->onlyTrashed()->where('username', 'admin')->exists();
            $adminUser    = $adminDeleted ? null : User::withoutGlobalScope('exclude_example_data')
                ->firstOrCreate(
                    ['username' => 'admin'],
                    [
                        'name'              => 'Administrator',
                        'email'             => 'test@example.com',
                        'email_verified_at' => now(),
                        'password'          => bcrypt($passwordAdmin),
                        'default_branch_id' => $defaultBranch->id,
                        'remember_token'    => Str::random(10),
                        'status'            => FormStatus::ACTIVE,
                    ],
                );
            // Seeder ini "buat bila belum ada": akun, peran, dan aturan izin yang sudah ada TIDAK ditimpa, supaya pengetatan
            // akses oleh admin (akun dinonaktifkan, peran dinonaktifkan atau dihapus, aturan izin diubah) tidak batal saat
            // seeder dijalankan ulang (pengetatan akses, 17 Desember 2026).
            if ($adminUser?->wasRecentlyCreated) {
                $adminUser->branches()->syncWithoutDetaching([$defaultBranch->id]);
                if (! $isLocal) {
                    // Tanpa nilai sandi: hanya sumbernya.
                    if (! $useConfigured && $configuredPassword !== '') {
                        $this->command?->warn('ADMIN_INITIAL_PASSWORD diabaikan karena kurang dari ' . self::MIN_INITIAL_PASSWORD_LENGTH . ' karakter.');
                    }
                    $this->command?->warn($useConfigured
                        ? 'Akun admin dibuat dengan sandi dari ADMIN_INITIAL_PASSWORD. Ganti sandi setelah login pertama, lalu hapus variabel itu dari .env server dan jalankan php artisan optimize.'
                        : 'Akun admin dibuat dengan sandi acak yang tidak ditampilkan. Atur sandi di server: php artisan users:set-password admin');
                }
            }

            $newRoleIds = [];
            foreach ($this->defaultRoles() as $roleDefinition) {
                $normalizedRoleDefinition = $this->normalizeRoleDefinition($roleDefinition);

                $role = Role::withTrashed()->where('name', $normalizedRoleDefinition['name'])->first();
                if ($role?->trashed()) {
                    // Peran bawaan yang sengaja dihapus admin tidak dihidupkan lagi.
                    continue;
                }
                if ($role === null) {
                    $role = Role::create([
                        'name'        => $normalizedRoleDefinition['name'],
                        'description' => $normalizedRoleDefinition['description'],
                        'is_disabled' => $normalizedRoleDefinition['is_disabled'] ?? false,
                    ]);
                    $newRoleIds[] = $role->id;
                }

                $permissionPayloads = $this->buildRolePermissionPayloads($permissions, $normalizedRoleDefinition);
                $this->addMissingRolePermissions($role, $permissionPayloads);
            }

            // Hanya peran yang baru dibuat yang dipasang ke admin; peran lama yang dicabut dari admin tidak dipasang lagi.
            $adminUser?->roles()->syncWithoutDetaching($newRoleIds);
        });
    }

    /**
     * @phpstan-type PermissionProfile string|array<int, string>|array<int, string|array<int, string>>
     * @phpstan-type ProfileOnlyCreator null|string|array<int, string>
     * @phpstan-type ModelDefinition string|array{
     *     profile?: PermissionProfile,
     *     profile_only_creator?: ProfileOnlyCreator,
     * }
     * @phpstan-type ModuleDefinition string|array<int|string, ModelDefinition>|array{
     *     profile?: PermissionProfile,
     *     profile_only_creator?: ProfileOnlyCreator,
     *     models?: '*'|array<int|string, ModelDefinition>
     * }
     * @phpstan-type RoleDefinition array{
     *     name: string,
     *     description: string,
     *     modules: '*'|array<int|string, ModuleDefinition>,
     *     profile?: PermissionProfile,
     *     profile_only_creator?: ProfileOnlyCreator,
     *     is_disabled?: bool
     * }
     * @phpstan-type PermissionScope array{
     *     module: '*'|string,
     *     model: null|string,
     *     profile: PermissionProfile,
     *     profile_only_creator: ProfileOnlyCreator,
     * }
     * @phpstan-type PermissionPayload array{
     *     permission_id: string,
     *     name: string,
     *     module: string,
     *     model: string,
     *     is_submitable: bool,
     *     level: int,
     *     only_creator: bool,
     *     permissions: array<string, bool>
     * }
     *
     * @return array<int, RoleDefinition>
     */
    private function defaultRoles(): array {
        return [
            [
                'name'        => 'System Manager',
                'description' => 'Manage core data and global ERP configuration.',
                'modules'     => '*',
                'profile'     => ['full', 'read_only', 'create'],
            ],
            [
                'name'        => 'User & Access Administrator',
                'description' => 'Manage users, roles, and access configuration.',
                'modules'     => ['User'],
                'profile'     => 'full',
            ],
            [
                'name'        => 'Master Data Administrator',
                'description' => 'Manage core data and global ERP configuration.',
                'modules'     => ['Core'],
                'profile'     => 'full',
            ],
            [
                'name'        => 'Sales Officer',
                'description' => 'Handle day-to-day sales transactions.',
                'modules'     => [
                    'Sales',
                    'Inventory' => [
                        'models' => ['Items', 'Categories', 'Units', 'Attributes'],
                    ],
                ],
                'profile' => 'operator',
            ],
            [
                'name'        => 'Purchasing Officer',
                'description' => 'Handle day-to-day purchasing transactions.',
                'modules'     => ['Purchase'],
                'profile'     => 'operator',
            ],
            [
                'name'        => 'Item Master',
                'description' => 'Manage item master data.',
                'modules'     => [
                    'Inventory' => [
                        'only_creator' => true,
                        'models'       => ['Items', 'Categories', 'Units', 'Attributes'],
                    ],
                ],
                'profile' => 'operator',
            ],
            [
                'name'        => 'Warehouse Officer',
                'description' => 'Manage inventory and warehouse operations.',
                'modules'     => ['Inventory', 'Service'],
                'profile'     => 'operator',
            ],
            [
                'name'        => 'Finance Officer',
                'description' => 'Manage accounting and financial transactions.',
                'modules'     => ['Finances'],
                'profile'     => 'operator',
                // Pembuatan tahun fiskal hanya untuk profil `full` (Q-P1-15, 2026-11-12): operator tidak mendapat `create`.
                'scope_overrides' => [
                    ['module' => 'Finances', 'model' => 'Fiscal Years', 'profile' => ['select', 'read', 'write', 'submit', 'print', 'import', 'export', 'share']],
                    ['module' => 'Finances', 'model' => 'Fiscal Periods', 'profile' => ['select', 'read', 'write', 'submit', 'print', 'import', 'export', 'share']],
                    // Posting Profile baca-saja untuk operator (Q-P2-15, 2026-11-13): akun default posting hanya diubah profil `full`.
                    ['module' => 'Finances', 'model' => 'Posting Profiles', 'profile' => ['select', 'read']],
                    // Jadwal pembayaran SO/PO ikut tersalin ke faktur hanya bila pemilih bisa membaca induknya (10 Desember 2026,
                    // disetujui pemilik produk): Finance Officer memegang `select` saja atas Sales Order dan Purchase Order.
                    ['module' => 'Sales', 'model' => 'Sales Orders', 'profile' => ['select']],
                    ['module' => 'Purchase', 'model' => 'Purchase Orders', 'profile' => ['select']],
                ],
            ],
            [
                'name'        => 'Approver',
                'description' => 'Review and approve operational documents.',
                'modules'     => ['Core', 'Sales', 'Purchase', 'Inventory', 'Service', 'Finances'],
                'profile'     => 'approval',
            ],
            [
                'name'        => 'Auditor',
                'description' => 'Read-only access across all ERP modules.',
                'modules'     => '*',
                'profile'     => 'read_only',
            ],
        ];
    }

    private function normalizeRoleDefinition(array $roleDefinition) {
        $modules = $roleDefinition['modules'] ?? '*';
        if (\is_array($modules) && $modules === ['*']) {
            $modules = '*';
        }
        $roleDefinition['modules'] = $modules;
        $roleDefinition['profile'] ??= 'read_only';
        $roleDefinition['profile_only_creator'] ??= null;

        return $roleDefinition;
    }

    private function buildRolePermissionPayloads(Collection $permissions, array $roleDefinition) {
        $payloadsByKey = [];

        foreach ($this->resolvePermissionScopes($roleDefinition) as $scope) {
            $scopedPermissions = $this->filterPermissionsByScope($permissions, $scope['module'], $scope['model']);

            foreach ($scopedPermissions as $permission) {
                foreach (
                    $this->buildPermissionPayloads(
                        $permission,
                        $scope['profile'],
                        $scope['profile_only_creator'],
                    ) as $payload
                ) {
                    $payloadKey                 = $this->permissionPayloadKey((array) $payload);
                    $payloadsByKey[$payloadKey] = $payload;
                }
            }
        }

        return collect($payloadsByKey);
    }

    private function resolvePermissionScopes(array $roleDefinition): array {
        $roleProfile            = $roleDefinition['profile'];
        $roleProfileOnlyCreator = $roleDefinition['profile_only_creator'] ?? null;
        $modules                = $roleDefinition['modules'];

        if ($modules === '*') {
            return [
                $this->makeScope('*', null, $roleProfile, $roleProfileOnlyCreator),
            ];
        }

        $scopes = [];
        foreach ($modules as $moduleKey => $moduleDefinition) {
            if (\is_int($moduleKey)) {
                $moduleName = (string) $moduleDefinition;
                $scopes[]   = $this->makeScope($moduleName, null, $roleProfile, $roleProfileOnlyCreator);

                continue;
            }

            foreach (
                $this->resolveModuleScopes(
                    (string) $moduleKey,
                    $moduleDefinition,
                    $roleProfile,
                    $roleProfileOnlyCreator,
                ) as $scope
            ) {
                $scopes[] = $scope;
            }
        }

        // Scope yang ditambahkan belakangan menimpa scope sebelumnya (payload dikunci per permission).
        foreach ($roleDefinition['scope_overrides'] ?? [] as $override) {
            $scopes[] = $this->makeScope($override['module'], $override['model'] ?? null, $override['profile'], $roleProfileOnlyCreator);
        }

        return $scopes;
    }

    private function resolveModuleScopes(
        string $moduleName,
        string|array $moduleDefinition,
        array|string $roleProfile,
        array|string|null $roleProfileOnlyCreator,
    ): array {
        if (\is_string($moduleDefinition)) {
            return [
                $this->makeScope($moduleName, null, $moduleDefinition, $roleProfileOnlyCreator),
            ];
        }

        if (! \is_array($moduleDefinition)) {
            return [
                $this->makeScope($moduleName, null, $roleProfile, $roleProfileOnlyCreator),
            ];
        }

        if (! $this->hasAnyConfigKey($moduleDefinition, ['profile', 'profile_only_creator', 'only_creator', 'models'])) {
            return $this->resolveModelScopes($moduleName, $moduleDefinition, $roleProfile, $roleProfileOnlyCreator);
        }

        $moduleProfile            = $moduleDefinition['profile'] ?? $roleProfile;
        $moduleProfileOnlyCreator = $moduleDefinition['profile_only_creator'] ?? $roleProfileOnlyCreator;
        $moduleModels             = $moduleDefinition['models'] ?? '*';

        if ($moduleModels === '*') {
            return [
                $this->makeScope($moduleName, null, $moduleProfile, $moduleProfileOnlyCreator),
            ];
        }

        if (\is_string($moduleModels)) {
            return [
                $this->makeScope($moduleName, $moduleModels, $moduleProfile, $moduleProfileOnlyCreator),
            ];
        }

        if (! \is_array($moduleModels)) {
            return [
                $this->makeScope($moduleName, null, $moduleProfile, $moduleProfileOnlyCreator),
            ];
        }

        return $this->resolveModelScopes($moduleName, $moduleModels, $moduleProfile, $moduleProfileOnlyCreator);
    }

    private function resolveModelScopes(
        string $moduleName,
        array $modelDefinitions,
        array|string $baseProfile,
        array|string|null $baseProfileOnlyCreator,
    ): array {
        $scopes = [];

        foreach ($modelDefinitions as $modelKey => $modelDefinition) {
            if (\is_int($modelKey)) {
                if (! \is_string($modelDefinition)) {
                    continue;
                }

                $scopes[] = $this->makeScope($moduleName, $modelDefinition, $baseProfile, $baseProfileOnlyCreator);

                continue;
            }

            $modelProfile            = $baseProfile;
            $modelProfileOnlyCreator = $baseProfileOnlyCreator;
            $modelName               = (string) $modelKey;

            if (\is_string($modelDefinition)) {
                $modelProfile = $modelDefinition;
            } elseif (\is_array($modelDefinition)) {
                if ($this->hasAnyConfigKey($modelDefinition, ['profile', 'profile_only_creator', 'only_creator'])) {
                    $modelProfile            = $modelDefinition['profile'] ?? $baseProfile;
                    $modelProfileOnlyCreator = $modelDefinition['profile_only_creator'] ?? $baseProfileOnlyCreator;
                } else {
                    $modelProfile = $modelDefinition;
                }
            }

            $scopes[] = $this->makeScope($moduleName, $modelName, $modelProfile, $modelProfileOnlyCreator);
        }

        return $scopes;
    }

    private function makeScope(
        string $module,
        ?string $model,
        array|string $profile,
        array|string|null $profileOnlyCreator,
    ): array {
        return [
            'module'               => $module,
            'model'                => $model,
            'profile'              => $profile,
            'profile_only_creator' => $profileOnlyCreator,
        ];
    }

    /**
     * @param  Collection<int, Permission>  $permissions
     * @return Collection<int, Permission>
     */
    private function filterPermissionsByScope(Collection $permissions, string $module, ?string $modelName): Collection {
        $filteredPermissions = ($module === '*')
            ? $permissions
            : $permissions->where('module', $module);

        if ($modelName !== null) {
            $filteredPermissions = $filteredPermissions->where('name', $modelName);
        }

        return $filteredPermissions->values();
    }

    private function buildPermissionPayloads(
        Permission $permission,
        array|string $profile,
        array|string|null $profileOnlyCreator,
    ): array {
        $permissionKeys = (array) $permission->permissions;
        $payloads       = [];

        if ($profileOnlyCreator !== null && $permission->allow_only_creator) {
            $permissionFlags = $this->resolvePermissionFlags($permissionKeys, false);
            if ($this->hasAnyAllowedPermission($permissionFlags)) {
                $payloads[] = $this->toPermissionPayload(
                    $permission,
                    0,
                    true,
                    $permissionFlags,
                );
            }
        }

        if ($this->isLeveledProfile($profile)) {
            $isValidOnZeroLevel = true;

            foreach ($profile as $level => $profileAtLevel) {
                if (! $isValidOnZeroLevel) {
                    break;
                }

                if (! \is_int($level) || (! \is_string($profileAtLevel) && ! \is_array($profileAtLevel))) {
                    continue;
                }

                $permissionFlags = $this->resolvePermissionFlags($permissionKeys, $profileAtLevel, $level > 0);
                $isValid         = $this->hasAnyAllowedPermission($permissionFlags);

                if ($level === 0) {
                    $isValidOnZeroLevel = $isValid;
                } elseif (! $permission->is_submitable) {
                    break;
                }

                if (! $isValid) {
                    continue;
                }

                $payloads[] = $this->toPermissionPayload($permission, $level, false, $permissionFlags);
            }

            return $payloads;
        }

        $permissionFlags = $this->resolvePermissionFlags($permissionKeys, $profile);
        if ($this->hasAnyAllowedPermission($permissionFlags)) {
            $payloads[] = $this->toPermissionPayload($permission, 0, false, $permissionFlags);
        }

        return $payloads;
    }

    private function isLeveledProfile(array|string $profile): bool {
        if (\is_string($profile)) {
            return false;
        }

        foreach ($profile as $profileItem) {
            if (\is_array($profileItem)) {
                return true;
            }

            if (\is_string($profileItem) && \in_array($profileItem, ['full', 'read_only', 'operator', 'approval'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $definition
     * @param  array<int, string>  $keys
     */
    private function hasAnyConfigKey(array $definition, array $keys): bool {
        foreach ($keys as $key) {
            if (\array_key_exists($key, $definition)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, bool>  $permissionFlags
     */
    private function hasAnyAllowedPermission(array $permissionFlags): bool {
        return \in_array(true, $permissionFlags, true);
    }

    private function toPermissionPayload(
        Permission $permission,
        int $level,
        bool $onlyCreator,
        array $permissionFlags,
    ): array {
        return [
            'permission_id' => (string) $permission->id,
            'name'          => (string) $permission->name,
            'module'        => (string) $permission->module,
            'model'         => (string) $permission->model,
            'is_submitable' => (bool) $permission->is_submitable,
            'level'         => $level,
            'only_creator'  => $onlyCreator,
            'permissions'   => $permissionFlags,
        ];
    }

    private function permissionPayloadKey(array $payload): string {
        return $payload['permission_id'] . '|' . $payload['level'] . '|' . ($payload['only_creator'] ? '1' : '0');
    }

    /**
     * Menambah aturan izin yang belum pernah ada pada peran (termasuk yang sudah dihapus lunak). Aturan yang sudah ada
     * tidak diubah atau dihapus, kecuali kunci aksi BARU (mis. aksi yang ditambah rilis pada model lama) yang belum ada
     * di JSON `permissions`: kunci itu ditambahkan dengan nilai profil seeder. Kunci yang sudah ada (true atau false
     * hasil pengaturan admin) tidak diubah, dan aturan yang dicabut admin tidak dihidupkan lagi.
     */
    private function addMissingRolePermissions(Role $role, Collection $permissionPayloads): void {
        $existingRules = RolePermission::withTrashed()
            ->where('role_id', $role->id)
            // Baris hidup terakhir, supaya menang atas baris terhapus berkunci sama pada keyBy.
            ->orderByRaw('(deleted_at is null) asc')
            ->get()
            ->keyBy(fn (RolePermission $rolePermission): string => $this->permissionPayloadKey(
                $rolePermission->only(['permission_id', 'level', 'only_creator']),
            ));

        foreach ($permissionPayloads as $key => $payload) {
            $existing = $existingRules->get($key);
            if ($existing !== null) {
                if ($existing->trashed()) {
                    continue;
                }

                $current = (array) $existing->permissions;
                $missing = array_diff_key($payload['permissions'], $current);
                if ($missing !== []) {
                    $existing->update(['permissions' => [...$current, ...$missing]]);
                }

                continue;
            }

            RolePermission::create([
                'role_id'       => $role->id,
                'permission_id' => $payload['permission_id'],
                'level'         => $payload['level'],
                'only_creator'  => $payload['only_creator'],
                'name'          => $payload['name'],
                'module'        => $payload['module'],
                'model'         => $payload['model'],
                'is_submitable' => $payload['is_submitable'],
                'permissions'   => $payload['permissions'],
            ]);
        }
    }

    /**
     * @param  array<int, string>  $permissionKeys
     * @return array<string, bool>
     */
    private function resolvePermissionFlags(array $permissionKeys, array|string $profile, bool $notZeroLevel = false): array {
        $permissionFlags = array_fill_keys($notZeroLevel ? ['read', 'write'] : $permissionKeys, false);

        $enabledKeys = (\is_array($profile)) ? $profile : match ($profile) {
            'full'      => $permissionKeys,
            'operator'  => ['select', 'read', 'write', 'create', 'submit', 'print', 'import', 'export', 'share'],
            'approval'  => ['select', 'read', 'submit', 'cancel', 'amend', 'print'],
            'read_only' => ['select', 'read', 'print', 'export'],
            default     => [],
        };

        foreach ($enabledKeys as $key) {
            if (\array_key_exists($key, $permissionFlags)) {
                $permissionFlags[$key] = true;
            }
        }

        return $permissionFlags;
    }
}
