<?php

namespace Tests\Feature\Core;

use App\Models\Core\CoreSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Mata uang dasar dan zona waktu perusahaan terkunci sesudah ada pembukuan (keputusan pemilik produk 17 Desember 2026):
 * mata uang dasar sesudah ada jurnal; zona waktu sesudah ada jurnal terposting atau periode fiskal yang bukan `open`.
 */
class CompanyBasisLockTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, RefreshDatabase;

    private SettingsService $settings;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR', 'timezone' => 'Asia/Jakarta'])->save();
        $this->settings = app(SettingsService::class);
        $this->settings->forget(CoreSetting::class);
    }

    private function postJournal(): void {
        $cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $revenue = $this->makeAccount('4100', 'Pendapatan', 'income', 'credit');

        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::now('UTC')->setTime(12, 0),
            lines: [
                new JournalLineDraft($cash->id, 1000, 0, againstAccountId: $revenue->id),
                new JournalLineDraft($revenue->id, 0, 1000, againstAccountId: $cash->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    private function assertLocked(array $attributes, string $field, string $messageKey): void {
        try {
            $this->settings->update(CoreSetting::class, $attributes);
            $this->fail('Perubahan harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
            $this->assertSame(__($messageKey), $exception->errors()[$field][0]);
        }
    }

    public function test_currency_and_timezone_can_change_while_the_ledger_is_empty(): void {
        $this->settings->update(CoreSetting::class, ['default_currency_id' => 'USD', 'timezone' => 'UTC']);

        $setting = CoreSetting::query()->first();
        $this->assertSame(['USD', 'UTC'], [$setting->default_currency_id, $setting->timezone]);
    }

    public function test_the_base_currency_is_locked_once_a_journal_exists(): void {
        $this->postJournal();

        $this->assertLocked(['default_currency_id' => 'USD'], 'default_currency_id', 'core/company.errors.currency_locked');
        $this->assertLocked(['default_currency_id' => null], 'default_currency_id', 'core/company.errors.currency_locked');
        $this->assertSame('IDR', CoreSetting::query()->first()->default_currency_id);
    }

    public function test_saving_the_same_base_currency_and_other_fields_is_still_accepted(): void {
        $this->postJournal();

        $this->settings->update(CoreSetting::class, ['default_currency_id' => 'IDR', 'timezone' => 'Asia/Jakarta', 'company_name' => 'PT Contoh']);
        $this->settings->update(CoreSetting::class, ['default_currency_id' => 'idr']);

        $this->assertSame('PT Contoh', CoreSetting::query()->first()->company_name);
    }

    public function test_the_timezone_is_locked_once_a_journal_is_posted(): void {
        $this->postJournal();

        $this->assertLocked(['timezone' => 'UTC'], 'timezone', 'core/company.errors.timezone_locked');
        $this->assertSame('Asia/Jakarta', CoreSetting::query()->first()->timezone);
    }

    public function test_the_timezone_is_locked_once_a_period_is_closed(): void {
        app(FiscalPeriodService::class)->generateYear((int) now()->year);

        FiscalPeriod::query()->firstOrFail()->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->assertLocked(['timezone' => 'UTC'], 'timezone', 'core/company.errors.timezone_locked');

        FiscalPeriod::query()->firstOrFail()->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $this->assertLocked(['timezone' => 'UTC'], 'timezone', 'core/company.errors.timezone_locked');
    }

    public function test_the_timezone_can_change_while_every_period_is_open_and_no_journal_is_posted(): void {
        app(FiscalPeriodService::class)->generateYear((int) now()->year);

        $this->settings->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->assertSame('UTC', CoreSetting::query()->first()->timezone);
    }

    public function test_the_messages_exist_in_both_languages(): void {
        foreach (['id', 'en'] as $locale) {
            foreach (['currency_locked', 'timezone_locked'] as $key) {
                $this->assertNotSame("core/company.errors.{$key}", trans("core/company.errors.{$key}", [], $locale));
            }
        }
    }
}
