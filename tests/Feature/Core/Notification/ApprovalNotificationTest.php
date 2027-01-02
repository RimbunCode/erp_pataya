<?php

namespace Tests\Feature\Core\Notification;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\ApprovalDecided;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Jobs\Core\AttachGeneratedPdfJob;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Model as AppModel;
use App\Models\User\Role;
use App\Models\User\User;
use App\Notifications\ApprovalCanceledNotification;
use App\Notifications\ApprovalDecidedNotification;
use App\Notifications\ApprovalPendingNotification;
use App\Services\Core\Approval\ApprovalService;
use App\Traits\Submitable;
use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApprovalNotificationTestDocument extends AppModel {
    use HasUlids, Submitable;

    protected $table   = 'approval_notification_test_documents';
    protected $guarded = ['id'];

    public function getRouteKeyName(): string {
        return 'id';
    }
}

class ApprovalNotificationTestDocumentController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, ApprovalNotificationTestDocument::class);
    }

    public function onApproved(mixed $id) {
        return back();
    }

    public function onRejected(mixed $id) {
        return back();
    }
}

class ApprovalNotificationTest extends TestCase {
    use RefreshDatabase;

    private string $permissionId;

    protected function setUp(): void {
        parent::setUp();

        foreach (['approval_schemes', 'approval_scheme_steps', 'roles', 'users', 'approval_instances', 'approval_instance_steps', 'general_ledgers', 'stock_ledger_entries', 'branches'] as $tbl) {
            if (Schema::hasTable($tbl) && ! Schema::hasColumn($tbl, 'is_example')) {
                Schema::table($tbl, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        if (! Schema::hasTable('approval_notification_test_documents')) {
            Schema::create('approval_notification_test_documents', function ($t) {
                $t->ulid('id')->primary();
                $t->ulid('created_by_id')->nullable();
                $t->string('code')->nullable();
                $t->string('status')->default('draft');
                $t->boolean('is_example')->default(false);
                $t->timestamp('submitted_at')->nullable();
                $t->timestamp('canceled_at')->nullable();
                $t->char('amended_from_id', 26)->nullable();
                $t->integer('revision_number')->default(0);
                $t->timestamps();
                $t->softDeletes();
            });
        }

        $this->permissionId = (string) Str::ulid();
        DB::table('permissions')->insert([
            'id'                 => $this->permissionId,
            'module'             => 'test',
            'name'               => 'ApprovalNotificationTestDocument',
            'model'              => ApprovalNotificationTestDocument::class,
            'route'              => 'test',
            'permissions'        => '[]',
            'is_submitable'      => 1,
            'allow_only_creator' => 0,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    private function makeUser(string $name): User {
        $id = (string) Str::ulid();
        DB::table('users')->insert([
            'id'         => $id,
            'name'       => $name,
            'email'      => $id . '@test.com',
            'password'   => null,
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::find($id);
    }

    private function makeRole(string $name): Role {
        $id = (string) Str::ulid();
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
        $schemeId = (string) Str::ulid();
        DB::table('approval_schemes')->insert([
            'id'            => $schemeId,
            'name'          => $name,
            'permission_id' => $this->permissionId,
            'name_model'    => 'ApprovalNotificationTestDocument',
            'model'         => ApprovalNotificationTestDocument::class,
            'is_active'     => 1,
            'is_example'    => 0,
            'trigger_on'    => 'submit',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        foreach ($steps as $sequence => $role) {
            DB::table('approval_scheme_steps')->insert([
                'id'                 => (string) Str::ulid(),
                'sequence'           => $sequence,
                'approval_scheme_id' => $schemeId,
                'approver_type'      => 'role',
                'approverable_type'  => Role::class,
                'approverable_id'    => $role->id,
                'is_advanced'        => false,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        }

        return $schemeId;
    }

    private function makeDocument(User $creator): ApprovalNotificationTestDocument {
        return ApprovalNotificationTestDocument::create([
            'id'            => (string) Str::ulid(),
            'created_by_id' => $creator->id,
            'code'          => 'DOC-' . Str::random(6),
            'status'        => FormStatus::NEED_APPROVAL,
        ]);
    }

    private function decideViaHttp(User $approver, ApprovalInstanceStep $step, string $decision) {
        return $this->actingAs($approver)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => $decision, 'notes' => 'Alasan uji']);
    }

    /** Persetujuan otomatis saat pengajuan (print-pdf-server-render-autoattach 1.7). */
    private function submitThroughApproval(ApprovalNotificationTestDocument $doc, int $approvedCalls, ?Closure $beforeCommit = null): void {
        $this->mock(SubmitableService::class)->shouldReceive('onApproved')->times($approvedCalls);
        DB::transaction(function () use ($doc, $beforeCommit): void {
            app(ApprovalService::class)->check($doc, SubmitableService::class);
            $beforeCommit && $beforeCommit();
        });
    }

    public function test_full_auto_approval_attaches_one_pdf_without_decision_mail(): void {
        Notification::fake();
        Bus::fake([AttachGeneratedPdfJob::class]);
        $role    = $this->makeRole('AutoFullRole');
        $creator = $this->makeUser('AutoFullCreator');
        $this->assignRole($creator, $role);
        $this->makeScheme('scheme-auto-full', [$role]);
        $doc = $this->makeDocument($creator);

        // Belum ada job selagi transaksi pengajuan terbuka.
        $this->actingAs($creator);
        $this->submitThroughApproval($doc, 1, fn () => Bus::assertNotDispatched(AttachGeneratedPdfJob::class));
        Bus::assertDispatchedTimes(AttachGeneratedPdfJob::class, 1);
        Notification::assertNotSentTo($creator, ApprovalDecidedNotification::class);

        // Pengajuan ulang atas instance yang sama tidak melampirkan lagi.
        app()->forgetInstance(SubmitableService::class);
        $this->submitThroughApproval($doc, 1);
        Bus::assertDispatchedTimes(AttachGeneratedPdfJob::class, 1);
    }

    /** Diajukan penyetuju yang bukan pembuatnya: pembuat diberi tahu (keputusan pemilik produk 2 Januari 2027). */
    public function test_auto_approval_by_another_submitter_notifies_the_creator(): void {
        Notification::fake();
        Bus::fake([AttachGeneratedPdfJob::class]);
        $role      = $this->makeRole('AutoOtherRole');
        $submitter = $this->makeUser('AutoOtherSubmitter');
        $creator   = $this->makeUser('AutoOtherCreator');
        $this->assignRole($submitter, $role);
        $this->makeScheme('scheme-auto-other', [$role]);

        $this->actingAs($submitter);
        $this->submitThroughApproval($this->makeDocument($creator), 1);

        Notification::assertSentTo($creator, ApprovalDecidedNotification::class, fn ($notification) => $notification->decision === 'approved');
        Notification::assertNotSentTo($submitter, ApprovalDecidedNotification::class);
    }

    public function test_partial_auto_approval_attaches_no_pdf_yet(): void {
        Notification::fake();
        Bus::fake([AttachGeneratedPdfJob::class]);
        $roleA   = $this->makeRole('AutoPartialARole');
        $roleB   = $this->makeRole('AutoPartialBRole');
        $creator = $this->makeUser('AutoPartialCreator');
        $this->assignRole($creator, $roleA);
        $this->makeScheme('scheme-auto-partial', [$roleA, $roleB]);

        $this->actingAs($creator);
        $this->submitThroughApproval($this->makeDocument($creator), 0);

        Bus::assertNotDispatched(AttachGeneratedPdfJob::class);
    }

    /** Event tingkat awal yang antre sebelum `isFinal` ada: nilainya terbaca `true`. */
    public function test_queued_intermediate_event_without_final_flag_is_not_a_final_decision(): void {
        $event = new ApprovalDecided(new ApprovalInstance, 'approved', new ApprovalInstanceStep, isFinal: true);

        $this->assertFalse($event->isFinalDecision());
        $this->assertTrue((new ApprovalDecided(new ApprovalInstance, 'approved'))->isFinalDecision());
    }

    public function test_final_approval_notifies_creator(): void {
        Notification::fake();

        $role     = $this->makeRole('ApproverRoleA');
        $approver = $this->makeUser('ApproverA');
        $this->assignRole($approver, $role);
        $creator = $this->makeUser('CreatorA');

        $this->makeScheme('scheme-final', [$role]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();

        $response = $this->decideViaHttp($approver, $step, 'approve');

        $this->assertNotEquals(500, $response->getStatusCode(), (string) $response->getContent());
        $this->assertEquals(FormStatus::APPROVED->value, $instance->fresh()->status->value);

        Notification::assertSentTo(
            $creator,
            ApprovalDecidedNotification::class,
            fn ($notification) => $notification->decision === 'approved',
        );
    }

    public function test_reject_notifies_creator_with_notes(): void {
        Notification::fake();

        $role     = $this->makeRole('ApproverRoleB');
        $approver = $this->makeUser('ApproverB');
        $this->assignRole($approver, $role);
        $creator = $this->makeUser('CreatorB');

        $this->makeScheme('scheme-reject', [$role]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();

        $response = $this->actingAs($approver)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'reject', 'notes' => 'kurang lengkap']);

        $this->assertNotEquals(500, $response->getStatusCode(), (string) $response->getContent());
        $this->assertEquals(FormStatus::REJECTED->value, $instance->fresh()->status->value);

        Notification::assertSentTo(
            $creator,
            ApprovalDecidedNotification::class,
            fn ($notification) => $notification->decision === 'rejected' && $notification->notes === 'kurang lengkap',
        );
    }

    public function test_intermediate_step_approval_notifies_next_step_role_candidates(): void {
        Notification::fake();

        $roleA      = $this->makeRole('StepARole');
        $roleB      = $this->makeRole('StepBRole');
        $approverA  = $this->makeUser('StepAApprover');
        $approverB1 = $this->makeUser('StepBApprover1');
        $approverB2 = $this->makeUser('StepBApprover2');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverB1, $roleB);
        $this->assignRole($approverB2, $roleB);
        $creator = $this->makeUser('CreatorC');

        $this->makeScheme('scheme-two-step', [$roleA, $roleB]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);
        $firstStep = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->where('sequence', 0)->first();

        // Step pertama sudah dapat notifikasi pending saat instance dibuat.
        Notification::assertSentTo($approverA, ApprovalPendingNotification::class);

        $response = $this->decideViaHttp($approverA, $firstStep, 'approve');
        $this->assertNotEquals(500, $response->getStatusCode(), (string) $response->getContent());

        // Instance belum selesai (masih ada step B): pembuat belum diberi tahu (notification-center 3.1, W11C-3).
        Notification::assertNotSentTo($creator, ApprovalDecidedNotification::class);

        // KEDUA user role B dapat notifikasi pending (bukan cuma satu).
        Notification::assertSentTo($approverB1, ApprovalPendingNotification::class);
        Notification::assertSentTo($approverB2, ApprovalPendingNotification::class);
    }

    /** Tingkat terlewat (0 lalu 2): belum APPROVED dan tanpa step berikutnya, jadi bukan keputusan akhir. */
    public function test_approval_without_next_step_but_not_approved_does_not_notify_creator(): void {
        Notification::fake();

        $roleA     = $this->makeRole('GapARole');
        $roleB     = $this->makeRole('GapBRole');
        $approverA = $this->makeUser('GapAApprover');
        $creator   = $this->makeUser('GapCreator');
        $this->assignRole($approverA, $roleA);
        $this->makeScheme('scheme-gap', [0 => $roleA, 2 => $roleB]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);

        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->where('sequence', 0)->first();
        $this->decideViaHttp($approverA, $step, 'approve');

        // Keputusan benar-benar tercatat, dan instance belum selesai.
        $this->assertSame(FormStatus::APPROVED, $step->fresh()->status);
        $this->assertNotSame(FormStatus::APPROVED, $instance->fresh()->status);
        Notification::assertNotSentTo($creator, ApprovalDecidedNotification::class);
    }

    public function test_mail_text_from_users_is_escaped(): void {
        $doc = $this->makeDocument($this->makeUser('EscapeCreator'));
        $doc->setAttribute('code', 'DOC[1]');
        $instance = (new ApprovalInstance)->setRelation('document', $doc);

        $mail = (new ApprovalDecidedNotification($instance, 'rejected', '[teks](http://luar.test)'))->toMail($this->makeUser('EscapeReader'));

        $lines = implode(' ', $mail->introLines);
        $this->assertStringContainsString('DOC\\[1\\]', $lines);
        $this->assertStringContainsString('\\[teks\\]', $lines);
    }

    /**
     * Regresi: pada auto-approve partial step awal SKIPPED/APPROVED, jadi approver step pending
     * berikutnya harus tetap dinotifikasi (dulu hanya step sequence 0 yang dinotifikasi).
     */
    public function test_partial_auto_approve_notifies_next_pending_step_candidates(): void {
        Notification::fake();

        $roleA     = $this->makeRole('PartialARole');
        $roleB     = $this->makeRole('PartialBRole');
        $roleC     = $this->makeRole('PartialCRole');
        $approverA = $this->makeUser('PartialAApprover');
        $approverC = $this->makeUser('PartialCApprover');
        $creator   = $this->makeUser('PartialCreator');
        $this->assignRole($approverA, $roleA);
        $this->assignRole($approverC, $roleC);
        $this->assignRole($creator, $roleB);

        $this->makeScheme('scheme-partial-notify', [$roleA, $roleB, $roleC]);

        $this->actingAs($creator);
        ApprovalInstance::makeInstance($this->makeDocument($creator));

        Notification::assertSentTo($approverC, ApprovalPendingNotification::class);
        Notification::assertNotSentTo($approverA, ApprovalPendingNotification::class);
    }

    public function test_auto_approved_first_step_does_not_send_pending_notification(): void {
        Notification::fake();

        $role    = $this->makeRole('SelfApproverRole');
        $creator = $this->makeUser('SelfApproverCreator');
        $this->assignRole($creator, $role);

        $this->makeScheme('scheme-auto-approve', [$role]);

        $doc = $this->makeDocument($creator);

        // Diajukan oleh creator yang juga approver step 0.
        $this->actingAs($creator);
        ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);

        Notification::assertNothingSentTo($creator);
    }

    public function test_cancel_with_pending_approval_notifies_candidate_approvers(): void {
        Notification::fake();

        $role     = $this->makeRole('CancelRole');
        $approver = $this->makeUser('CancelApprover');
        $this->assignRole($approver, $role);
        $creator = $this->makeUser('CancelCreator');

        $this->makeScheme('scheme-cancel', [$role]);

        $doc = $this->makeDocument($creator);
        ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);

        $doc->update(['status' => FormStatus::CANCELED]);

        Notification::assertSentTo($approver, ApprovalCanceledNotification::class);
    }

    public function test_cancel_after_full_approval_sends_no_new_notification(): void {
        Notification::fake();

        $role     = $this->makeRole('CancelApprovedRole');
        $approver = $this->makeUser('CancelApprovedApprover');
        $this->assignRole($approver, $role);
        $creator = $this->makeUser('CancelApprovedCreator');

        $this->makeScheme('scheme-cancel-approved', [$role]);

        $doc      = $this->makeDocument($creator);
        $instance = ApprovalInstance::makeInstance($doc, [
            'controller' => ApprovalNotificationTestDocumentController::class,
            'parameters' => ['approvalNotificationTestDocument' => $doc->id],
        ]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->first();
        $this->decideViaHttp($approver, $step, 'approve');

        Notification::fake(); // reset — hanya peduli event setelah titik ini

        $doc->fresh()->update(['status' => FormStatus::CANCELED]);

        Notification::assertNothingSent();
    }
}
