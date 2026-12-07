<?php

namespace Tests\Support;

use App\Enums\RateType;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;

/**
 * Fixture ringan revaluasi FX (Finance Fase 6, Task 6): satu akun bank USD dengan jejak jumlah asing lengkap, akun untung
 * dan rugi belum terealisasi yang dipetakan di profil aktif, dan kurs `closing`. Dipakai bersama `BuildsFinanceFixtures`,
 * `CreatesExchangeRates`, dan `EnablesEnginePosting`. Saldo 1.000 USD @15.500 menjadi 15.700.000 pada kurs 15.700,
 * jadi untung belum terealisasi 200.000.
 */
trait BuildsForeignBankRevaluation {
    protected Account $usdBank;
    protected Account $equity;
    protected Account $unrealizedGain;
    protected Account $unrealizedLoss;

    protected function setUpForeignBank(): void {
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();

        $this->usdBank        = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->equity         = $this->makeAccount('3000', 'Modal', 'equity', 'credit');
        $this->unrealizedGain = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $this->unrealizedLoss = $this->makeAccount('5900', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->enableEnginePosting(['unrealized_fx_gain' => $this->unrealizedGain, 'unrealized_fx_loss' => $this->unrealizedLoss]);
    }

    protected function postForeignBank(string $date, string $usd, string $rate): Journal {
        $base = number_format((float) $usd * (float) $rate, 2, '.', '');

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->usdBank->id, debit: $base, foreign: new ForeignAmount('USD', $usd, $rate)),
                new JournalLineDraft($this->equity->id, credit: $base),
            ],
        ));
    }

    protected function closingRateOn(string $date, string $rate): void {
        $this->makeRate('USD', 'IDR', $rate, $date, RateType::Closing);
    }

    protected function periodNamed(string $name): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    protected function latestRevaluation(): FxRevaluation {
        return FxRevaluation::query()->latest('created_at')->firstOrFail();
    }
}
