<?php

namespace Database\Seeders;

use App\Enums\AccountRole as Role;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\PostingProfileInitializer;
use App\Services\Finances\Posting\PostingProfileService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Profil posting siap pakai: akun mana yang dipakai tiap jenis jurnal otomatis, mengikuti praktik umum ERP (keputusan pemilik
 * produk 24 Desember 2026, menggantikan "dipilih akuntan"; spec `finance-default-seeders`).
 *
 * Hanya berjalan bila belum ada satu pun profil. Akun peran yang punya tepat satu calon di bagan akun perusahaan
 * (`PostingProfileInitializer::analyze`) didahulukan; sisanya memakai nomor akun bawaan `AccountSeeder`. Bila ada akun yang
 * tidak ditemukan, profil dibiarkan draft untuk dilengkapi.
 */
class PostingProfileSeeder extends Seeder {
    public const PROFILE_NAME = 'Profil Posting Standar';

    /** Peran => [nomor akun bawaan, jenis akar yang diharapkan] */
    private const array ACCOUNTS = [
        Role::Receivable->value                 => ['1231', 'asset'],
        Role::Payable->value                    => ['2211', 'liability'],
        Role::Revenue->value                    => ['4110', 'income'],
        Role::CostOfGoodsSold->value            => ['4210', 'income'],
        Role::Stock->value                      => ['1241', 'asset'],
        Role::StockReceivedButNotBilled->value  => ['2214', 'liability'],
        Role::StockAdjustment->value            => ['5110', 'expense'],
        Role::ExpenseIncludedInValuation->value => ['2221', 'liability'],
        Role::FixedAsset->value                 => ['1110', 'asset'],
        Role::AccumulatedDepreciation->value    => ['1120', 'asset'],
        Role::DepreciationExpense->value        => ['5210', 'expense'],
        Role::CapitalWorkInProgress->value      => ['1130', 'asset'],
        Role::GainLossDisposal->value           => ['4310', 'income'],
        Role::AssetRevaluation->value           => ['3300', 'equity'],
        Role::CashOrBank->value                 => ['1221', 'asset'],
        Role::TaxOutput->value                  => ['2310', 'liability'],
        Role::TaxInput->value                   => ['1271', 'asset'],
        Role::WithholdingReceivable->value      => ['1272', 'asset'],
        Role::WithholdingPayable->value         => ['2330', 'liability'],
        Role::Rounding->value                   => ['5370', 'expense'],
        Role::Discount->value                   => ['4130', 'income'],
        Role::FxGain->value                     => ['4320', 'income'],
        Role::FxLoss->value                     => ['5320', 'expense'],
        Role::CustomerAdvance->value            => ['2240', 'liability'],
        Role::SupplierAdvance->value            => ['1260', 'asset'],
        Role::PaymentDifference->value          => ['5340', 'expense'],
        Role::UnrealizedFxGain->value           => ['4330', 'income'],
        Role::UnrealizedFxLoss->value           => ['5330', 'expense'],
        Role::RetainedEarnings->value           => ['3210', 'equity'],
        Role::Suspense->value                   => ['1290', 'asset'],
    ];

    /** Aturan per barang: [nomor akun, jenis akar, atribut aturan] */
    private const array RULES = [
        // Pembelian jasa langsung menjadi beban; barang non-stok selain jasa adalah aset tetap.
        ['5270', 'expense', ['role' => 'expense', 'document_type' => 'purchase_invoice', 'item_type' => 'service']],
        ['1110', 'asset', ['role' => 'expense', 'document_type' => 'purchase_invoice', 'item_type' => 'inventory', 'is_stock_item' => false]],
        ['1110', 'asset', ['role' => 'expense', 'document_type' => 'purchase_invoice', 'item_type' => 'vehicle', 'is_stock_item' => false]],
        ['4140', 'income', ['role' => 'revenue', 'document_type' => 'sales_invoice', 'variant' => 'normal', 'item_type' => 'service']],
        ['4120', 'income', ['role' => 'revenue', 'document_type' => 'sales_invoice', 'variant' => 'return']],
    ];

    public function run(): void {
        // Satu transaksi: profil yang gagal di tengah jalan tidak boleh tertinggal dan membuat deploy berikutnya melewatinya.
        DB::transaction(fn () => $this->createProfile());
    }

    private function createProfile(): void {
        if (PostingProfile::query()->exists()) {
            return;
        }

        $initializer = app(PostingProfileInitializer::class);
        $profiles    = app(PostingProfileService::class);
        $resolved    = array_map(static fn (array $row): string => $row['id'], $initializer->analyze()['resolved']);
        $accounts    = [];
        foreach (self::ACCOUNTS as $role => [$number, $rootType]) {
            $accounts[$role] = $resolved[$role] ?? $this->accountId($number, $rootType);
        }
        // Barang stok: faktur menutup akun "diterima belum ditagih" yang dibuka penerimaan barang.
        $accounts[Role::Expense->value] = $accounts[Role::StockReceivedButNotBilled->value];
        $missing                        = array_keys(array_filter($accounts, static fn (?string $id): bool => $id === null));

        $rules = [];
        foreach (self::RULES as [$number, $rootType, $attributes]) {
            $accountId = $this->accountId($number, $rootType);
            if ($accountId === null) {
                $missing[] = "{$attributes['document_type']}:{$number}";

                continue;
            }
            $rules[] = [...$attributes, 'account_id' => $accountId];
        }

        $profile = $profiles->createDraft(
            self::PROFILE_NAME,
            $initializer->defaultEffectiveFrom(),
            null,
            array_filter($accounts),
            $rules,
            'Dibuat otomatis mengikuti praktik umum ERP. Ubah lewat versi baru bila perlu.',
        );
        if ($missing !== []) {
            $this->command?->warn('Profil posting dibuat sebagai draft; akun berikut belum ditemukan: ' . implode(', ', $missing));

            return;
        }

        $profiles->activate($profile);
        $this->splitTax($profile->effective_from->toDateString());
    }

    private function accountId(string $number, string $rootType): ?string {
        return Account::query()
            ->where('account_number', $number)
            ->where('root_type', $rootType)
            ->where('is_group', false)
            ->where('is_disabled', false)
            ->value('id');
    }

    /**
     * PPN dicatat di akunnya sendiri: tanpa ini PPN ikut tertanam di beban dan pendapatan, dan akun "diterima belum ditagih"
     * tidak pernah kembali nol. Berlaku sejak awal profil, atau sejak hari ini bila sudah ada transaksi, sehingga cara catat
     * dokumen lama tidak berubah.
     */
    private function splitTax(string $profileFrom): void {
        $hasTransactions = Journal::query()->withoutGlobalScopes()->exists()
            || SalesInvoice::query()->withoutGlobalScopes()->exists()
            || PurchaseInvoice::query()->withoutGlobalScopes()->exists();
        $from = $hasTransactions ? app(FiscalPeriodService::class)->businessDay(CarbonImmutable::now()) : $profileFrom;

        app(SettingsService::class)->updateInternal(FinanceSetting::class, static fn (FinanceSetting $setting): array => [
            'tax_split_from' => array_map(static fn (?string $current): string => $current ?? $from, [
                ...array_fill_keys(FinanceSetting::TAX_SPLIT_DOCUMENT_TYPES, null),
                ...($setting->tax_split_from ?? []),
            ]),
        ]);
    }
}
