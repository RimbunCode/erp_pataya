<?php

namespace Tests\Support;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\ItemVariant;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Fixture test aksi Faktur Pajak (spek finance-tax-invoice-issue). Dipakai bersama `BuildsFinanceFixtures`. Hari uji
 * 11 Desember 2026 (zona perusahaan UTC); faktur bertanggal 1 Desember 2026, jadi tanggal Faktur Pajak yang sah adalah
 * 1 sampai 11 Desember 2026. Setiap faktur punya satu item berpajak: DPP 10.000 dan PPN 1.100.
 */
trait BuildsTaxInvoiceFixtures {
    protected const TAX_TODAY        = '2026-12-11';
    protected const TAX_INVOICE_DAY  = '2026-12-01';
    protected const TAX_INVOICE_DATE = '2026-12-01 08:00:00';

    protected function setUpTaxInvoices(): void {
        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class]);
        $this->travelTo(CarbonImmutable::parse(self::TAX_TODAY . ' 09:00:00', 'UTC'));
    }

    /**
     * Faktur penjualan pasca-persetujuan (UNPAID) yang sudah pernah diajukan (`submitted_at` terisi), satu item berpajak.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function taxSalesInvoice(array $attributes = [], float $dpp = 10000, float $ppn = 1100): SalesInvoice {
        $invoice = SalesInvoice::create([
            'code'      => 'SI-' . Str::upper(Str::random(8)),
            'date'      => self::TAX_INVOICE_DATE,
            'amount'    => $dpp + $ppn,
            'status'    => [FormStatus::UNPAID],
            'branch_id' => $this->branch->id,
            ...$attributes,
        ]);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['submitted_at' => '2026-12-01 09:00:00']);
        $this->taxSalesItem($invoice, $dpp, $ppn);

        return $invoice->fresh();
    }

    protected function taxSalesItem(SalesInvoice $invoice, float $dpp, float $ppn): void {
        $item = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'quantity' => 1, 'price' => $dpp]);
        DB::table('sales_invoice_items')->where('id', $item->id)->update(['tax_rate' => 11, 'dpp_amount' => $dpp, 'tax_amount' => $ppn]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function taxPurchaseInvoice(array $attributes = [], float $dpp = 10000, float $ppn = 1100): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'code'      => 'PI-' . Str::upper(Str::random(8)),
            'date'      => self::TAX_INVOICE_DATE,
            'amount'    => $dpp + $ppn,
            'status'    => [FormStatus::UNPAID],
            'branch_id' => $this->branch->id,
            ...$attributes,
        ]);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['submitted_at' => '2026-12-01 09:00:00']);
        DB::table('purchase_invoice_items')->insert([
            'id'         => (string) Str::ulid(), 'purchase_invoice_id' => $invoice->id, 'item_id' => ItemVariant::factory()->create()->id,
            'quantity'   => 1, 'rate' => $dpp, 'tax_rate' => 11, 'dpp_amount' => $dpp, 'tax_amount' => $ppn, 'amount' => $dpp + $ppn,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $invoice->fresh();
    }

    /**
     * Sesi izin untuk `$model` dan permintaan HTTP sebagai `$user` (bawaan pengguna uji). Pengendali dan penjaga cabang
     * disimpan di rute, jadi dibersihkan setiap kali supaya satu tes dapat memakai beberapa sesi izin.
     *
     * @param  class-string  $model
     * @param  list<string>  $permissions
     */
    protected function taxHttp(string $model, array $permissions, bool $onlyCreator = false, ?User $user = null, ?string $currentBranch = null): static {
        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this
            ->withCredentials()
            ->withSession([
                'permissions'         => [$model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => array_fill_keys($permissions, true)]]]],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => $currentBranch,
            ])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user ?? $this->user);
    }

    /**
     * Pengguna berbatas satu cabang (bukan cabang utama) dan cabang itu; `$this->branch` menjadi cabang lain.
     *
     * @return array{0: User, 1: Branch, 2: Branch} pengguna, cabang miliknya, cabang lain
     */
    protected function limitedTaxUser(): array {
        $own   = Branch::create(['name' => 'Cabang Sendiri', 'code' => 'CS']);
        $other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $this->branch->update(['is_main_branch' => false]);

        $limited = User::factory()->create();
        $limited->branches()->attach($own->id);
        $limited->forceFill(['default_branch_id' => $own->id])->save();
        BranchScopeCache::forget();

        return [$limited, $own, $other];
    }

    /**
     * Jurnal faktur penjualan (dua baris seimbang) lewat `JournalService`, dasar pembuktian bahwa jurnal tidak berubah.
     */
    protected function postTaxInvoiceJournal(SalesInvoice $invoice): Journal {
        $receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $revenue    = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');

        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse(self::TAX_INVOICE_DATE, 'UTC'),
            [
                new JournalLineDraft($receivable->id, 11100, 0, againstAccountId: $revenue->id),
                new JournalLineDraft($revenue->id, 0, 11100, againstAccountId: $receivable->id),
            ],
            $invoice,
            branchId: $this->branch->id,
        ));
    }

    /**
     * @return array<string, string> sidik jari isi tabel jurnal, buku besar, dan saldo akun
     */
    protected function ledgerFingerprint(): array {
        $fingerprint = [];
        foreach (['journals', 'general_ledgers', 'account_balances'] as $table) {
            $fingerprint[$table] = md5(DB::table($table)->orderBy('id')->get()->toJson());
        }

        return $fingerprint;
    }

    /**
     * @return array<string, mixed> kolom Faktur Pajak tersimpan pada faktur (mentah dari tabel)
     */
    protected function taxColumns(string $table, string $id): array {
        return (array) DB::table($table)->where('id', $id)->first([
            'tax_invoice_transaction_code', 'tax_invoice_serial_number', 'tax_invoice_date',
            'tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_ppnbm_amount',
        ]);
    }

    /**
     * Kolom Faktur Pajak kosong: kode, nomor, dan tanggal null; nilai uang 0 (kolomnya tidak boleh null).
     */
    protected function assertTaxColumnsEmpty(string $table, string $id): void {
        $columns = $this->taxColumns($table, $id);
        foreach (['tax_invoice_transaction_code', 'tax_invoice_serial_number', 'tax_invoice_date'] as $column) {
            $this->assertNull($columns[$column], "Kolom {$column} harus kosong.");
        }
        foreach (['tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_ppnbm_amount'] as $column) {
            $this->assertEqualsWithDelta(0, $columns[$column], 0.001, "Kolom {$column} harus 0.");
        }
    }

    /**
     * Catat Faktur Pajak aktif langsung ke tabel (tanpa service), untuk faktur yang tidak dapat dijangkau pengguna uji.
     */
    protected function seedActiveTaxInvoice(SalesInvoice $invoice, string $serial): void {
        DB::table('sales_invoice_tax_invoices')->insert([
            'id'               => (string) Str::ulid(), 'sales_invoice_id' => $invoice->id, 'serial_number' => $serial, 'transaction_code' => '01',
            'tax_invoice_date' => '2026-12-05', 'kind' => 'normal', 'status' => 'active', 'dpp_amount' => 10000, 'ppn_amount' => 1100,
            'recorded_at'      => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['tax_invoice_serial_number' => $serial, 'tax_invoice_transaction_code' => '01']);
    }
}
