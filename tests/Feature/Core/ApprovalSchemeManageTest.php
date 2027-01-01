<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\ApprovalScheme;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T-APPR-2: skema persetujuan bisa diubah, dinonaktifkan (bila ada penggantinya), dan dihapus. */
class ApprovalSchemeManageTest extends TestCase {
    use RefreshDatabase;

    public function test_scheme_can_be_edited_deactivated_and_deleted(): void {
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $this->actingAs(User::factory()->create());
        $this->withSession(['permissions' => [ApprovalScheme::class => [0 => [[
            'model'       => ApprovalScheme::class, 'level' => 0, 'only_creator' => false,
            'permissions' => ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true],
        ]]]]]);
        $role       = Role::create(['name' => 'Approver', 'description' => '']);
        $permission = Permission::create(['name' => 'Sales Order', 'module' => 'Sales', 'model' => 'App\\Models\\Sales\\SalesOrder', 'is_submitable' => true, 'permissions' => ['select']]);
        $step       = ['approver_type' => 'role', 'approver' => ['id' => $role->id], 'is_advanced' => false];
        $payload    = fn (string $name, array $extra = []): array => [
            'name'      => $name, 'permission' => ['id' => $permission->id, 'model' => $permission->model, 'name' => $permission->name],
            'is_active' => true, 'steps' => [$step], ...$extra,
        ];

        // Baris tingkat tanpa penyetuju atau dengan penyetuju yang tidak ada ditolak, bukan 500.
        $this->post(route('approvalSchemes.store'), $payload('Kosong', ['steps' => [['approver_type' => 'user']]]))->assertSessionHasErrors('steps.0.approver.id');
        $this->post(route('approvalSchemes.store'), $payload('Hantu', ['steps' => [[...$step, 'approver' => ['id' => 'tidak-ada']]]]))->assertSessionHasErrors('steps.0.approver.id');

        // Model dan nama dari klien diabaikan: diambil dari baris izin.
        $forged    = ['permission' => ['id' => $permission->id, 'model' => 'App\\Models\\User\\User']];
        $fromRow   = fn (ApprovalScheme $scheme): array => [$scheme->model, $scheme->name_model];
        $fromTable = [$permission->model, $permission->name];

        $this->post(route('approvalSchemes.store'), $payload('Satu', $forged))->assertSessionHasNoErrors();
        $first = ApprovalScheme::sole();
        $this->assertSame($fromTable, $fromRow($first));
        $this->put(route('approvalSchemes.update', $first), [...$payload('Satu', $forged), 'id' => $first->id])->assertSessionHasNoErrors();
        $this->assertSame($fromTable, $fromRow($first->fresh()));

        // Ubah nama dan tambah langkah tanpa `id`.
        $existing = ['id' => $first->steps()->sole()->id, ...$step];
        $this->put(route('approvalSchemes.update', $first), [...$payload('Satu Baru'), 'id' => $first->id, 'steps' => [$existing, $step]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Satu Baru', $first->fresh()->name);
        $this->assertSame(2, $first->steps()->count());

        // Menonaktifkan tersimpan, juga untuk satu-satunya skema.
        $this->put(route('approvalSchemes.update', $first), [...$payload('Satu Baru', ['is_active' => false]), 'id' => $first->id])->assertRedirect();
        $this->assertFalse($first->fresh()->is_active);

        $this->post(route('approvalSchemes.store'), $payload('Dua'))->assertSessionHasNoErrors();
        $second = ApprovalScheme::where('name', 'Dua')->sole();
        $this->put(route('approvalSchemes.update', $second), [...$payload('Dua', ['is_active' => false]), 'id' => $second->id])->assertRedirect();
        $this->assertFalse($second->fresh()->is_active);

        $this->delete(route('approvalSchemes.destroy', $second))->assertRedirect();
        $this->assertSoftDeleted($second);
    }
}
