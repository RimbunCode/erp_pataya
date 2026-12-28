<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\JournalStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 1, Task 10.1 (Requirement 11.1-11.2, 14.1): `JournalController` index, show, dan reverse.
 */
class JournalControllerTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Journal $journal;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');

        $this->journal = app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-11-04 10:30:00'),
            [
                new JournalLineDraft($this->cash->id, 150000.5, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, 150000.5, againstAccountId: $this->cash->id),
            ],
            $this->branch,
            'test:journal:default',
            $this->branch->id,
            'Penjualan tunai',
        ));
        // Halaman Jurnal hanya membalik Journal Voucher; jurnal milik dokumen lain dibatalkan lewat dokumennya.
        Journal::query()->toBase()->where('id', $this->journal->id)->update(['source_type' => (new JournalVoucher)->getMorphClass()]);
        $this->journal->refresh();
    }

    /**
     * @param  list<string>  $permissions  izin Journal yang diberikan
     * @return array<string, mixed>
     */
    private function permissionSession(array $permissions): array {
        $flags = array_fill_keys($permissions, true);

        return [
            'permissions' => [
                Journal::class => [0 => [['model' => Journal::class, 'level' => 0, 'only_creator' => false, 'permissions' => $flags]]],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    private function actingWith(array $permissions): static {
        return $this->withSession($this->permissionSession($permissions))->withCookie('lang', 'en')->actingAs($this->user);
    }

    public function test_index_requires_select_permission(): void {
        $this->actingWith(['read'])->get(route('journals.index'))->assertForbidden();
        $this->actingWith(['select'])->get(route('journals.index'))->assertOk()->assertInertia(fn ($page) => $page->component('Finances/Journals/Index'));
    }

    public function test_journal_columns_expose_source_and_period_relations(): void {
        $columns = collect(Journal::computeColumnsFlat(true))->keyBy('name');

        foreach (['code', 'transaction_date', 'source', 'status', 'total_debit', 'total_credit', 'fiscal_period'] as $name) {
            $this->assertTrue($columns->has($name), "Kolom {$name} tidak ada di daftar jurnal.");
        }
        $this->assertSame('morph', $columns['source']['typeRelation']);
    }

    public function test_show_requires_read_permission(): void {
        $this->actingWith(['select'])->get(route('journals.show', $this->journal))->assertForbidden();
    }

    public function test_show_returns_lines_and_server_computed_totals(): void {
        $this->actingWith(['select', 'read'])->get(route('journals.show', $this->journal))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finances/Journals/Show')
                ->where('journal.id', $this->journal->id)
                ->where('journal.code', $this->journal->code)
                ->has('lines', 2)
                ->where('lines.0.account.account_number', '1100')
                ->where('lines.0.debit', 150000.5)
                ->where('totals.debit', '150000.50')
                ->where('totals.credit', '150000.50')
                ->where('totals.balanced', true)
                ->where('minorUnit', 2)
                ->where('canReverse', false));
    }

    public function test_show_exposes_the_soft_close_and_reopened_period_markers(): void {
        $this->actingWith(['select', 'read'])->get(route('journals.show', $this->journal))
            ->assertInertia(fn ($page) => $page
                ->where('journal.posted_in_soft_closed', false)
                ->where('journal.posted_in_reopened_period', false));

        DB::table('journals')->where('id', $this->journal->id)->update(['posted_in_soft_closed' => true, 'posted_in_reopened_period' => true]);

        $this->actingWith(['select', 'read'])->get(route('journals.show', $this->journal))
            ->assertInertia(fn ($page) => $page
                ->where('journal.posted_in_soft_closed', true)
                ->where('journal.posted_in_reopened_period', true));
    }

    public function test_show_exposes_the_tax_rule_version_of_tax_lines_and_link_permission(): void {
        // Halaman Inertia diperiksa lewat props; manifest Vite build lokal tidak diperlukan.
        $this->withoutVite();
        $tax      = Tax::query()->create(['name' => 'PPN 12%', 'rate' => 12]);
        $versions = app(TaxRuleVersionService::class);
        $version  = $versions->activate($versions->createDraft($tax, ['effective_from' => '2026-01-01', 'rate' => 12, 'dpp_numerator' => 11, 'dpp_denominator' => 12]));
        $journal  = app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-11-05 10:30:00'),
            [
                new JournalLineDraft($this->cash->id, 112, 0),
                new JournalLineDraft($this->revenue->id, 0, 100),
                new JournalLineDraft($this->revenue->id, 0, 12, taxRuleVersionId: $version->id),
            ],
            $this->branch,
            'test:journal:tax',
            $this->branch->id,
        ));

        $grant = fn (string $model, array $flags): array => [$model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($flags, true)]]]];

        $this->withSession([
            'permissions'         => [...$grant(Journal::class, ['select', 'read']), ...$grant(Tax::class, ['read']), ...$grant(TaxRuleVersion::class, ['read'])],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->withCookie('lang', 'en')->actingAs($this->user)->get(route('journals.show', $journal))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('canViewTaxRules', true)
                ->where('lines.0.tax_rule_version', null)
                ->where('lines.2.tax_rule_version.id', $version->id)
                ->where('lines.2.tax_rule_version.number', 1)
                ->where('lines.2.tax_rule_version.tax_id', $tax->id)
                ->where('lines.2.tax_rule_version.tax_name', 'PPN 12%')
                ->where('lines.2.tax_rule_version.missing', false));

        $this->actingWith(['select', 'read'])->get(route('journals.show', $journal))
            ->assertInertia(fn ($page) => $page->where('canViewTaxRules', false));
    }

    public function test_can_reverse_requires_permission_and_reversible_state(): void {
        $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $this->journal))
            ->assertInertia(fn ($page) => $page->where('canReverse', true));

        $reversal = app(JournalReversalService::class)->reverse($this->journal);

        $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $this->journal->id))
            ->assertInertia(fn ($page) => $page->where('canReverse', false)->where('journal.status', JournalStatus::Reversed->value));
        $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $reversal))
            ->assertInertia(fn ($page) => $page->where('canReverse', false)->where('journal.reverses_journal_id', $this->journal->id));
    }

    public function test_show_voided_journal_lists_soft_deleted_lines(): void {
        GeneralLedger::query()->where('journal_id', $this->journal->id)->update(['deleted_at' => now()]);
        Journal::query()->whereKey($this->journal->id)->update(['status' => JournalStatus::Voided->value]);

        $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $this->journal))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('lines', 2)
                ->where('lines.0.deleted_at', fn ($value) => $value !== null)
                ->where('totals.active_lines', 0)
                ->where('totals.balanced', true)
                ->where('canReverse', false));
    }

    public function test_reverse_is_forbidden_with_only_read_permission(): void {
        $this->actingWith(['select', 'read'])->post(route('journals.reverse', $this->journal), ['reason' => 'x'])->assertForbidden();

        $this->assertSame(JournalStatus::Posted->value, $this->journal->fresh()->status);
        $this->assertSame(1, Journal::count());
    }

    public function test_reverse_creates_reversing_journal_and_redirects_to_it(): void {
        $response = $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), [
            'date'   => now()->toDateString(),
            'reason' => 'Salah akun',
        ]);

        $reversal = Journal::query()->where('reverses_journal_id', $this->journal->id)->firstOrFail();
        $response->assertRedirect(route('journals.show', $reversal));

        $this->assertSame(JournalStatus::Reversed->value, $this->journal->fresh()->status);
        $this->assertSame('Salah akun', $reversal->reversal_reason);
        $this->assertSame($reversal->id, $this->journal->fresh()->reversed_by_journal_id);
    }

    public function test_reverse_requires_a_reason(): void {
        foreach ([[], ['reason' => ''], ['reason' => '   ']] as $payload) {
            $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), $payload)
                ->assertSessionHasErrors('reason');
        }

        $this->assertSame(JournalStatus::Posted->value, $this->journal->fresh()->status);
        $this->assertSame(1, Journal::count());
    }

    public function test_reverse_rejects_date_before_the_original_journal_date(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), [
            'date'   => '2026-11-03',
            'reason' => 'Salah tanggal',
        ])->assertSessionHasErrors('date');

        $this->assertSame(1, Journal::count());
    }

    public function test_reverse_rejects_date_in_the_future(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), [
            'date'   => CarbonImmutable::now()->addDays(2)->toDateString(),
            'reason' => 'Terlalu maju',
        ])->assertSessionHasErrors('date');

        $this->assertSame(1, Journal::count());
    }

    public function test_reverse_accepts_the_original_journal_day(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), [
            'date'   => '2026-11-04',
            'reason' => 'Hari yang sama',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(JournalStatus::Reversed->value, $this->journal->fresh()->status);
    }

    public function test_show_exposes_reversal_date_bounds_in_company_timezone(): void {
        $timezone = app(FiscalPeriodService::class)->companyTimezone();
        $today    = CarbonImmutable::now($timezone)->toDateString();

        $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $this->journal))
            ->assertInertia(fn ($page) => $page
                ->where('reversal.min_date', CarbonImmutable::parse('2026-11-04 10:30:00')->setTimezone($timezone)->toDateString())
                ->where('reversal.max_date', $today)
                ->where('reversal.default_date', $today));
    }

    public function test_reverse_ignores_attributes_outside_date_and_reason(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), [
            'reason'        => 'ok',
            'status'        => JournalStatus::Voided->value,
            'posting_key'   => 'hacked',
            'total_debit'   => 1,
            'legacy_origin' => true,
        ])->assertRedirect();

        $reversal = Journal::query()->where('reverses_journal_id', $this->journal->id)->firstOrFail();
        $this->assertSame(JournalStatus::Posted->value, $reversal->status);
        $this->assertSame('test:journal:default:reversal', $reversal->posting_key);
        $this->assertSame('150000.5000', $reversal->total_debit);
        $this->assertFalse($reversal->legacy_origin);
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 7. */
    public function test_a_journal_that_comes_from_a_document_cannot_be_reversed_from_the_journal_page(): void {
        foreach ([[SalesInvoice::class, false], [JournalVoucher::class, true]] as [$source, $allowed]) {
            Journal::query()->toBase()->where('id', $this->journal->id)->update(['source_type' => $source, 'source_id' => (string) Str::ulid()]);

            $this->actingWith(['select', 'read', 'reverse'])->get(route('journals.show', $this->journal))
                ->assertInertia(fn ($page) => $page->where('canReverse', $allowed));
            $response = $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['reason' => 'x']);
            $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors(['reverse' => __('finances/journal.errors.owned_by_document', [], 'en')]);
        }
    }

    public function test_reverse_twice_returns_validation_error_not_server_error(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['reason' => 'a'])->assertRedirect();

        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['reason' => 'b'])
            ->assertSessionHasErrors('reverse');

        $this->assertSame(1, Journal::query()->where('reverses_journal_id', $this->journal->id)->count());
    }

    public function test_reverse_into_closed_period_with_enforcement_returns_date_error(): void {
        $period = app(FiscalPeriodService::class)->generateYear(2026)->periods()->where('name', '2026-12')->firstOrFail();
        $this->setCloseSequential(false);
        // Pelaku penutupan adalah pengguna lain: peran di database pengguna uji akan menggantikan izin sesi `actingWith`.
        $closer = User::factory()->create();
        $this->grantFiscalPeriodPermissions($closer, ['close_period']);
        $this->softClosePeriodForTest($period, $closer);
        app(SettingsService::class)->update(FinanceSetting::class, ['enforce_fiscal_period' => true]);

        CarbonImmutable::setTestNow('2026-12-20 03:00:00');

        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['date' => '2026-12-15', 'reason' => 'x'])
            ->assertSessionHasErrors('date');

        $this->assertSame(JournalStatus::Posted->value, $this->journal->fresh()->status);
        $this->assertSame(1, Journal::count());
    }

    public function test_reverse_date_is_read_in_the_company_timezone(): void {
        CarbonImmutable::setTestNow('2026-12-20 03:00:00');
        app(FiscalPeriodService::class)->generateYear(2026);

        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['date' => '2026-12-01', 'reason' => 'x'])->assertRedirect();

        $reversal = Journal::query()->where('reverses_journal_id', $this->journal->id)->firstOrFail();
        $this->assertSame('2026-12-01', app(FiscalPeriodService::class)->businessDay($reversal->transaction_date));
        $this->assertSame('2026-12', $reversal->fiscalPeriod->name);
    }

    protected function tearDown(): void {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_reverse_validates_input(): void {
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['date' => 'bukan-tanggal'])
            ->assertSessionHasErrors('date');
        $this->actingWith(['select', 'read', 'reverse'])->post(route('journals.reverse', $this->journal), ['reason' => str_repeat('a', 1001)])
            ->assertSessionHasErrors('reason');

        $this->assertSame(JournalStatus::Posted->value, $this->journal->fresh()->status);
    }
}
