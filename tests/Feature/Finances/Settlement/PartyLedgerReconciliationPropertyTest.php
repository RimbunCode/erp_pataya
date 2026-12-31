<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.4 (Requirement 4.1-4.4; keputusan pemilik produk 2 Desember 2026, K6, K7, K9): properti P-5
 * berseed. Pada dataset campuran, setiap baris akun kontrol jatuh tepat ke satu wadah, sehingga
 *
 *     Σ saldo semua pihak + saldo "tanpa pihak" = saldo GL akun kontrol  (pada tanggal `asOf` yang sama)
 *
 * dan, lebih ketat, saldo tiap pihak sama dengan jumlah baris dokumen milik pihak itu, dihitung bebas dari service dan
 * dari kolom `partyable_*` (lewat peta dokumen -> pihak yang dicatat tes saat membuat dokumen).
 *
 * Dataset (per seed) memuat:
 * - data "legacy": jurnal tanpa pihak untuk Sales Invoice, Purchase Invoice, dan Payment Entry (receive dan pay), jurnal
 *   manual pada akun kontrol, dokumen tanpa pelanggan/pemasok, akun piutang kedua yang hanya dikenal lewat kolom akun
 *   dokumen, sebagian dibalik lewat `JournalReversalService`;
 * - data baru lewat Posting Engine: Sales Invoice, Purchase Invoice, retur keduanya, Payment Entry receive dan pay (sebagian
 *   tanpa pihak, sebagian dibatalkan sehingga barisnya soft-deleted), sebagian dibalik.
 * Invarian diperiksa pada beberapa `asOf` pada tiga tahap: hanya legacy, campuran sebelum backfill, dan sesudah backfill
 * (juga sesudah dry-run dan jalan ulang). Seed tetap; rencana tiap seed dibangkitkan lebih dulu dari `mt_rand` sebelum
 * fixture mana pun dibuat, dan seed dipulihkan di `tearDown` (pola P-12 di `PostingServiceTest`).
 */
class PartyLedgerReconciliationPropertyTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const SEEDS = [11, 23, 37, 41, 59];

    private Account $receivable;
    private Account $receivableSecond;
    private Account $payable;
    private Account $sales;
    private Account $expenseHead;
    private Account $cash;
    private PurchaseOrder $purchaseOrder;

    /** @var list<string> id akun yang pasti akun kontrol menurut dataset ini (akun piutang kedua menyusul saat dipakai dokumen) */
    private array $controlIds = [];

    /** @var array<string, array{type: string, id: string}> semua pihak yang pernah dibuat, kunci `type|id` */
    private array $parties = [];

    /** @var array<string, string|null> dokumen yang barisnya sudah/harus berpihak: `type|id` => kunci pihak */
    private array $attributed = [];

    /** @var array<string, string|null> dokumen legacy yang menunggu backfill: `type|id` => kunci pihak (null = tak teratribusi) */
    private array $pendingLegacy = [];

    /** @var list<array{0: SalesInvoice, 1: string|null}> Sales Invoice baru yang belum diretur */
    private array $returnableSales = [];

    /** @var list<array{0: PurchaseInvoice, 1: string|null}> Purchase Invoice baru yang belum diretur */
    private array $returnablePurchases = [];

    /** @var array<string, int> penghitung agar tes tidak lolos tanpa sampel */
    private array $counters = ['reversals' => 0, 'cancelled_payments' => 0, 'returns' => 0, 'engine_documents' => 0, 'legacy_documents' => 0, 'trashed_legacy' => 0, 'filled' => 0, 'soft_deleted_filled' => 0];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        // Hari perusahaan = UTC agar jam pada data uji sama dengan hari kalendernya.
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->receivable       = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->receivableSecond = $this->makeAccount('1210', 'Piutang Usaha Cabang', 'asset', 'debit', 'receivable');
        $this->payable          = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->sales            = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expenseHead      = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->cash             = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $stock                  = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $srnb                   = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');

        $this->enableEnginePosting([
            'receivable'                    => $this->receivable,
            'revenue'                       => $this->sales,
            'expense'                       => $this->expenseHead,
            'payable'                       => $this->payable,
            'stock'                         => $stock,
            'stock_received_but_not_billed' => $srnb,
        ]);

        // `onApproved` Purchase Invoice selalu men-dispatch event PO (PO non-null).
        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-P5-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));

        $this->controlIds = [$this->receivable->id, $this->payable->id];
    }

    protected function tearDown(): void {
        mt_srand();

        parent::tearDown();
    }

    // ------------------------------------------------------------------ rencana (hanya mt_rand)

    /**
     * Rencana satu seed. Hanya memakai `mt_rand`, sebelum fixture apa pun menyentuh generator acak (factory memakai faker),
     * sehingga urutan operasi sama persis pada setiap jalan.
     *
     * `trash` pada data legacy meniru pembatalan lama: `void` = jurnal berstatus `voided` dan barisnya di-soft-delete,
     * `rows` = hanya baris yang di-soft-delete (jurnal tetap `posted`). Baris seperti itu tidak ikut saldo mana pun, tetapi
     * tetap harus diisi backfill (K8).
     *
     * @return array{legacy: list<array<string, mixed>>, new: list<array<string, mixed>>, as_of_days: list<int>}
     */
    private function plan(int $seed): array {
        mt_srand($seed);

        $legacy = [];
        for ($i = 0, $count = mt_rand(7, 10); $i < $count; $i++) {
            $legacy[] = [
                'kind'           => ['si', 'pi', 'pe_receive', 'pe_pay', 'jv_receivable', 'jv_payable'][mt_rand(0, 5)],
                'party'          => mt_rand(0, 5) === 0 ? null : mt_rand(0, 5),
                'amount'         => mt_rand(100, 900_000) / 100,
                'flip'           => mt_rand(0, 4) === 0,
                'day'            => mt_rand(1, 60),
                'second_account' => mt_rand(0, 3) === 0,
                'reverse_after'  => mt_rand(0, 4) === 0 ? mt_rand(1, 20) : null,
                'trash'          => ['none', 'none', 'none', 'void', 'rows'][mt_rand(0, 4)],
            ];
        }

        $new = [];
        for ($i = 0, $count = mt_rand(9, 12); $i < $count; $i++) {
            $new[] = [
                'kind'          => ['si', 'pi', 'pe_receive', 'pe_pay', 'si_return', 'pi_return'][mt_rand(0, 5)],
                'party'         => mt_rand(0, 6) === 0 ? null : mt_rand(0, 5),
                'quantity'      => mt_rand(2, 5),
                'price'         => mt_rand(100, 9999),
                'portion'       => mt_rand(30, 100),
                'day'           => mt_rand(1, 60),
                'reverse_after' => mt_rand(0, 5) === 0 ? mt_rand(1, 20) : null,
                'cancel'        => mt_rand(0, 3) === 0,
            ];
        }

        return ['legacy' => $legacy, 'new' => $new, 'as_of_days' => [mt_rand(1, 75), mt_rand(1, 75)]];
    }

    private function dayAt(int $offset): CarbonImmutable {
        return CarbonImmutable::parse('2026-09-30 10:00:00', 'UTC')->addDays($offset);
    }

    // ------------------------------------------------------------------ pihak dan dokumen

    /**
     * @return array{customers: list<string>, suppliers: list<string>}
     */
    private function createParties(): array {
        $pool = ['customers' => [], 'suppliers' => []];

        for ($i = 0; $i < 3; $i++) {
            $id                                         = $this->makeCustomerId();
            $pool['customers'][]                        = $id;
            $this->parties[Customer::class . '|' . $id] = ['type' => Customer::class, 'id' => $id];
        }
        for ($i = 0; $i < 2; $i++) {
            $id                                         = $this->makeSupplierId();
            $pool['suppliers'][]                        = $id;
            $this->parties[Supplier::class . '|' . $id] = ['type' => Supplier::class, 'id' => $id];
        }

        return $pool;
    }

    /**
     * @param  array{customers: list<string>, suppliers: list<string>}  $pool
     * @return array{type: string, id: string}|null
     */
    private function pickParty(array $pool, bool $customer, ?int $index): ?array {
        if ($index === null) {
            return null;
        }

        $ids = $customer ? $pool['customers'] : $pool['suppliers'];

        return ['type' => $customer ? Customer::class : Supplier::class, 'id' => $ids[$index % \count($ids)]];
    }

    /**
     * @param  array{type: string, id: string}|null  $party
     */
    private function partyKey(?array $party): ?string {
        return $party === null ? null : $party['type'] . '|' . $party['id'];
    }

    private function docKey(Model $document): string {
        return $document->getMorphClass() . '|' . $document->getKey();
    }

    private function useControlAccount(Account $account): void {
        if (! \in_array($account->id, $this->controlIds, true)) {
            $this->controlIds[] = $account->id;
        }
    }

    // ------------------------------------------------------------------ data legacy

    /**
     * Jurnal dua baris tanpa pihak (data sebelum Fase 4): akun kontrol bertanda (`$signedAmount` > 0 = debit) dan lawannya.
     */
    private function postLegacy(?Model $source, Account $control, float $signedAmount, Account $counter, CarbonImmutable $date): Journal {
        $amount = abs($signedAmount);

        return app(JournalService::class)->post(new JournalDraft(
            $date,
            [
                new JournalLineDraft($control->id, debit: $signedAmount > 0 ? $amount : 0, credit: $signedAmount < 0 ? $amount : 0, againstAccountId: $counter->id),
                new JournalLineDraft($counter->id, debit: $signedAmount < 0 ? $amount : 0, credit: $signedAmount > 0 ? $amount : 0, againstAccountId: $control->id),
            ],
            source: $source,
            branchId: $this->branch->id,
        ));
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array{customers: list<string>, suppliers: list<string>}  $pool
     */
    private function runLegacy(array $op, array $pool): void {
        $date   = $this->dayAt($op['day']);
        $amount = (float) $op['amount'] * ($op['flip'] ? -1 : 1);
        $kind   = $op['kind'];

        if (str_starts_with($kind, 'jv_')) {
            // Journal Voucher manual: jurnal itu sendiri sebagai sumber, tidak pernah berpihak.
            $account = $kind === 'jv_receivable' ? $this->receivable : $this->payable;
            $journal = $this->postLegacy(null, $account, $kind === 'jv_receivable' ? $amount : -$amount, $this->sales, $date);
            $this->finishLegacy($journal, $op);

            return;
        }

        $isCustomer = \in_array($kind, ['si', 'pe_receive'], true);
        $party      = $this->pickParty($pool, $isCustomer, $op['party']);

        switch ($kind) {
            case 'si':
                $account = $op['second_account'] ? $this->receivableSecond : $this->receivable;
                $this->useControlAccount($account);
                $document = $this->makeUnpaidSalesInvoice(1000);
                DB::table('sales_invoices')->where('id', $document->id)->update(['customer_id' => $party['id'] ?? null, 'debit_account_id' => $account->id]);
                $journal = $this->postLegacy($document->refresh(), $account, $amount, $this->sales, $date);
                break;
            case 'pi':
                $document = $this->makeUnpaidPurchaseInvoice(1000);
                DB::table('purchase_invoices')->where('id', $document->id)->update(['supplier_id' => $party['id'] ?? null, 'credit_account_id' => $this->payable->id]);
                $journal = $this->postLegacy($document->refresh(), $this->payable, -$amount, $this->cash, $date);
                break;
            case 'pe_receive':
                $document = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1000), 400, $this->receivable, $this->cash, $this->partyExtra($party, $date));
                $journal  = $this->postLegacy($document, $this->receivable, -$amount, $this->cash, $date);
                break;
            default: // pe_pay
                $document = $this->makePaymentEntry($this->makeUnpaidPurchaseInvoice(1000), 400, $this->cash, $this->payable, $this->partyExtra($party, $date));
                $journal  = $this->postLegacy($document, $this->payable, $amount, $this->cash, $date);
        }

        $this->pendingLegacy[$this->docKey($document)] = $this->partyKey($party);
        $this->counters['legacy_documents']++;
        $this->finishLegacy($journal, $op);
    }

    /**
     * @param  array{type: string, id: string}|null  $party
     * @return array<string, mixed>
     */
    private function partyExtra(?array $party, CarbonImmutable $date): array {
        return $party === null
            ? ['partyable_type' => null, 'partyable_id' => null, 'date' => $date]
            : ['partyable_type' => $party['type'], 'partyable_id' => $party['id'], 'date' => $date];
    }

    /**
     * Tahap akhir satu dokumen legacy: dibatalkan cara lama (soft-delete), atau dibalik, atau dibiarkan.
     *
     * @param  array<string, mixed>  $op
     */
    private function finishLegacy(Journal $journal, array $op): void {
        if ($op['trash'] !== 'none') {
            DB::table('general_ledgers')->where('journal_id', $journal->id)->update(['deleted_at' => now()]);
            if ($op['trash'] === 'void') {
                DB::table('journals')->where('id', $journal->id)->update(['status' => 'voided']);
            }
            $this->counters['trashed_legacy']++;

            return;
        }

        if ($op['reverse_after'] === null) {
            return;
        }

        app(JournalReversalService::class)->reverse($journal, $this->dayAt($op['day'] + $op['reverse_after']), 'uji P-5');
        $this->counters['reversals']++;
    }

    /**
     * Penjualan tunai lama (keputusan 3 Desember 2026): akun debit Sales Invoice = KAS, dan form Payment Entry lama
     * menyalinnya ke kolom sisi pihak. Akun kas itu bukan akun kontrol; barisnya tidak ikut saldo pihak dan tidak pernah
     * diisi backfill. Dibuat di luar rencana `mt_rand` agar urutan data tiap seed tidak bergeser.
     *
     * @param  array{customers: list<string>, suppliers: list<string>}  $pool
     */
    private function runLegacyCashSale(array $pool): void {
        $party    = $this->pickParty($pool, true, 0);
        $date     = $this->dayAt(5);
        $cashSale = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $cashSale->id)->update(['customer_id' => $party['id'], 'debit_account_id' => $this->cash->id]);
        $this->postLegacy($cashSale->refresh(), $this->cash, 1000, $this->sales, $date);

        $payment = $this->makePaymentEntry($cashSale, 400, $this->cash, $this->cash, $this->partyExtra($party, $date));
        $this->postLegacy($payment, $this->cash, 400, $this->sales, $date);
    }

    // ------------------------------------------------------------------ data baru lewat Posting Engine

    /**
     * @param  array<string, mixed>  $op
     * @param  array{customers: list<string>, suppliers: list<string>}  $pool
     */
    private function runNew(array $op, array $pool): void {
        $date = $this->dayAt($op['day']);
        $this->travelTo($date);

        $kind = $op['kind'];
        if ($kind === 'si_return' && $this->returnableSales === []) {
            $kind = 'si';
        }
        if ($kind === 'pi_return' && $this->returnablePurchases === []) {
            $kind = 'pi';
        }

        switch ($kind) {
            case 'si':
                $party    = $this->pickParty($pool, true, $op['party']);
                $document = $this->salesInvoice($party, quantity: $op['quantity'], price: $op['price']);
                app(SalesInvoiceService::class)->onApproved($document);
                $this->returnableSales[] = [$document, $party['id'] ?? null];
                break;
            case 'si_return':
                [$original, $customerId] = array_shift($this->returnableSales);
                $party                   = $customerId === null ? null : ['type' => Customer::class, 'id' => $customerId];
                // Retur tidak boleh lebih mahal dari faktur asal.
                $document = $this->salesInvoice($party, quantity: 1, price: min($op['price'], (int) $original->items()->first()->price), returnOf: $original);
                app(SalesInvoiceService::class)->onApproved($document);
                $this->counters['returns']++;
                break;
            case 'pi':
                $party    = $this->pickParty($pool, false, $op['party']);
                $document = $this->purchaseInvoice($party, quantity: $op['quantity'], rate: $op['price']);
                app(PurchaseInvoiceService::class)->onApproved($document);
                $this->returnablePurchases[] = [$document, $party['id'] ?? null];
                break;
            case 'pi_return':
                [$original, $supplierId] = array_shift($this->returnablePurchases);
                $party                   = $supplierId === null ? null : ['type' => Supplier::class, 'id' => $supplierId];
                $document                = $this->purchaseInvoice($party, quantity: 1, rate: min($op['price'], (int) $original->items()->first()->rate), returnOf: $original);
                app(PurchaseInvoiceService::class)->onApproved($document);
                $this->counters['returns']++;
                break;
            case 'pe_receive':
                $party    = $this->pickParty($pool, true, $op['party']);
                $invoice  = $this->makeUnpaidSalesInvoice(10_000);
                $document = $this->makePaymentEntry($invoice, round(10_000 * $op['portion'] / 100, 2), $this->receivable, $this->cash, $this->partyExtra($party, $date));
                app(PaymentEntryService::class)->onApproved($document->fresh());
                break;
            default: // pe_pay
                $party    = $this->pickParty($pool, false, $op['party']);
                $invoice  = $this->makeUnpaidPurchaseInvoice(10_000);
                $document = $this->makePaymentEntry($invoice, round(10_000 * $op['portion'] / 100, 2), $this->cash, $this->payable, $this->partyExtra($party, $date));
                app(PaymentEntryService::class)->onApproved($document->fresh());
        }

        $this->attributed[$this->docKey($document)] = $this->partyKey($party);
        $this->counters['engine_documents']++;

        $cancelled = false;
        if ($document instanceof PaymentEntry && $op['cancel']) {
            // Pembatalan: baris GL pembayaran di-soft-delete (F-04); tidak ikut saldo, tetapi tetap diisi backfill.
            app(PaymentEntryService::class)->cancel($document->fresh());
            $this->counters['cancelled_payments']++;
            $cancelled = true;
        }

        if ($op['reverse_after'] !== null && ! $cancelled) {
            $journal = Journal::query()->where('source_type', $document->getMorphClass())->where('source_id', $document->getKey())->firstOrFail();
            app(JournalReversalService::class)->reverse($journal, $this->dayAt($op['day'] + $op['reverse_after']), 'uji P-5');
            $this->counters['reversals']++;
        }

        $this->travelBack();
    }

    /**
     * @param  array{type: string, id: string}|null  $party
     */
    private function salesInvoice(?array $party, int $quantity, int $price, ?SalesInvoice $returnOf = null): SalesInvoice {
        $attributes = $party === null ? [] : ['customer_id' => $party['id']];
        $items      = ['quantity' => $quantity, 'price' => $price];

        if ($returnOf !== null) {
            $attributes['return_against_id'] = $returnOf->id;
            $items['return_against_item_id'] = $returnOf->items()->first()->id;
        }

        return $this->makeSalesInvoice($this->receivable, $this->sales, $attributes, $items);
    }

    /**
     * @param  array{type: string, id: string}|null  $party
     */
    private function purchaseInvoice(?array $party, int $quantity, int $rate, ?PurchaseInvoice $returnOf = null): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now()->subDays(3),
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
            ...($party === null ? [] : ['supplier_id' => $party['id']]),
            ...($returnOf === null ? [] : ['return_against_id' => $returnOf->id]),
        ]);

        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => ItemVariant::factory()->create()->id,
            'quantity'            => $quantity,
            'rate'                => $rate,
            'tax_rate'            => 10,
            ...($returnOf === null ? [] : ['return_against_item_id' => $returnOf->items()->first()->id]),
        ]);

        return $invoice->fresh();
    }

    // ------------------------------------------------------------------ definisi saldo bebas dari service

    private function endExclusive(string $asOf): string {
        return CarbonImmutable::parse($asOf, 'UTC')->addDay()->startOfDay()->format('Y-m-d H:i:s');
    }

    private function dec(mixed $value): BigDecimal {
        return BigDecimal::of(number_format((float) $value, 4, '.', ''));
    }

    /**
     * Baris akun kontrol menurut definisi K7, ditulis ulang di sini (bukan dipanggil dari service): baris aktif, jurnal
     * `posted`/`reversed`, `transaction_date` sebelum awal hari berikutnya, tanpa scope data contoh.
     *
     * @return Collection<int, object{referenceable_type: string, referenceable_id: string, debit: mixed, credit: mixed}>
     */
    private function controlRows(string $asOf): Collection {
        return DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('gl.account_id', $this->controlIds)
            ->where('gl.transaction_date', '<', $this->endExclusive($asOf))
            ->get(['gl.referenceable_type', 'gl.referenceable_id', 'gl.debit', 'gl.credit']);
    }

    /**
     * Saldo yang diharapkan per wadah, dari peta dokumen -> pihak: kunci pihak, atau '' untuk "tanpa pihak".
     *
     * @return array<string, BigDecimal>
     */
    private function expectedBuckets(string $asOf): array {
        $buckets = ['' => BigDecimal::zero()];

        foreach ($this->controlRows($asOf) as $row) {
            $key    = $row->referenceable_type . '|' . $row->referenceable_id;
            $bucket = $this->attributed[$key] ?? '';

            $buckets[$bucket] = ($buckets[$bucket] ?? BigDecimal::zero())->plus($this->dec($row->debit))->minus($this->dec($row->credit));
        }

        return $buckets;
    }

    /**
     * @return list<string>
     */
    private function asOfDates(array $plan): array {
        return array_values(array_unique([
            '2026-09-30',
            '2026-10-15',
            '2026-10-31',
            '2026-11-20',
            '2026-12-31',
            $this->dayAt($plan['as_of_days'][0])->toDateString(),
            $this->dayAt($plan['as_of_days'][1])->toDateString(),
        ]));
    }

    /**
     * P-5 dan atribusi per pihak pada semua `asOf`.
     *
     * @param  list<string>  $asOfDates
     */
    private function assertPartition(string $label, array $asOfDates): void {
        $this->assertEqualsCanonicalizing($this->controlIds, app()->make(ControlAccountSet::class)->ids(), "{$label}: himpunan akun kontrol");

        foreach ($asOfDates as $asOf) {
            $service  = app()->make(PartyLedgerService::class);
            $expected = $this->expectedBuckets($asOf);
            $glTotal  = BigDecimal::zero();
            foreach ($this->controlRows($asOf) as $row) {
                $glTotal = $glTotal->plus($this->dec($row->debit))->minus($this->dec($row->credit));
            }

            $unassigned = $service->balanceUnassigned($asOf);
            $sum        = BigDecimal::of($unassigned);
            $this->assertSame((string) ($expected['']->toScale(4)), $unassigned, "{$label} @ {$asOf}: saldo tanpa pihak");

            foreach ($this->parties as $key => $party) {
                $balance = $service->balance($party, $asOf);
                $sum     = $sum->plus($balance);
                $this->assertSame((string) (($expected[$key] ?? BigDecimal::zero())->toScale(4)), $balance, "{$label} @ {$asOf}: saldo pihak {$key}");
            }

            $this->assertSame((string) $glTotal->toScale(4), (string) $sum->toScale(4), "{$label} @ {$asOf}: P-5, Σ saldo pihak + tanpa pihak = saldo GL akun kontrol");
        }
    }

    /**
     * Foto kolom baris GL yang tidak boleh berubah oleh backfill (semua kecuali pihak dan updated_at).
     *
     * @return array<string, array<string, mixed>>
     */
    private function immutableSnapshot(): array {
        return DB::table('general_ledgers')->get()->map(function (object $row): array {
            $values = (array) $row;
            unset($values['partyable_type'], $values['partyable_id'], $values['updated_at']);

            return $values;
        })->keyBy('id')->all();
    }

    // ------------------------------------------------------------------ tes

    public function test_party_balances_partition_the_control_account_gl_on_seeded_mixed_datasets_p5(): void {
        $backfill = fn (bool $dryRun = false) => app(PartyLineBackfillService::class)->run($dryRun);

        foreach (self::SEEDS as $seed) {
            $plan  = $this->plan($seed);
            $pool  = $this->createParties();
            $asOfs = $this->asOfDates($plan);

            // Tahap 1: hanya data legacy (semua baris tanpa pihak): seluruh saldo ada di "tanpa pihak".
            foreach ($plan['legacy'] as $op) {
                $this->runLegacy($op, $pool);
            }
            $this->runLegacyCashSale($pool);
            $this->assertPartition("seed {$seed}, legacy", $asOfs);

            // Tahap 2: dataset campuran. Dokumen baru sudah berpihak, dokumen legacy masih menunggu backfill.
            foreach ($plan['new'] as $op) {
                $this->runNew($op, $pool);
            }
            $this->assertPartition("seed {$seed}, campuran sebelum backfill", $asOfs);

            // Tahap 3: dry-run tidak menulis apa pun; jalan nyata mengisi tepat baris yang dapat diatribusikan.
            $rowsBefore = DB::table('general_ledgers')->orderBy('id')->get()->all();
            $dry        = $backfill(true);
            $this->assertEquals($rowsBefore, DB::table('general_ledgers')->orderBy('id')->get()->all(), "seed {$seed}: dry-run tidak boleh menulis");
            $this->assertPartition("seed {$seed}, sesudah dry-run", $asOfs);

            $unassignedRows = DB::table('general_ledgers')->whereIn('account_id', $this->controlIds)->whereNull('partyable_type')->whereNull('partyable_id')->get(['referenceable_type', 'referenceable_id', 'deleted_at']);
            $fillable       = $unassignedRows->filter(fn (object $row) => ($this->pendingLegacy[$row->referenceable_type . '|' . $row->referenceable_id] ?? null) !== null);

            $immutableBefore = $this->immutableSnapshot();
            $real            = $backfill();

            $this->assertSame($fillable->count(), $real['filled'], "seed {$seed}: jumlah baris yang diisi");
            $this->assertSame($fillable->whereNotNull('deleted_at')->count(), $real['soft_deleted_filled'], "seed {$seed}: baris soft-deleted yang diisi");
            $this->assertSame($unassignedRows->count() - $fillable->count(), $real['unattributed_total'], "seed {$seed}: baris tak teratribusi");
            $this->assertSame($dry['filled'], $real['filled'], "seed {$seed}: dry-run melaporkan jumlah yang sama");
            $this->assertSame($dry['unattributed'], $real['unattributed'], "seed {$seed}: dry-run melaporkan tak teratribusi yang sama");
            $this->assertSame($immutableBefore, $this->immutableSnapshot(), "seed {$seed}: debit/credit dan kolom lain tidak berubah");
            $this->counters['filled'] += $real['filled'];
            $this->counters['soft_deleted_filled'] += $real['soft_deleted_filled'];

            foreach ($this->pendingLegacy as $key => $partyKey) {
                if ($partyKey !== null) {
                    $this->attributed[$key] = $partyKey;
                }
            }
            $this->pendingLegacy = [];

            $this->assertPartition("seed {$seed}, sesudah backfill", $asOfs);

            // Idempoten: jalan ulang tidak mengubah apa pun, dan tidak ada pihak pada baris non-kontrol.
            $rowsAfter = DB::table('general_ledgers')->orderBy('id')->get()->all();
            $again     = $backfill();
            $this->assertSame(0, $again['filled'], "seed {$seed}: jalan ulang idempoten");
            $this->assertEquals($rowsAfter, DB::table('general_ledgers')->orderBy('id')->get()->all());
            $this->assertSame(0, DB::table('general_ledgers')->whereNotIn('account_id', $this->controlIds)->whereNotNull('partyable_type')->count(), "seed {$seed}: baris non-kontrol tidak boleh berpihak");
        }

        // Sampel tidak kosong: tiap jenis kasus benar-benar terjadi pada seed tetap (jaga dari lolos tanpa data).
        $this->assertGreaterThan(20, $this->counters['engine_documents']);
        $this->assertGreaterThan(20, $this->counters['legacy_documents']);
        $this->assertGreaterThan(0, $this->counters['reversals'], 'ada jurnal yang dibalik');
        $this->assertGreaterThan(0, $this->counters['returns'], 'ada retur');
        $this->assertGreaterThan(0, $this->counters['cancelled_payments'], 'ada Payment Entry dibatalkan');
        $this->assertGreaterThan(0, $this->counters['filled'], 'backfill mengisi baris');
        $this->assertGreaterThan(0, $this->counters['trashed_legacy'], 'ada dokumen legacy yang dibatalkan cara lama');
        $this->assertGreaterThan(0, $this->counters['soft_deleted_filled'], 'backfill mengisi baris legacy yang soft-deleted');
        $this->assertGreaterThan(0, GeneralLedger::onlyTrashed()->whereIn('account_id', $this->controlIds)->count(), 'ada baris akun kontrol soft-deleted');
        $this->assertGreaterThan(0, Journal::query()->whereNotNull('reverses_journal_id')->count(), 'ada jurnal pembalik');
        $this->assertContains($this->receivableSecond->id, app()->make(ControlAccountSet::class)->ids(), 'akun piutang kedua dikenal lewat kolom akun dokumen');
        $this->assertNotContains($this->cash->id, app()->make(ControlAccountSet::class)->ids(), 'akun kas pada kolom akun dokumen bukan akun kontrol');
        $this->assertSame(0, DB::table('general_ledgers')->where('account_id', $this->cash->id)->whereNotNull('partyable_type')->count(), 'baris kas tidak pernah berpihak');

        $service = app()->make(PartyLedgerService::class);
        $nonZero = collect($this->parties)->filter(fn (array $party) => $service->balance($party, '2026-12-31') !== '0.0000')->count();
        $this->assertGreaterThan(4, $nonZero, 'beberapa pihak punya saldo');
        $this->assertNotSame('0.0000', $service->balanceUnassigned('2026-12-31'), 'ada saldo tanpa pihak (JV manual, dokumen tanpa pihak)');
    }
}
