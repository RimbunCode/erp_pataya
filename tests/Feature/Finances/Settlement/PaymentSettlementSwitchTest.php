<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\PostingDocumentType;
use App\Models\Core\CoreSetting;
use App\Models\Core\Log;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\PostingProfile;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Posting\PostingProfileInitializer;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\Posting\PostingRoleRequirements;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\SettlementReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 7.3 (Requirement 7.8, 12.1-12.2): sakelar jurnal pelunasan, syarat aktivasinya, toleransi, perintah
 * operator, dan laporan peran akun yang belum dipetakan.
 */
class PaymentSettlementSwitchTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private const SETTLEMENT_ROLES = ['customer_advance', 'supplier_advance', 'fx_gain', 'fx_loss', 'payment_difference'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, FinanceSetting::class]);
    }

    private function switch(): PaymentSettlementSwitch {
        return app(PaymentSettlementSwitch::class);
    }

    private function withoutBaseCurrency(): void {
        CoreSetting::current()->forceFill(['default_currency_id' => null])->save();
    }

    private function proveReadiness(): void {
        $this->app->bind(SettlementReadiness::class, fn () => new class implements SettlementReadiness
        {
            public function blockers(): array {
                return [];
            }

            public function notices(): array {
                return [];
            }
        });
    }

    public function test_the_switch_is_off_and_the_tolerance_zero_by_default(): void {
        $this->assertFalse($this->switch()->isEnabled());
        $this->assertSame('0.0000', $this->switch()->tolerance());

        $setting = FinanceSetting::current()->refresh();
        $this->assertFalse($setting->payment_allocation_enabled);
        $this->assertSame('0.0000', $setting->payment_tolerance);
    }

    /** Syarat yang tidak dapat dibuktikan menolak aktivasi; syarat berbasis data diuji `SettlementReadinessTest`. */
    public function test_enabling_is_rejected_while_the_requirements_are_not_proven(): void {
        $this->withoutBaseCurrency();
        foreach ([
            fn () => $this->switch()->enable(),
            fn () => app(SettingsService::class)->updateInternal(FinanceSetting::class, ['payment_allocation_enabled' => true]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Aktivasi tanpa bukti harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertContains(__('finances/paymentAllocation.activation.base_currency_missing'), $e->errors()['payment_allocation_enabled']);
            }
            $this->assertFalse($this->switch()->isEnabled());
        }
    }

    public function test_enabling_needs_proof_only_on_the_transition_and_disabling_is_always_allowed(): void {
        $this->actingAs($this->user);
        $this->proveReadiness();
        $this->switch()->enable();
        $this->assertTrue($this->switch()->isEnabled());
        $this->assertSame(1, Log::query()->where('loggable_type', FinanceSetting::class)->count(), 'Perubahan sakelar tercatat di audit.');

        // Syarat kembali tidak terbukti: pengaturan lain tetap dapat disimpan, dan sakelar tetap dapat dimatikan.
        $this->app->bind(SettlementReadiness::class, fn () => new class implements SettlementReadiness
        {
            public function blockers(): array {
                return ['tidak terbukti'];
            }

            public function notices(): array {
                return [];
            }
        });
        $this->switch()->setTolerance('1.5');
        $this->assertSame('1.5000', $this->switch()->tolerance());
        $this->assertTrue($this->switch()->isEnabled());

        $this->switch()->disable();
        $this->assertFalse($this->switch()->isEnabled());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidTolerances(): array {
        return ['negatif' => ['-1'], 'bukan angka' => ['abc'], 'lima desimal' => ['0.00001'], 'terlalu besar' => ['1000.0001']];
    }

    #[DataProvider('invalidTolerances')]
    public function test_an_invalid_tolerance_is_rejected(string $tolerance): void {
        try {
            $this->switch()->setTolerance($tolerance);
            $this->fail('Toleransi tidak sah harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_tolerance', $e->errors());
        }

        $this->assertSame('0.0000', $this->switch()->tolerance());
    }

    /** Requirement 7.8: paling banyak 1.000 dalam mata uang dasar, lewat jalur tulis mana pun. */
    public function test_the_tolerance_is_capped_at_one_thousand_on_every_write_path(): void {
        $message = __('finances/paymentAllocation.errors.tolerance_out_of_range', ['max' => '1000']);

        $this->assertSame(0, Artisan::call('finance:payment-allocation', ['--tolerance' => '1000']));
        $this->assertSame('1000.0000', $this->switch()->tolerance());
        $this->assertSame(1, Artisan::call('finance:payment-allocation', ['--tolerance' => '1000.0001']));
        $this->assertStringContainsString($message, Artisan::output());
        $this->assertSame('1000.0000', $this->switch()->tolerance());

        foreach (['1000.0001', '-0.0001', '1000000000000'] as $value) {
            try {
                FinanceSetting::current()->refresh()->forceFill(['payment_tolerance' => $value])->save();
                $this->fail("Toleransi {$value} harus ditolak model.");
            } catch (ValidationException $e) {
                $this->assertSame([$message], $e->errors()['payment_tolerance']);
            }
        }
        $this->assertSame('1000.0000', $this->switch()->tolerance());

        FinanceSetting::current()->refresh()->forceFill(['payment_tolerance' => '999.9999'])->save();
        $this->assertSame('999.9999', $this->switch()->tolerance());
    }

    public function test_the_generic_settings_form_cannot_write_the_switch_or_the_tolerance(): void {
        $this->proveReadiness();

        foreach (['payment_allocation_enabled' => true, 'payment_tolerance' => 5] as $key => $value) {
            $this->assertArrayNotHasKey($key, FinanceSetting::rules());
            try {
                app(SettingsService::class)->update(FinanceSetting::class, [$key => $value]);
                $this->fail("{$key} tidak boleh ditulis form umum.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
        $this->assertFalse($this->switch()->isEnabled());
    }

    public function test_the_operator_command_reports_refuses_and_changes_the_switch(): void {
        $this->assertSame(0, Artisan::call('finance:payment-allocation'));
        $this->assertStringContainsString('finance_payment_allocation_enabled: false', Artisan::output());

        $this->withoutBaseCurrency();
        $this->assertSame(1, Artisan::call('finance:payment-allocation', ['action' => 'enable']));
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.base_currency_missing'), Artisan::output());
        $this->assertFalse($this->switch()->isEnabled());

        $this->proveReadiness();
        $this->assertSame(0, Artisan::call('finance:payment-allocation', ['action' => 'enable', '--tolerance' => '2']));
        $output = Artisan::output();
        $this->assertStringContainsString('finance_payment_allocation_enabled: true', $output);
        $this->assertStringContainsString('finance_payment_tolerance: 2.0000', $output);

        $this->assertSame(0, Artisan::call('finance:payment-allocation', ['action' => 'disable']));
        $this->assertFalse($this->switch()->isEnabled());
        $this->assertSame(2, Artisan::call('finance:payment-allocation', ['action' => 'hapus']));
        $this->assertSame(1, Artisan::call('finance:payment-allocation', ['--tolerance' => '-3']));
    }

    public function test_settlement_roles_are_required_only_with_the_switch_on(): void {
        $type = PostingDocumentType::PaymentEntry;
        // `payment_difference` dibutuhkan walau toleransi 0: kelebihan receh dibukukan ke sana (Requirement 7.8).
        $this->assertSame(self::SETTLEMENT_ROLES, array_column(PostingRoleRequirements::settlementRolesFor($type), 'value'));
        $this->assertSame([], PostingRoleRequirements::settlementRolesFor(PostingDocumentType::SalesInvoice));

        $account = $this->makeAccount('1231', 'Piutang Dagang', 'asset', 'debit', 'receivable');
        $profile = app(PostingProfileService::class)->createDraft('Profil', '2026-01-01', null, ['receivable' => $account->id, 'payable' => $account->id]);
        $roles   = fn (array $unmapped): array => collect($unmapped)->firstWhere('document_type', $type->value)['roles'] ?? [];

        $this->assertSame([], $roles(PostingRoleRequirements::unmapped($profile)));
        $this->assertSame(self::SETTLEMENT_ROLES, $roles(PostingRoleRequirements::unmapped($profile, settlement: true)));
    }

    public function test_the_profile_initializer_reports_settlement_roles_without_guessing_accounts(): void {
        $this->makeAccount('2300', 'Uang Muka Pelanggan', 'liability', 'credit');

        $report = app(PostingProfileInitializer::class)->analyze();
        $this->assertSame(['customer_advance', 'supplier_advance', 'fx_gain', 'fx_loss', 'payment_difference'], $report['settlement']['unmapped_roles']);
        $this->assertArrayNotHasKey('customer_advance', $report['resolved']);

        $this->assertSame(0, Artisan::call('finance:init-posting-profile', ['--report' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Peran pelunasan belum dipetakan', $output);
        $this->assertSame(1, preg_match('/Peran akun master[^\n]*\n([^\n]*)/', $output, $matches));
        $this->assertStringNotContainsString('customer_advance', $matches[1]);
        $this->assertStringNotContainsString('payment_difference', $matches[1]);
    }
}
