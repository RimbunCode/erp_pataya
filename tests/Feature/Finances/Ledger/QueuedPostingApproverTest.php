<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\PostingActor;
use App\Services\Finances\Posting\PostingExecutionResolver;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\Support\StripsEventProperty;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 6 Desember 2026 (pengganti U-6-10): pada mode antrean, event posting Sales/Purchase Invoice
 * membawa id pengguna yang meng-approve dan listener menjalankan posting sebagai pengguna itu, sehingga penegakan status
 * periode memeriksa izin `post_in_soft_closed` dari database atas pengguna tersebut. Job dijalankan seperti worker:
 * tanpa pengguna login, event diserialisasi lebih dulu.
 */
class QueuedPostingApproverTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase, StripsEventProperty;

    private Account $receivable;
    private Account $sales;
    private Account $expenseHead;
    private Account $payable;
    private PurchaseOrder $purchaseOrder;
    private FiscalPeriodService $periods;
    private User $privileged;
    private User $plain;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class]);
        $this->receivable  = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->sales       = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expenseHead = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable     = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'revenue' => $this->sales, 'expense' => $this->expenseHead, 'payable' => $this->payable]);

        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code' => 'PO-QUEUE-1', 'date' => now(), 'status' => [FormStatus::SUBMITTED], 'created_by_id' => $this->user->id,
        ]));

        $this->periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subDays(40)->year, now()->year]) as $year) {
            $this->periods->generateYear($year);
        }

        $this->privileged = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->privileged, ['post_in_soft_closed']);
        $this->plain = User::factory()->create();
        // Penyetuju terafiliasi ke cabang utama: aksi service faktur berbatas cabang (P3) menolak pengguna tanpa cabang.
        $this->privileged->branches()->attach($this->branch->id);
        $this->plain->branches()->attach($this->branch->id);

        $this->switchPeriodEnforcement();
        $this->setCloseSequential(false);
        app(SettingsService::class)->updateInternal(FinanceSetting::class, ['posting_executions' => array_fill_keys(PostingDocumentType::values(), 'queue')]);
        PostingExecutionResolver::forget();
    }

    private function pastDate(): string {
        return now()->subDays(35)->toDateString();
    }

    private function periodOf(string $date): FiscalPeriod {
        return $this->periods->resolve($this->periods->bookingDate($date)) ?? $this->fail("Tidak ada periode untuk {$date}");
    }

    private function salesInvoice(string $date): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, ['date' => $date]);
    }

    private function purchaseInvoice(string $date): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'              => $date, 'expanse_head_account_id' => $this->expenseHead->id, 'credit_account_id' => $this->payable->id,
            'purchase_order_id' => $this->purchaseOrder->id, 'branch_id' => $this->branch->id, 'status' => [FormStatus::SUBMITTED],
        ]);
        PurchaseInvoiceItem::create(['purchase_invoice_id' => $invoice->id, 'item_id' => ItemVariant::factory()->create()->id, 'quantity' => 2, 'rate' => 1000, 'tax_rate' => 10]);

        return $invoice->fresh();
    }

    private function softClose(string $date): void {
        $this->softClosePeriodForTest($this->periodOf($date));
    }

    private function hardClose(string $date): void {
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
    }

    /**
     * Job antrean yang diantrekan oleh `$approve`, dengan event yang sudah diserialisasi seperti di worker.
     */
    private function capturedJob(callable $approve): CallQueuedListener {
        Queue::fake();
        $approve();
        Queue::assertPushed(CallQueuedListener::class);

        /** @var CallQueuedListener $job */
        $job = Queue::pushed(CallQueuedListener::class)->first();
        Queue::fake();

        return $job;
    }

    /**
     * Menjalankan job seperti worker: tanpa pengguna login; keadaan login harus kembali kosong sesudahnya.
     */
    private function runAsWorker(CallQueuedListener $job): void {
        $event = unserialize(serialize($job->data[0]));
        Auth::logout();
        try {
            app($job->class)->handle($event);
        } finally {
            $this->assertFalse(Auth::check(), 'Keadaan login worker harus kembali kosong.');
        }
    }

    private function journalOf(SalesInvoice|PurchaseInvoice $invoice): ?Journal {
        return Journal::query()->where('source_type', $invoice::class)->where('source_id', $invoice->id)->first();
    }

    public function test_the_queued_event_carries_the_approver(): void {
        $invoice = $this->salesInvoice($this->pastDate());
        Auth::login($this->privileged);

        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));

        $this->assertSame($this->privileged->id, $job->data[0]->approvedById);
        $this->assertNull($this->journalOf($invoice), 'Mode antrean: belum ada jurnal sebelum job berjalan.');
    }

    public function test_an_approver_with_permission_posts_in_a_period_soft_closed_before_the_job_runs(): void {
        $date    = $this->pastDate();
        $invoice = $this->salesInvoice($date);
        Auth::login($this->privileged);
        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));

        $this->softClose($date);
        $this->runAsWorker($job);

        $journal = $this->journalOf($invoice);
        $this->assertNotNull($journal);
        $this->assertTrue($journal->posted_in_soft_closed);
        $this->assertSame($this->privileged->id, $journal->posted_by_id);
    }

    public function test_an_approver_without_permission_is_refused_in_the_job(): void {
        $date    = $this->pastDate();
        $invoice = $this->salesInvoice($date);
        Auth::login($this->plain);
        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));

        $this->softClose($date);

        try {
            $this->runAsWorker($job);
            $this->fail('Approver tanpa izin harus ditolak pada periode soft close.');
        } catch (ClosedPeriodException) {
            $this->assertNull($this->journalOf($invoice));
        }
    }

    public function test_a_job_without_an_approver_is_refused_on_a_soft_closed_period(): void {
        $date    = $this->pastDate();
        $invoice = $this->salesInvoice($date);
        Auth::logout();
        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));
        $this->assertNull($job->data[0]->approvedById);

        $this->softClose($date);

        $this->expectException(ClosedPeriodException::class);
        $this->runAsWorker($job);
    }

    public function test_an_approver_deactivated_after_approval_is_treated_as_no_user(): void {
        // Keputusan 6 Desember 2026: pengguna nonaktif tidak meminjamkan izinnya kepada job yang berjalan sesudahnya.
        $date    = $this->pastDate();
        $invoice = $this->salesInvoice($date);
        Auth::login($this->privileged);
        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));

        $this->privileged->forceFill(['status' => FormStatus::INACTIVE])->save();
        $this->softClose($date);

        try {
            $this->runAsWorker($job);
            $this->fail('Approver nonaktif harus ditolak pada periode soft close.');
        } catch (ClosedPeriodException) {
            $this->assertNull($this->journalOf($invoice));
        }
    }

    public function test_an_inactive_user_is_not_borrowed_by_the_actor_but_an_active_one_is(): void {
        Auth::logout();
        $this->plain->forceFill(['status' => FormStatus::INACTIVE])->save();

        $seen = PostingActor::runAs($this->plain->id, fn () => Auth::id());
        $this->assertNull($seen, 'Pengguna nonaktif dianggap tanpa pengguna.');

        $seen = PostingActor::runAs($this->privileged->id, fn () => Auth::id());
        $this->assertSame($this->privileged->id, $seen, 'Pengguna aktif tetap dipakai.');
        $this->assertFalse(Auth::check());
    }

    public function test_hard_close_is_never_loosened_for_a_privileged_approver(): void {
        $date    = $this->pastDate();
        $invoice = $this->salesInvoice($date);
        Auth::login($this->privileged);
        $job = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($invoice));

        $this->hardClose($date);

        try {
            $this->runAsWorker($job);
            $this->fail('Periode hard close harus menolak semua posting.');
        } catch (ClosedPeriodException) {
            $this->assertNull($this->journalOf($invoice));
        }
    }

    public function test_purchase_invoice_jobs_follow_the_same_rule(): void {
        $date = $this->pastDate();
        $mine = $this->purchaseInvoice($date);
        $deny = $this->purchaseInvoice($date);

        Auth::login($this->privileged);
        $allowedJob = $this->capturedJob(fn () => app(PurchaseInvoiceService::class)->onApproved($mine));
        Auth::login($this->plain);
        $deniedJob = $this->capturedJob(fn () => app(PurchaseInvoiceService::class)->onApproved($deny));
        $this->assertSame($this->privileged->id, $allowedJob->data[0]->approvedById);

        $this->softClose($date);

        $this->runAsWorker($allowedJob);
        $this->assertTrue($this->journalOf($mine)->posted_in_soft_closed);

        try {
            $this->runAsWorker($deniedJob);
            $this->fail('Approver tanpa izin harus ditolak.');
        } catch (ClosedPeriodException) {
            $this->assertNull($this->journalOf($deny));
        }
    }

    public function test_events_serialized_before_the_approver_property_existed_are_treated_as_no_user(): void {
        $date = $this->pastDate();
        $mine = $this->salesInvoice($date);
        $buy  = $this->purchaseInvoice($date);
        Auth::login($this->privileged);
        $salesJob    = $this->capturedJob(fn () => app(SalesInvoiceService::class)->onApproved($mine));
        $purchaseJob = $this->capturedJob(fn () => app(PurchaseInvoiceService::class)->onApproved($buy));
        $this->softClose($date);
        Auth::logout();

        foreach ([[$salesJob, $mine], [$purchaseJob, $buy]] as [$job, $invoice]) {
            $legacy = $this->eventWithoutProperty($job->data[0], 'approvedById');

            try {
                app($job->class)->handle($legacy);
                $this->fail('Tanpa pengguna, periode soft close harus menolak.');
            } catch (ClosedPeriodException) {
                $this->assertNull($this->journalOf($invoice), 'Ditolak sebagai tanpa pengguna, bukan Error.');
            }
        }
    }

    public function test_the_previous_login_state_is_restored_after_running_as_the_approver(): void {
        Auth::login($this->plain);

        PostingActor::runAs($this->privileged->id, function (): void {
            $this->assertSame($this->privileged->id, Auth::id());
        });
        $this->assertSame($this->plain->id, Auth::id());

        Auth::logout();
        $this->assertSame('x', PostingActor::runAs((string) $this->privileged->id, fn () => 'x'));
        $this->assertFalse(Auth::check());
        $this->assertSame('y', PostingActor::runAs('tidak-ada-pengguna', fn () => 'y'), 'Pengguna yang tidak ada = tanpa pengguna.');
    }

    public function test_retry_from_posting_status_runs_as_the_user_who_pressed_retry(): void {
        $date    = $this->pastDate();
        $invoice = $this->purchaseInvoice($date);
        Auth::login($this->plain);
        $job = $this->capturedJob(fn () => app(PurchaseInvoiceService::class)->onApproved($invoice));
        $this->softClose($date);

        // Job pertama gagal (approver tanpa izin): status posting `failed`.
        try {
            $this->runAsWorker($job);
        } catch (ClosedPeriodException $e) {
            GlPostingStatus::query()->where('referenceable_id', $invoice->id)->update(['status' => FormStatus::FAILED->value, 'last_error' => $e->getMessage()]);
        }
        $status = GlPostingStatus::query()->where('referenceable_id', $invoice->id)->firstOrFail();

        // Pengulang tanpa izin: event membawa id-nya dan job tetap ditolak.
        $this->retryAs($this->plain, $status);
        $this->assertSame($this->plain->id, $this->retriedEvent()->approvedById);
        $deniedJob = $this->lastPushedJob();
        try {
            $this->runAsWorker($deniedJob);
            $this->fail('Pengulang tanpa izin harus ditolak.');
        } catch (ClosedPeriodException) {
            $this->assertNull($this->journalOf($invoice));
        }

        // Pengulang berizin: lolos, dan jurnal tercatat diposting olehnya.
        GlPostingStatus::query()->where('referenceable_id', $invoice->id)->update(['status' => FormStatus::FAILED->value]);
        $this->retryAs($this->privileged, $status->fresh());
        $this->assertSame($this->privileged->id, $this->retriedEvent()->approvedById);
        $this->runAsWorker($this->lastPushedJob());

        $journal = $this->journalOf($invoice);
        $this->assertNotNull($journal);
        $this->assertSame($this->privileged->id, $journal->posted_by_id);
        $this->assertSame($this->periods->businessDay($invoice->date), $this->periods->businessDay($journal->transaction_date), 'Ulangan memakai tanggal dokumen yang sama.');
    }

    private ?CallQueuedListener $pushed = null;

    private function retryAs(User $user, GlPostingStatus $status): void {
        $this->grantModelPermissions($user, GlPostingStatus::class, ['select', 'read', 'write']);
        Queue::fake();
        $this->withCookie('lang', 'en')->actingAs($user)->post(route('gl-posting-statuses.retry', $status))->assertRedirect();
        $this->pushed = Queue::pushed(CallQueuedListener::class)->first();
        $this->assertNotNull($this->pushed, 'Ulangan harus diantrekan.');
    }

    private function lastPushedJob(): CallQueuedListener {
        return $this->pushed;
    }

    private function retriedEvent(): object {
        return $this->pushed->data[0];
    }
}
