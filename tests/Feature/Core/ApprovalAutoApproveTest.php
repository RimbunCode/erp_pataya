<?php

namespace Tests\Feature\Core;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\ApprovalDecided;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Core\ApprovalInstanceController;
use App\Http\Controllers\Core\ApprovalSchemeController;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Requests\Core\ApprovalDecisionRequest;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\ApprovalScheme;
use App\Models\Model as AppModel;
use App\Models\User\Role;
use App\Models\User\User;
use App\Traits\HasDefaultDelete;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// Service stub — sets doc status to 'approved' on onApproved
class ApprovalTestDocumentService implements SubmitableService {
    use HasDefaultDelete;

    public function create(array $data): AppModel {
        return new ApprovalTestDocument($data);
    }

    public function update(AppModel $model, array $data): AppModel {
        return $model;
    }

    public function submit(AppModel $model): mixed {
        return null;
    }

    public function cancel(AppModel $model): mixed {
        return null;
    }

    public function amend(AppModel $model): mixed {
        return null;
    }

    public function onApproved(AppModel $model): mixed {
        $model->update(['status' => 'approved']);

        return back();
    }

    public static bool $failOnRejected = false;

    public function onRejected(AppModel $model): mixed {
        if (self::$failOnRejected) {
            throw ValidationException::withMessages(['status' => 'onRejected gagal']);
        }

        return back();
    }
}

// Dokumen stub — punya id, created_by_id, status, dan $service
class ApprovalTestDocument extends AppModel {
    use HasUlids;

    protected $table              = 'approval_test_documents';
    protected $guarded            = ['id'];
    public $timestamps            = false;
    public static string $service = ApprovalTestDocumentService::class;

    public function getRouteKeyName(): string {
        return 'id';
    }
}

// Controller stub — sengaja TIDAK override enforcePermission()/ignorePermission,
// supaya reproduce persis kondisi controller dokumen asli (SalesOrderController, dkk).
class ApprovalTestDocumentController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, ApprovalTestDocument::class);
    }
}

class ApprovalAutoApproveTest extends TestCase {
    use RefreshDatabase;

    private string $permissionId;

    protected function setUp(): void {
        parent::setUp();

        // Kolom is_example & have_transactions ditambah via initPermissions() di prod (bukan migration).
        // Tambahkan manual agar global scope HasExampleData tidak error di SQLite.
        $tablesNeedingIsExample = [
            'approval_schemes', 'approval_scheme_steps', 'roles', 'users',
            'approval_instances', 'approval_instance_steps',
        ];
        foreach ($tablesNeedingIsExample as $tbl) {
            if (Schema::hasTable($tbl) && ! Schema::hasColumn($tbl, 'is_example')) {
                Schema::table($tbl, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // Buat tabel dokumen stub jika belum ada
        if (! Schema::hasTable('approval_test_documents')) {
            Schema::create('approval_test_documents', function ($t) {
                $t->ulid('id')->primary();
                $t->ulid('created_by_id')->nullable();
                $t->string('status')->default('need_approval');
            });
        }

        // Insert permission dummy
        $this->permissionId = (string) str()->ulid();
        DB::table('permissions')->insert([
            'id'                 => $this->permissionId,
            'module'             => 'test',
            'name'               => 'ApprovalTestDocument',
            'model'              => ApprovalTestDocument::class,
            'route'              => 'test',
            'permissions'        => '[]',
            'is_submitable'      => 1,
            'allow_only_creator' => 0,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    private function makeUser(?string $name = null): User {
        $id = (string) str()->ulid();
        DB::table('users')->insert([
            'id'         => $id,
            'name'       => $name ?? 'User ' . $id,
            'email'      => $id . '@test.com',
            'password'   => null,
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::find($id);
    }

    private function makeRole(string $name = 'TestRole'): Role {
        $id = (string) str()->ulid();
        DB::table('roles')->insert([
            'id'          => $id,
            'name'        => $name,
            'description' => '',
            'is_disabled' => 0,
            'is_example'  => 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        return Role::find($id);
    }

    private function assignRole(User $user, Role $role): void {
        DB::table('user_role')->insertOrIgnore([
            'user_id'    => $user->id,
            'role_id'    => $role->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeScheme(string $name, array $steps): string {
        $schemeId = (string) str()->ulid();
        DB::table('approval_schemes')->insert([
            'id'            => $schemeId,
            'name'          => $name,
            'permission_id' => $this->permissionId,
            'name_model'    => 'ApprovalTestDocument',
            'model'         => ApprovalTestDocument::class,
            'is_active'     => 1,
            'is_example'    => 0,
            'trigger_on'    => 'submit',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        foreach ($steps as $index => $step) {
            $stepId = (string) str()->ulid();
            DB::table('approval_scheme_steps')->insert([
                'id'                 => $stepId,
                'sequence'           => $index,
                'approval_scheme_id' => $schemeId,
                'approver_type'      => $step['approver_type'],
                'approverable_type'  => $step['approverable_type'],
                'approverable_id'    => $step['approverable_id'],
                'is_advanced'        => $step['is_advanced'] ?? false,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            if (! empty($step['approvers'])) {
                foreach ($step['approvers'] as $childApprover) {
                    DB::table('approval_scheme_step_approvers')->insert([
                        'id'                      => (string) str()->ulid(),
                        'approval_scheme_step_id' => $stepId,
                        'approver_type'           => $childApprover['approver_type'],
                        'approverable_type'       => $childApprover['approverable_type'],
                        'approverable_id'         => $childApprover['approverable_id'],
                        'created_at'              => now(),
                        'updated_at'              => now(),
                    ]);
                }
            }
        }

        return $schemeId;
    }

    private function makeDocument(User $creator): ApprovalTestDocument {
        $id = (string) str()->ulid();
        DB::table('approval_test_documents')->insert([
            'id'            => $id,
            'created_by_id' => $creator->id,
        ]);

        return ApprovalTestDocument::find($id);
    }

    /**
     * Pemohon persetujuan otomatis = yang mengajukan, bukan pembuat draft.
     */
    public function test_auto_approve_follows_the_submitter_not_the_creator(): void {
        $role     = $this->makeRole('SubmitterRole');
        $approver = $this->makeUser('SubmitterApprover');
        $staff    = $this->makeUser('SubmitterStaff');
        $this->assignRole($approver, $role);
        $this->makeScheme('scheme-submitter', [
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $role->id],
        ]);

        $this->actingAs($staff);
        $draftOfApprover = $this->makeDocument($approver);
        $this->assertFalse(ApprovalInstance::wouldAutoApproveOnSubmit($draftOfApprover));
        $this->assertSame(FormStatus::PENDING, ApprovalInstance::makeInstance($draftOfApprover)->fresh()->status);

        $this->actingAs($approver);
        $draftOfStaff = $this->makeDocument($staff);
        $this->assertTrue(ApprovalInstance::wouldAutoApproveOnSubmit($draftOfStaff));
        $instance = ApprovalInstance::makeInstance($draftOfStaff);
        $this->assertSame(FormStatus::APPROVED, $instance->fresh()->status);
        $this->assertSame($approver->id, ApprovalInstanceStep::where('approval_instance_id', $instance->id)->sole()->acted_by_id);
    }

    public function test_no_auto_approve_without_a_logged_in_user(): void {
        $role     = $this->makeRole('GuestRole');
        $approver = $this->makeUser('GuestApprover');
        $this->assignRole($approver, $role);
        $this->makeScheme('scheme-guest', [
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $role->id],
        ]);

        $doc = $this->makeDocument($approver);

        $this->assertFalse(ApprovalInstance::wouldAutoApproveOnSubmit($doc));
        $this->assertSame(FormStatus::PENDING, ApprovalInstance::makeInstance($doc)->fresh()->status);
    }

    /**
     * Contoh 1 dari spec:
     * Step 0 = Role A (requester punya role A)
     * Step 1 = Role B
     * → step 0 auto-APPROVED, step 1 PENDING, instance PENDING
     */
    public function test_auto_approve_example_1_partial(): void {
        $roleA     = $this->makeRole('RoleA');
        $roleB     = $this->makeRole('RoleB');
        $requester = $this->makeUser('Requester');
        $this->assignRole($requester, $roleA);

        $this->makeScheme('scheme-ex1', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
            ],
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleB->id,
            ],
        ]);

        $doc = $this->makeDocument($requester);
        $this->actingAs($requester);
        $instance = ApprovalInstance::makeInstance($doc);

        $this->assertNotNull($instance);
        $this->assertEquals(FormStatus::PENDING->value, $instance->fresh()->status->value);

        $steps = ApprovalInstanceStep::where('approval_instance_id', $instance->id)
            ->orderBy('sequence')
            ->get();

        $this->assertEquals(FormStatus::APPROVED->value, $steps[0]->status->value);
        $this->assertEquals($requester->id, $steps[0]->acted_by_id);
        $this->assertEquals(FormStatus::PENDING->value, $steps[1]->status->value);
    }

    /**
     * Contoh 2 dari spec:
     * Step 0 = Role A
     * Step 1 = Role A (requester punya role A → last match = step 1)
     * → step 0 SKIPPED, step 1 APPROVED, instance APPROVED, onApproved fired
     */
    public function test_auto_approve_example_2_full(): void {
        $roleA     = $this->makeRole('RoleA2');
        $requester = $this->makeUser('Requester2');
        $this->assignRole($requester, $roleA);

        $this->makeScheme('scheme-ex2', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
            ],
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
            ],
        ]);

        $doc = $this->makeDocument($requester);
        $this->actingAs($requester);
        $instance = ApprovalInstance::makeInstance($doc);

        $this->assertNotNull($instance);
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);

        $steps = ApprovalInstanceStep::where('approval_instance_id', $instance->id)
            ->orderBy('sequence')
            ->get();

        $this->assertEquals(FormStatus::SKIPPED->value, $steps[0]->status->value);
        $this->assertEquals(FormStatus::APPROVED->value, $steps[1]->status->value);
        $this->assertEquals($requester->id, $steps[1]->acted_by_id);

        // current_sequence ikut maju sampai satu langkah setelah step terakhir, sama dengan
        // approval final normal (sebelumnya tertinggal di 0 dan menunjuk step yang di-skip).
        $this->assertSame(2, (int) $instance->fresh()->current_sequence);
    }

    /**
     * Multi-approver (is_advanced): step 0 punya 2 approver (roleA, roleB).
     * Requester punya roleA → step auto-APPROVED, approver roleA = APPROVED, roleB = SKIPPED.
     */
    public function test_auto_approve_advanced_step_with_matching_child_approver(): void {
        $roleA     = $this->makeRole('RoleA3');
        $roleB     = $this->makeRole('RoleB3');
        $requester = $this->makeUser('Requester3');
        $this->assignRole($requester, $roleA);

        $this->makeScheme('scheme-adv', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
                'is_advanced'       => true,
                'approvers'         => [
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleA->id,
                    ],
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleB->id,
                    ],
                ],
            ],
        ]);

        $doc = $this->makeDocument($requester);
        $this->actingAs($requester);
        $instance = ApprovalInstance::makeInstance($doc);

        $this->assertNotNull($instance);
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);

        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();
        $this->assertEquals(FormStatus::APPROVED->value, $step->status->value);

        $childApprovers = $step->approvers()->orderBy('created_at')->get();
        $this->assertEquals(FormStatus::APPROVED->value, $childApprovers[0]->status->value);
        $this->assertEquals($requester->id, $childApprovers[0]->acted_by_id);
        $this->assertEquals(FormStatus::SKIPPED->value, $childApprovers[1]->status->value);
    }

    /**
     * Backward-compat: single-approver biasa, requester BUKAN approver → tidak ada auto-approve.
     */
    public function test_single_approver_no_match_stays_pending(): void {
        $roleA     = $this->makeRole('RoleA4');
        $roleB     = $this->makeRole('RoleB4');
        $requester = $this->makeUser('Requester4');
        $this->assignRole($requester, $roleA);

        $this->makeScheme('scheme-noauto', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleB->id,
            ],
        ]);

        $doc      = $this->makeDocument($requester);
        $instance = ApprovalInstance::makeInstance($doc);

        $this->assertNotNull($instance);
        $this->assertEquals(FormStatus::PENDING->value, $instance->fresh()->status->value);

        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();
        $this->assertEquals(FormStatus::PENDING->value, $step->status->value);
        $this->assertNull($step->acted_by_id);
    }

    /**
     * Race approve: approver A approve dulu → step APPROVED, approver B child SKIPPED, instance APPROVED.
     */
    public function test_race_approve_first_approver_wins(): void {
        $roleA     = $this->makeRole('RaceRoleA');
        $roleB     = $this->makeRole('RaceRoleB');
        $approverA = $this->makeUser('ApproverA');
        $approverB = $this->makeUser('ApproverB');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverB, $roleB);

        $creator = $this->makeUser('CreatorRace');

        $this->makeScheme('scheme-race-approve', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
                'is_advanced'       => true,
                'approvers'         => [
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleA->id,
                    ],
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleB->id,
                    ],
                ],
            ],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc);
        $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();

        // approverA approve via HTTP
        $this->actingAs($approverA)
            ->withoutMiddleware([
                AppMiddleware::class,
                EnsureUserIsOnboarded::class,
                LanguageMiddleware::class,
            ])
            ->postJson(route('approvalInstances.decision', $step->id), [
                'decision' => 'approve',
            ]);

        $step->refresh();
        $this->assertEquals(FormStatus::APPROVED->value, $step->status->value);
        $this->assertEquals($approverA->id, $step->acted_by_id);

        $childApprovers = $step->approvers()->orderBy('created_at')->get();
        $approvedChild  = $childApprovers->firstWhere('approverable_id', $roleA->id);
        $skippedChild   = $childApprovers->firstWhere('approverable_id', $roleB->id);

        $this->assertEquals(FormStatus::APPROVED->value, $approvedChild->status->value);
        $this->assertEquals($approverA->id, $approvedChild->acted_by_id);
        $this->assertEquals(FormStatus::SKIPPED->value, $skippedChild->status->value);

        // instance APPROVED (single step)
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);
    }

    /**
     * Race reject: approver A reject → step REJECTED, approver B child SKIPPED, instance REJECTED.
     */
    public function test_race_reject_first_approver_rejects(): void {
        $roleA     = $this->makeRole('RejectRoleA');
        $roleB     = $this->makeRole('RejectRoleB');
        $approverA = $this->makeUser('RejectApproverA');
        $approverB = $this->makeUser('RejectApproverB');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverB, $roleB);

        $creator = $this->makeUser('CreatorReject');

        $this->makeScheme('scheme-race-reject', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
                'is_advanced'       => true,
                'approvers'         => [
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleA->id,
                    ],
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleB->id,
                    ],
                ],
            ],
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleB->id,
            ],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc);
        $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)
            ->where('sequence', 0)
            ->first();

        // approverA reject via HTTP (bypass onboarding/app/language middleware)
        $this->actingAs($approverA)
            ->withoutMiddleware([
                AppMiddleware::class,
                EnsureUserIsOnboarded::class,
                LanguageMiddleware::class,
            ])
            ->postJson(route('approvalInstances.decision', $step->id), [
                'decision' => 'reject',
                'notes'    => 'Alasan uji',
            ]);

        $step->refresh();
        $this->assertEquals(FormStatus::REJECTED->value, $step->status->value);
        $this->assertEquals($approverA->id, $step->acted_by_id);

        $childApprovers = $step->approvers()->orderBy('created_at')->get();
        $rejectedChild  = $childApprovers->firstWhere('approverable_id', $roleA->id);
        $skippedChild   = $childApprovers->firstWhere('approverable_id', $roleB->id);

        $this->assertEquals(FormStatus::REJECTED->value, $rejectedChild->status->value);
        $this->assertEquals(FormStatus::SKIPPED->value, $skippedChild->status->value);

        // instance REJECTED
        $this->assertEquals(FormStatus::REJECTED->value, $instance->fresh()->status->value);
    }

    /**
     * Q-P2-43: onRejected() berjalan di transaksi yang sama dengan keputusan reject. Bila melempar, step, child
     * approver, step berikutnya (tidak jadi SKIPPED), dan instance kembali seperti semula; ApprovalDecided tidak dikirim.
     */
    public function test_reject_rolls_back_the_decision_when_on_rejected_fails(): void {
        $roleA     = $this->makeRole('RbRoleA');
        $roleB     = $this->makeRole('RbRoleB');
        $approverA = $this->makeUser('RbApproverA');
        $this->assignRole($approverA, $roleA);
        $creator = $this->makeUser('RbCreator');

        $this->makeScheme('scheme-reject-rollback', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
                'is_advanced'       => true,
                'approvers'         => [
                    ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $roleA->id],
                    ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $roleB->id],
                ],
            ],
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $roleB->id],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc);
        $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->where('sequence', 0)->first();
        $sequence = $instance->fresh()->current_sequence;

        Event::fake([ApprovalDecided::class]);
        ApprovalTestDocumentService::$failOnRejected = true;
        $level                                       = DB::transactionLevel();

        try {
            $this->actingAs($approverA)
                ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
                ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'reject', 'notes' => 'Alasan uji'])
                ->assertStatus(422);
        } finally {
            ApprovalTestDocumentService::$failOnRejected = false;
        }

        Event::assertNotDispatched(ApprovalDecided::class);
        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
        $this->assertSame(FormStatus::PENDING->value, $step->fresh()->status->value);
        $this->assertNull($step->fresh()->acted_by_id);
        $this->assertTrue($step->approvers()->get()->every(fn ($child) => $child->status->value === FormStatus::PENDING->value));
        $this->assertSame(FormStatus::WAITING->value, ApprovalInstanceStep::where('approval_instance_id', $instance->id)->where('sequence', 1)->first()->status->value);
        $this->assertSame(FormStatus::PENDING->value, $instance->fresh()->status->value);
        $this->assertSame($sequence, $instance->fresh()->current_sequence);
        $this->assertSame('need_approval', $doc->fresh()->status);

        // Setelah kendala hilang, reject ulang berhasil.
        $this->actingAs($approverA)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'reject', 'notes' => 'Alasan uji']);

        $this->assertSame(FormStatus::REJECTED->value, $step->fresh()->status->value);
        $this->assertSame(FormStatus::REJECTED->value, $instance->fresh()->status->value);
        Event::assertDispatched(ApprovalDecided::class, 1);
    }

    /**
     * Regression: scheme dengan 3 step berurutan. Approve step demi step via HTTP
     * tidak boleh throw UnhandledMatchError (match FormStatus::WAITING tidak ter-handle),
     * dan instance harus berstatus APPROVED setelah step terakhir di-approve.
     */
    public function test_sequential_three_step_scheme_reaches_approved_without_error(): void {
        $roleA = $this->makeRole('SeqRoleA');
        $roleB = $this->makeRole('SeqRoleB');
        $roleC = $this->makeRole('SeqRoleC');

        $approverA = $this->makeUser('SeqApproverA');
        $approverB = $this->makeUser('SeqApproverB');
        $approverC = $this->makeUser('SeqApproverC');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverB, $roleB);
        $this->assignRole($approverC, $roleC);

        $creator = $this->makeUser('SeqCreator');

        $this->makeScheme('scheme-seq-3step', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
            ],
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleB->id,
            ],
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleC->id,
            ],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc);

        $this->assertEquals(FormStatus::PENDING->value, $instance->fresh()->status->value);

        $steps = ApprovalInstanceStep::where('approval_instance_id', $instance->id)
            ->orderBy('sequence')
            ->get();

        $middleware = [AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class];

        // Approve step 0 → step 1 harus WAITING->PENDING, step 2 tetap WAITING (bug lama: throw di sini).
        $response = $this->actingAs($approverA)
            ->withoutMiddleware($middleware)
            ->postJson(route('approvalInstances.decision', $steps[0]->id), ['decision' => 'approve']);
        $this->assertNotEquals(500, $response->getStatusCode(), (string) $response->getContent());

        $this->assertEquals(FormStatus::APPROVED->value, $steps[0]->fresh()->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $steps[1]->fresh()->status->value);
        $this->assertEquals(FormStatus::WAITING->value, $steps[2]->fresh()->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $instance->fresh()->status->value);

        // Approve step 1 → step 2 harus WAITING->PENDING.
        $response = $this->actingAs($approverB)
            ->withoutMiddleware($middleware)
            ->postJson(route('approvalInstances.decision', $steps[1]->id), ['decision' => 'approve']);
        $this->assertNotEquals(500, $response->getStatusCode(), (string) $response->getContent());

        $this->assertEquals(FormStatus::APPROVED->value, $steps[1]->fresh()->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $steps[2]->fresh()->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $instance->fresh()->status->value);

        // Approve step 2 (terakhir) → instance harus APPROVED sebelum onApproved() dipanggil.
        // options.controller sengaja kosong di test stub ini (tidak ada controller dokumen nyata untuk
        // di-panggil), jadi callWithRouteModels() boleh gagal di sini — yang penting instance/steps
        // sudah ter-commit APPROVED sebelum baris itu dieksekusi (lihat approve(): save()+commit()
        // terjadi SEBELUM callWithRouteModels() dipanggil).
        $this->actingAs($approverC)
            ->withoutMiddleware($middleware)
            ->postJson(route('approvalInstances.decision', $steps[2]->id), ['decision' => 'approve']);

        $this->assertEquals(FormStatus::APPROVED->value, $steps[2]->fresh()->status->value);
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);
        // Acuan konsistensi untuk auto-approve penuh: berakhir satu langkah setelah step terakhir.
        $this->assertSame(3, (int) $instance->fresh()->current_sequence);
    }

    /**
     * Hanya kandidat approver dari step yang masih PENDING yang boleh memutuskan.
     */
    public function test_decision_is_rejected_for_non_candidate_and_non_pending_step(): void {
        $roleA     = $this->makeRole('GuardRoleA');
        $roleB     = $this->makeRole('GuardRoleB');
        $approverA = $this->makeUser('GuardApproverA');
        $approverB = $this->makeUser('GuardApproverB');
        $outsider  = $this->makeUser('GuardOutsider');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverB, $roleB);

        $this->makeScheme('scheme-guard', [
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $roleA->id],
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $roleB->id],
        ]);

        $instance = ApprovalInstance::makeInstance($this->makeDocument($this->makeUser('GuardCreator')));
        $steps    = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->orderBy('sequence')->get();
        $decide   = fn (User $u, ApprovalInstanceStep $s, string $d = 'approve') => $this->actingAs($u)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $s->id), ['decision' => $d, 'notes' => 'Alasan uji'])
            ->getStatusCode();

        $this->assertSame(403, $decide($outsider, $steps[0]), 'bukan kandidat');
        // Kandidat yang belum gilirannya tidak mendapat 403, hanya redirect + alert, status tak berubah.
        $this->assertSame(302, $decide($approverB, $steps[1]), 'step masih waiting');
        $this->assertEquals(FormStatus::PENDING->value, $steps[0]->fresh()->status->value);
        $this->assertEquals(FormStatus::WAITING->value, $steps[1]->fresh()->status->value);

        $this->assertNotSame(403, $decide($approverA, $steps[0]));
        $this->assertSame(302, $decide($approverA, $steps[0]), 'klik ulang: step sudah approved');
        $this->assertSame(__('core/form.approvalDecision.unavailable'), session('alert.message'));
        $this->assertSame(302, $decide($approverA, $steps[0], 'reject'), 'klik ulang: step sudah approved');
        $this->assertEquals(FormStatus::APPROVED->value, $steps[0]->fresh()->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $steps[1]->fresh()->status->value);
    }

    /**
     * Regresi: step SKIPPED (auto-approve partial) pernah membuat instance macet PENDING
     * setelah approver terakhir approve.
     */
    public function test_partial_auto_approve_reaches_approved_after_last_approver(): void {
        $roleA     = $this->makeRole('PartialRoleA');
        $roleB     = $this->makeRole('PartialRoleB');
        $roleC     = $this->makeRole('PartialRoleC');
        $requester = $this->makeUser('PartialRequester');
        $approverC = $this->makeUser('PartialApproverC');
        $this->assignRole($requester, $roleB);
        $this->assignRole($approverC, $roleC);

        $this->makeScheme('scheme-partial', array_map(
            fn (Role $r) => ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $r->id],
            [$roleA, $roleB, $roleC],
        ));

        $this->actingAs($requester);
        $instance = ApprovalInstance::makeInstance($this->makeDocument($requester));
        $steps    = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->orderBy('sequence')->get();
        $this->assertEquals(FormStatus::SKIPPED->value, $steps[0]->status->value);
        $this->assertEquals(FormStatus::PENDING->value, $steps[2]->status->value);

        $this->actingAs($approverC)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $steps[2]->id), ['decision' => 'approve']);

        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);
    }

    /**
     * Regresi: hook saved() memakai trigger_on yang masih null pada create, sehingga scheme
     * lama tidak dinonaktifkan dan dua scheme aktif bisa hidup bersamaan.
     */
    public function test_creating_active_scheme_deactivates_previous_one_for_same_permission(): void {
        $make = fn (string $name) => ApprovalScheme::create([
            'name'          => $name,
            'permission_id' => $this->permissionId,
            'name_model'    => 'ApprovalTestDocument',
            'model'         => ApprovalTestDocument::class,
            'is_active'     => true,
        ]);

        $first  = $make('exclusive-1');
        $second = $make('exclusive-2');

        $this->assertFalse($first->fresh()->is_active);
        $this->assertTrue($second->fresh()->is_active);
    }

    /**
     * Regresi: step advanced yang diubah balik jadi single meninggalkan baris approver anak yatim.
     */
    public function test_switching_step_from_advanced_to_single_removes_child_approvers(): void {
        $user = $this->makeUser('SchemeChildUser');
        $role = $this->makeRole('SchemeChildRole');

        $schemeId = $this->makeScheme('scheme-switch', [[
            'approver_type'     => 'user',
            'approverable_type' => User::class,
            'approverable_id'   => $user->id,
            'is_advanced'       => true,
            'approvers'         => [
                ['approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $user->id],
                ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $role->id],
            ],
        ]]);
        $scheme = ApprovalScheme::find($schemeId);
        $step   = $scheme->steps()->first();
        $this->assertSame(2, $step->approvers()->count());

        $controller = (new \ReflectionClass(ApprovalSchemeController::class))->newInstanceWithoutConstructor();
        $sync       = new \ReflectionMethod($controller, 'syncStepApprovers');
        $sync->invoke($controller, $scheme, [['id' => $step->id, 'is_advanced' => false, 'approver_type' => 'role']]);

        $this->assertSame(0, $step->approvers()->count());
    }

    /**
     * Regresi: Service onApproved()/onRejected() mengembalikan model/null, dan keputusan final
     * pernah dijawab JSON/kosong sehingga klien Inertia menampilkan modal error walau
     * keputusan tersimpan. Hasil non-response harus menjadi redirect.
     */
    public function test_final_decision_returns_redirect_when_service_returns_model(): void {
        $this->app->bind(ApprovalTestDocumentService::class, fn () => new class extends ApprovalTestDocumentService
        {
            public function onApproved(AppModel $model): mixed {
                return $model;
            }

            public function onRejected(AppModel $model): mixed {
                return null;
            }
        });

        $role = $this->makeRole('RedirectRole');
        $user = $this->makeUser('RedirectApprover');
        $this->assignRole($user, $role);
        $this->makeScheme('scheme-redirect', [
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $role->id],
        ]);

        foreach (['approve', 'reject'] as $decision) {
            // Bukan diajukan approver (login sisa keputusan sebelumnya), supaya tidak disetujui otomatis.
            Auth::forgetUser();
            $instance = ApprovalInstance::makeInstance($this->makeDocument($this->makeUser("RedirectCreator-$decision")));
            $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();

            $this->actingAs($user)
                ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
                ->postJson(route('approvalInstances.decision', $step->id), ['decision' => $decision, 'notes' => 'Alasan uji'])
                ->assertRedirect();
        }
    }

    /**
     * Panggil ApprovalInstanceController::decision() langsung dengan model step yang SENGAJA
     * basi: status di memori masih pending padahal di DB sudah diputuskan request lain. Itu
     * keadaan request yang kalah balapan -- guard canBeDecidedBy() di awal decision() lolos,
     * jadi yang mencegah keputusan ganda hanyalah re-check pada baris yang terkunci.
     */
    private function decideWithStaleStep(User $user, ApprovalInstanceStep $staleStep, string $decision): mixed {
        $this->actingAs($user);

        $request = ApprovalDecisionRequest::createFrom(Request::create('/', 'POST', ['decision' => $decision, 'notes' => 'Alasan uji']));
        $request->setContainer($this->app)->setRedirector($this->app->make(Redirector::class));
        $request->setUserResolver(fn () => $user);
        $request->validateResolved();

        return (new ApprovalInstanceController($request))->decision($request, $staleStep);
    }

    public function test_concurrent_decision_on_same_step_is_applied_only_once(): void {
        Event::fake([ApprovalDecided::class]);
        $calls = (object) ['approved' => 0, 'rejected' => 0];
        $this->app->bind(ApprovalTestDocumentService::class, fn () => new class($calls) extends ApprovalTestDocumentService
        {
            public function __construct(private object $calls) {}

            public function onApproved(AppModel $model): mixed {
                $this->calls->approved++;

                return back();
            }

            public function onRejected(AppModel $model): mixed {
                $this->calls->rejected++;

                return back();
            }
        });

        $role  = $this->makeRole('RaceRole');
        $userA = $this->makeUser('RaceApproverA');
        $userB = $this->makeUser('RaceApproverB');
        $this->assignRole($userA, $role);
        $this->assignRole($userB, $role);
        $this->makeScheme('scheme-race', [
            ['approver_type' => 'role', 'approverable_type' => Role::class, 'approverable_id' => $role->id],
        ]);

        $instance  = ApprovalInstance::makeInstance($this->makeDocument($this->makeUser('RaceCreator')));
        $step      = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();
        $staleForB = ApprovalInstanceStep::find($step->id);
        $this->assertSame(FormStatus::PENDING->value, $staleForB->status->value);

        // A menang: approve final.
        $this->decideWithStaleStep($userA, ApprovalInstanceStep::find($step->id), 'approve');
        $this->assertSame(1, $calls->approved);

        // B (basi) menolak pada step yang sama: tidak boleh menimpa, tidak boleh menjalankan onRejected.
        $response = $this->decideWithStaleStep($userB, $staleForB, 'reject');

        $this->assertTrue($response->isRedirection());
        $this->assertSame(FormStatus::APPROVED->value, $step->fresh()->status->value);
        $this->assertSame($userA->id, $step->fresh()->acted_by_id);
        $this->assertSame(FormStatus::APPROVED->value, $instance->fresh()->status->value);
        $this->assertSame(0, $calls->rejected);
        $this->assertSame(1, $calls->approved);
        Event::assertDispatchedTimes(ApprovalDecided::class, 1);
    }

    public function test_concurrent_approve_on_advanced_step_does_not_overwrite_winner(): void {
        Event::fake([ApprovalDecided::class]);

        $userA = $this->makeUser('RaceAdvA');
        $userB = $this->makeUser('RaceAdvB');
        $child = fn (User $u) => ['approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $u->id];
        $this->makeScheme('scheme-race-adv', [
            [...$child($userA), 'is_advanced' => true, 'approvers' => [$child($userA), $child($userB)]],
            ['approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $userA->id],
        ]);

        $instance  = ApprovalInstance::makeInstance($this->makeDocument($this->makeUser('RaceAdvCreator')));
        $step      = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->where('sequence', 0)->first();
        $staleForB = ApprovalInstanceStep::find($step->id);

        $this->decideWithStaleStep($userA, ApprovalInstanceStep::find($step->id), 'approve');
        $this->decideWithStaleStep($userB, $staleForB, 'approve');

        $this->assertSame($userA->id, $step->fresh()->acted_by_id);
        // current_sequence maju tepat satu kali (bukan dua) dan hanya satu event keputusan.
        $this->assertSame(1, (int) $instance->fresh()->current_sequence);
        $this->assertSame(
            [FormStatus::APPROVED->value, FormStatus::SKIPPED->value],
            $step->approvers()->orderBy('created_at')->get()->map(fn ($a) => $a->status->value)->all(),
        );
        Event::assertDispatchedTimes(ApprovalDecided::class, 1);
    }

    public function test_decision_on_advanced_step_only_allows_pending_child_approver(): void {
        $userA    = $this->makeUser('GuardAdvA');
        $userB    = $this->makeUser('GuardAdvB');
        $outsider = $this->makeUser('GuardAdvOutsider');

        $child = fn (User $u) => ['approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $u->id];
        $this->makeScheme('scheme-guard-adv', [
            [...$child($userA), 'is_advanced' => true, 'approvers' => [$child($userA), $child($userB)]],
        ]);

        $instance = ApprovalInstance::makeInstance($this->makeDocument($this->makeUser('GuardAdvCreator')));
        $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();
        $decide   = fn (User $u) => $this->actingAs($u)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'approve'])
            ->getStatusCode();

        $this->assertSame(403, $decide($outsider));
        $this->assertNotSame(403, $decide($userA));
        $this->assertSame(302, $decide($userB), 'kalah race: step sudah approved');
    }

    /**
     * Regression: onApproved() controller dokumen (mis. SalesOrderController) tidak override
     * enforcePermission()/ignorePermission — callWithRouteModels() memanggilnya via app()->call(),
     * yang TIDAK lewat router, sehingga Route::getCurrentRoute()->getActionMethod() di
     * Controller::__construct() masih 'decision' (bukan 'onApproved') dan selalu abort(403)
     * sebelum onApproved() sempat menulis status dokumen.
     */
    public function test_on_approved_callback_updates_document_status_without_403(): void {
        $roleA     = $this->makeRole('CallbackRoleA');
        $approverA = $this->makeUser('CallbackApproverA');
        $this->assignRole($approverA, $roleA);

        $creator = $this->makeUser('CallbackCreator');

        $this->makeScheme('scheme-callback', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
            ],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalTestDocumentController::class,
            'parameters' => ['approvalTestDocument' => $doc->id],
        ]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();

        $this->assertEquals('need_approval', $doc->fresh()->status);

        $response = $this->actingAs($approverA)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'approve']);

        $this->assertNotEquals(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);
        $this->assertEquals('approved', $doc->fresh()->status);
    }

    /**
     * Payload: step advanced eager-load approvers.approver untuk tab Approvals.
     */
    public function test_instance_step_eager_loads_approvers_with_approver_relation(): void {
        $roleA   = $this->makeRole('PayloadRoleA');
        $roleB   = $this->makeRole('PayloadRoleB');
        $creator = $this->makeUser('PayloadCreator');

        $this->makeScheme('scheme-payload', [
            [
                'approver_type'     => 'role',
                'approverable_type' => Role::class,
                'approverable_id'   => $roleA->id,
                'is_advanced'       => true,
                'approvers'         => [
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleA->id,
                    ],
                    [
                        'approver_type'     => 'role',
                        'approverable_type' => Role::class,
                        'approverable_id'   => $roleB->id,
                    ],
                ],
            ],
        ]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc);

        $step = ApprovalInstanceStep::with('approvers.approver')
            ->where('approval_instance_id', $instance->id)
            ->first();

        $this->assertTrue($step->is_advanced);
        $this->assertCount(2, $step->approvers);

        foreach ($step->approvers as $childApprover) {
            $this->assertNotNull($childApprover->approver, 'Relasi approver harus ter-load');
        }
    }
}
