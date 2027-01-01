<?php

namespace App\Services\Finances;

use App\Contracts\SubmitableService;
use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Events\Core\AuditableModelSaved;
use App\Events\Core\DocumentSubmitted;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Purchase\Invoice\PurchaseInvoiceReturnStatusChanged;
use App\Events\Purchase\Invoice\PurchaseOrderItemBillingChanged;
use App\Events\Purchase\Order\PurchaseOrderBillStatusRecalculationRequested;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\ModelConnection;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Purchase\Supplier;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\Setting\CurrencyMatcher;
use App\Services\Core\Setting\RateChangeComparator;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Accounting\WithholdingRoleGuard;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Returns\ReturnedQuantityRestorer;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use App\Services\Finances\Tax\InvoiceItemTaxCalculator;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Finances\Tax\ReturnTaxResidual;
use App\Services\Finances\Tax\TaxPeriodLockService;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class PurchaseInvoiceService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data, ?PurchaseInvoice $existing = null) {
        // `tax_breakdown` hanya ditulis `onApproved()` dan immutable sesudahnya (Requirement 5.3).
        unset($data['tax_breakdown']);

        $data['purchase_order_id'] = $data['purchase_order']['id'] ?? null;
        $data['supplier_id']       = $data['supplier']['id'];
        $data['supplier_name']     = Supplier::find($data['supplier']['id'])?->name;

        // Akun tidak diterima dari input (Q-P2-23, 2026-11-22): engine yang menentukan akun, kolom dokumen dikosongkan
        // pada create dan update draft sampai engine mencatatnya (Task 12.1).
        $data['credit_account_id']       = null;
        $data['expanse_head_account_id'] = null;
        $data['return_against_id']       = $data['return_against']['id'] ?? null;

        $defaultCurrency            = app(SettingsService::class)->get(CoreSetting::class)->default_currency_id;
        $data['currency_code']      = $data['currency']['code'] ?? $defaultCurrency;
        $data['base_currency_code'] = $defaultCurrency;

        // Kurs dan jejak kurs dari FxEngine (tipe `transaction`, tanggal dokumen; Finance Fase 4, Requirement 3.2/3.5).
        // Selalu menimpa kolom jejak dari input; mata uang dasar: kurs 1 dan jejak null.
        $data = [...$data, ...app(DocumentExchangeRateResolver::class)->resolve($data['currency_code'], $data['date'] ?? null, $data['exchange_rate'] ?? null)];

        // Alasan hanya disimpan bila kursnya memang diketik berbeda dari master; pelakunya ditentukan server dan nilai dari
        // input selalu ditimpa (U-10-2). Dinilai sesudah pihak, dokumen asal, dan faktur yang diretur terbentuk (N-1).
        $reason                                = trim((string) ($data['exchange_rate_override_reason'] ?? ''));
        $data['exchange_rate_override_reason'] = ($data['exchange_rate_source'] ?? null) === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT && $reason !== '' ? $reason : null;
        $data['exchange_rate_override_by_id']  = app(InvoiceRateOverride::class)->recordedActor($existing, PurchaseInvoice::class, $data);

        return $data;
    }

    /**
     * @param  array<string, TaxRuleVersion>  $taxRules  versi aturan berlaku pada tanggal dokumen per `tax_id` (`resolveTaxRules()`)
     */
    private function fillItemRelations(array $data, PurchaseInvoice $purchaseInvoice, array $units = [], array $taxRules = [], array $purchaseOrderItems = [], array $receiptItems = []) {
        $unit          = $units[$data['unit']['id']] ?? null;
        $primaryTaxId  = ItemTaxSelection::rowTaxIds($data)[0] ?? null;
        $taxRule       = $taxRules[$primaryTaxId ?? ''] ?? null;
        $poItemId      = $data['purchase_order_item']['id'] ?? null;
        $receiptItemId = $data['purchase_receipt_item']['id'] ?? null;

        // Tiga sumber baris (spec purchase-invoice-off-po-items): PO Item (normal),
        // baris receipt di luar PO, atau item bebas (`item.id`).
        $data['purchase_order_item_id']   = $poItemId;
        $data['purchase_receipt_item_id'] = $receiptItemId;
        $data['item_id']                  = $poItemId
            ? $purchaseOrderItems[$poItemId]->item_id
            : ($receiptItemId ? $receiptItems[$receiptItemId]->item_id : $data['item']['id']);
        $data['item_unit_id']      = $data['unit']['id'];
        $data['conversion_factor'] = $unit?->conversion_factor ?? 1;
        $data['exchange_rate']     = $purchaseInvoice->exchange_rate;
        // Pajak majemuk: kolom lama mencerminkan Pajak Utama (pajak pertama, `position` 0); semua pajak ditulis ke pivot
        // oleh `InvoiceItemTaxCalculator`.
        $data['tax_id'] = $primaryTaxId;
        // Tarif dan versinya dari aturan yang berlaku pada tanggal dokumen (Requirement 5.2); selalu ditimpa agar
        // `tax_rule_version_id` tidak dapat diisi dari request. Berlaku untuk ketiga sumber baris dan retur.
        $data['tax_rate']            = $taxRule !== null ? (float) $taxRule->rate : 0;
        $data['tax_rule_version_id'] = $taxRule?->getKey();
        // Akun baris dicatat engine saat approve (Task 12.1); create dan update draft mengosongkannya (Q-P2-24).
        $data['posted_account_id'] = null;
        // Nilai jurnal stok per baris hanya dicatat service saat approve, tidak pernah dari input klien.
        $data['stock_gl_value'] = null;
        // Angka hitung pajak ditulis `TaxEngine` (`applyItemTaxes()`), bukan request (Requirement 12.3): buang nilai
        // kiriman klien agar tidak dapat diisi lewat mass assignment.
        unset($data['dpp_amount'], $data['tax_amount'], $data['withholding_amount'], $data['amount']);

        return $data;
    }

    private function batchLoadPurchaseOrderItems(array $data): array {
        $ids = collect($data['items'])->pluck('purchase_order_item.id')->filter()->unique()->values();

        return PurchaseOrderItem::whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    private function batchLoadReceiptItems(array $data): array {
        $ids = collect($data['items'])->pluck('purchase_receipt_item.id')->filter()->unique()->values();

        return PurchaseReceiptItem::whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    private function batchLoadTaxes(array $data): array {
        $taxIds = collect($data['items'])->flatMap(fn (array $row): array => ItemTaxSelection::rowTaxIds($row))->unique()->values();

        return Tax::whereIn('id', $taxIds)->get()->keyBy('id')->all();
    }

    /**
     * Versi aturan pajak pada tanggal dokumen untuk setiap pajak di item (Requirement 3.4). Dipanggil sebelum
     * penulisan apa pun: aturan kombinasi pajak majemuk dijaga lebih dulu (kunci `items.{i}.taxes`, jaring pengaman
     * jalur non-HTTP), lalu pajak tanpa versi berlaku menggagalkan permintaan dengan pesan pada `items.{i}.taxes.{j}`.
     *
     * @return array<string, TaxRuleVersion>
     */
    private function resolveTaxRules(array $data): array {
        $taxes = $this->batchLoadTaxes($data);
        ItemTaxSelection::assertRows($data['items'], $taxes);

        return app(DocumentTaxRules::class)->resolveForRows($data['items'], $taxes, $data['date'] ?? null);
    }

    /**
     * Penjelasan pajak yang disimpan saat approve (Requirement 5.3); tidak mengubah angka dokumen.
     *
     * @param  Collection<int, PurchaseInvoiceItem>  $items
     * @return array<string, mixed>|null
     */
    private function buildTaxBreakdown(PurchaseInvoice $purchaseInvoice, Collection $items): ?array {
        // Kegagalan snapshot tidak boleh memblokir approve (Q-P3-6).
        return app(DocumentTaxSnapshot::class)->buildOrDescribeFailure(
            $items,
            app(FiscalPeriodService::class)->bookingDate($purchaseInvoice->date),
            DocumentTaxSnapshot::minorUnitFor($purchaseInvoice->currency_code),
            'purchase_invoice',
            (string) $purchaseInvoice->getKey(),
        );
    }

    /**
     * Alokasi diskon dokumen, lalu `dpp_amount`/`tax_amount`/`withholding_amount`/`amount` item dihitung `TaxEngine`
     * dari basis bersih dengan faktor DPP dan tarif versi aturan pada tanggal dokumen (Requirement 12.3-12.4).
     *
     * @param  Collection<int, PurchaseInvoiceItem>  $items  item yang sudah tersimpan dan di-refresh
     * @param  array<string, TaxRuleVersion>  $taxRules  `resolveTaxRules()`
     * @param  array<string, list<string>>  $itemTaxIds  id pajak terurut per kunci item (pajak majemuk)
     * @return float total dokumen: basis bersih + pajak penambah - pajak potong
     */
    private function applyItemTaxes(array $data, PurchaseInvoice $purchaseInvoice, Collection $items, array $taxRules, array $itemTaxIds = []): float {
        $lineRules = app(DocumentTaxRules::class)->lineParameters($taxRules, $this->batchLoadTaxes($data));
        DocumentDiscountCalculator::setAmountFromRate($purchaseInvoice, $items, $lineRules, $itemTaxIds);
        $discounts = DocumentDiscountCalculator::invoiceItemDiscounts($purchaseInvoice, $items, $lineRules, $itemTaxIds);
        $minorUnit = DocumentTaxSnapshot::minorUnitFor($purchaseInvoice->currency_code);
        $totals    = app(InvoiceItemTaxCalculator::class)->apply(
            $items,
            $discounts,
            app(FiscalPeriodService::class)->bookingDate($data['date'] ?? null),
            $minorUnit,
            true,
            $itemTaxIds,
        );
        if ($purchaseInvoice->return_against_id !== null) {
            $residual = ReturnTaxResidual::apply($items, 'purchaseInvoice', 'purchase_invoice_id', $minorUnit);
            $totals['tax'] += $residual['tax'];
            $totals['withholding'] += $residual['withholding'];
        }

        // Dibulatkan sama dengan jurnalnya, supaya sisa tagihan bisa dilunasi (CLS-8).
        return round($totals['net'] + $totals['tax'] - $totals['withholding'], $minorUnit);
    }

    private function fillPaymentScheduleRelations(array $data, PurchaseInvoice $purchaseInvoice) {
        $data['payment_amount']     = $purchaseInvoice->amount * ($data['invoice_portion'] / 100);
        $data['currency_code']      = $purchaseInvoice->currency_code;
        $data['base_currency_code'] = $purchaseInvoice->base_currency_code;
        $data['exchange_rate']      = $purchaseInvoice->exchange_rate;
        $data['for_internal']       = $purchaseInvoice->return_against_id === null ? false : true;
        $data['payment_method_id']  = $data['payment_method']['id'] ?? null;

        return $data;
    }

    public function create(array $data): Model {
        $taxRules = $this->resolveTaxRules($data);

        $data['code']    = FormatingSeries::generate(PurchaseInvoice::class, $data, true);
        $purchaseInvoice = PurchaseInvoice::create($this->fillRelations($data));

        $units              = $this->batchLoadUnits($data);
        $purchaseOrderItems = $this->batchLoadPurchaseOrderItems($data);
        $receiptItems       = $this->batchLoadReceiptItems($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item      = $this->fillItemRelations($item, $purchaseInvoice, $units, $taxRules, $purchaseOrderItems, $receiptItems);
            $itemModel = $purchaseInvoice->items()->create($item);
            // basic_amount generated column (quantity * rate) -- belum terisi di object
            // sampai di-refresh dari DB.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $purchaseInvoice->update([
            'amount' => $this->applyItemTaxes($data, $purchaseInvoice, $items, $taxRules, $itemTaxIds),
        ]);

        foreach ($data['payment_schedules'] ?? [] as $payment_schedule) {
            $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $purchaseInvoice);
            $purchaseInvoice->paymentSchedules()->create($payment_schedule);
        }

        PaymentTermAmounts::sync($purchaseInvoice);

        return $purchaseInvoice;
    }

    /**
     * Aksi atas dokumen cabang lain ditolak sebelum efek apa pun (P3); persetujuan tidak lewat controller dokumen, jadi
     * pemeriksaan ada di service.
     */
    private function assertBranch(Model $purchaseInvoice): void {
        app(FinanceBranchAccess::class)->assertCanActOn($purchaseInvoice, 'status', __('finances/purchaseInvoice.validation.branch_forbidden'));
    }

    /**
     * Keputusan pemilik produk 13 Desember 2026: faktur yang sudah diposting tidak boleh diubah atau diajukan ulang lewat
     * update/submit biasa; hanya draft yang boleh. Status dibaca ulang dengan kunci baris di dalam transaksi pemanggil, jadi
     * update atau submit yang mendahului dan sudah mengubah status tidak ditimpa. Kunci tidak menutup jendela singkat antara
     * commit submit dan perubahan status oleh alur approval (transaksi terpisah). Perubahan atas faktur terkirim hanya lewat amend.
     *
     * @param  string  $messageKey  `update_not_draft` atau `submit_not_draft`
     */
    private function assertDraft(Model $purchaseInvoice, string $messageKey = 'update_not_draft'): void {
        $locked = PurchaseInvoice::query()->withoutGlobalScopes()->whereKey($purchaseInvoice->getKey())->lockForUpdate()->first();
        if ($locked === null || ! in_array(FormStatus::DRAFT, (array) $locked->status, true)) {
            throw ValidationException::withMessages([
                'status' => __("finances/purchaseInvoice.errors.{$messageKey}"),
            ]);
        }
    }

    public function update(Model $purchaseInvoice, array $data): Model {
        $this->assertBranch($purchaseInvoice);
        $this->assertDraft($purchaseInvoice);
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang. Satu-satunya jalur yang boleh mengganti
        // cabang draft adalah hasil `DerivedDocumentBranch` dari dokumen referensi (keputusan pemilik produk 11 Desember 2026),
        // dinilai di sini oleh service sendiri; tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $derivedBranch = app(DerivedDocumentBranch::class)->forPurchaseInvoice($data);
        $taxRules      = $this->resolveTaxRules($data);

        $attributes = $this->fillRelations($data, $purchaseInvoice);
        if ($derivedBranch !== null) {
            $attributes['branch_id'] = $derivedBranch;
        }
        $purchaseInvoice->fillForUpdate($attributes);

        $purchaseInvoice->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $purchaseInvoice->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $units              = $this->batchLoadUnits($data);
        $purchaseOrderItems = $this->batchLoadPurchaseOrderItems($data);
        $receiptItems       = $this->batchLoadReceiptItems($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $purchaseInvoice, $units, $taxRules, $purchaseOrderItems, $receiptItems);

            if (Ulid::isValid($item['id'])) {
                $itemModel = $existingItems->get($item['id']);
                if ($itemModel) {
                    $itemModel->fill($item);
                    $itemModel->save();
                } else {
                    $itemModel = $purchaseInvoice->items()->create($item);
                }
            } else {
                $itemModel = $purchaseInvoice->items()->create($item);
            }

            // basic_amount generated column -- refresh supaya nilai terbaru (quantity/rate
            // baru) terbaca sebelum dialokasikan diskon.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $purchaseInvoice->update([
            'amount' => $this->applyItemTaxes($data, $purchaseInvoice, $items, $taxRules, $itemTaxIds),
        ]);

        // Payload tanpa termin tidak menghapus termin tersimpan (QA SAL-18).
        if (isset($data['payment_schedules'])) {
            $purchaseInvoice->paymentSchedules()
                ->whereNotIn('id', array_column($data['payment_schedules'], 'id'))
                ->delete();
            $paymentScheduleIds = collect($data['payment_schedules'])
                ->pluck('id')
                ->filter(fn ($id) => Ulid::isValid((string) $id))
                ->values()
                ->all();
            $existingPaymentSchedules = $purchaseInvoice->paymentSchedules()
                ->whereIn('id', $paymentScheduleIds)
                ->get()
                ->keyBy('id');
            foreach ($data['payment_schedules'] as $payment_schedule) {
                $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $purchaseInvoice);
                if (Ulid::isValid($payment_schedule['id'])) {
                    $existingPaymentSchedules->get($payment_schedule['id'])?->update($payment_schedule);

                    continue;
                }
                $purchaseInvoice->paymentSchedules()->create($payment_schedule);
            }
        } else {
            // Total dapat berubah; jumlah termin mengikutinya.
            foreach ($purchaseInvoice->paymentSchedules()->get() as $schedule) {
                $schedule->update([
                    'payment_amount'     => $purchaseInvoice->amount * ($schedule->invoice_portion / 100),
                    'currency_code'      => $purchaseInvoice->currency_code,
                    'base_currency_code' => $purchaseInvoice->base_currency_code,
                    'exchange_rate'      => $purchaseInvoice->exchange_rate,
                ]);
            }
        }

        PaymentTermAmounts::sync($purchaseInvoice);

        return $purchaseInvoice;
    }

    /** Draf lama tidak melewati aturan request: baris PO harus milik PO faktur (bila ada) dan pemasok faktur. */
    private function assertLinesOfOrder(Model $purchaseInvoice): void {
        $orderId    = $purchaseInvoice->purchase_order_id;
        $supplierId = $purchaseInvoice->supplier_id;
        // Faktur tanpa pemasok sudah ditolak saat ajukan.
        if ($purchaseInvoice->return_against_id || (blank($orderId) && blank($supplierId))) {
            return;
        }
        $foreign = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_order_items.id', $purchaseInvoice->items()->whereNotNull('purchase_order_item_id')->pluck('purchase_order_item_id'))
            ->where(function ($query) use ($orderId, $supplierId): void {
                if (filled($orderId)) {
                    $query->orWhere('purchase_order_items.purchase_order_id', '<>', $orderId);
                }
                if (filled($supplierId)) {
                    $query->orWhere('purchase_orders.supplier_id', '<>', $supplierId);
                }
            })
            ->exists();
        if ($foreign) {
            throw ValidationException::withMessages(['items' => __('finances/purchaseInvoice.validation.line_of_other_order')]);
        }
    }

    public function submit(Model $purchaseInvoice): mixed {
        $this->assertBranch($purchaseInvoice);
        app(InvoiceRateOverride::class)->assertRecorded($purchaseInvoice);
        // Keputusan pemilik produk 13 Desember 2026: faktur wajib punya supplier; buku piutang/utang harus cocok dengan sub-ledger.
        if (blank($purchaseInvoice->supplier_id)) {
            throw ValidationException::withMessages(['supplier.id' => __('finances/purchaseInvoice.errors.supplier_required')]);
        }
        $sourceOrderIds = SourceDocumentGuard::invoiceOrderIds($purchaseInvoice, 'purchase');
        // Submit dan persetujuan otomatis satu transaksi: persetujuan yang gagal tidak meninggalkan draft bernomor resmi
        // atau cadangan (QA PUR-7, SAL-18).
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            // Urutan kunci sama dengan persetujuan dan pembatalan: header pesanan (juga untuk retur), dokumen, lalu nomor
            // seri. Semuanya sebelum pembacaan biasa, supaya snapshot MariaDB tidak terbentuk sebelum antre.
            SourceDocumentGuard::lockOrders('purchase_orders', $sourceOrderIds);
            // Pesanan yang batal selagi faktur masih draft tidak boleh menerima faktur (pasangan penahan batal).
            if (! $purchaseInvoice->return_against_id) {
                SourceDocumentGuard::assertNotVoided('purchase_orders', $sourceOrderIds);
            }
            if (! $purchaseInvoice->return_against_id && SourceDocumentGuard::hasCompletedOrder('purchase_orders', $sourceOrderIds, lock: true)) {
                throw SourceDocumentGuard::completedOrderError();
            }
            $this->assertDraft($purchaseInvoice, 'submit_not_draft');
            if (! $purchaseInvoice->return_against_id) {
                SourceDocumentGuard::assertLineSourcesNotVoided(PurchaseInvoice::class, $purchaseInvoice->id);
            }
            // Pemeriksaan di bawah yang gagal menggulung nomor ini juga.
            $purchaseInvoice->update([
                'code' => FormatingSeries::generate(PurchaseInvoice::class, $purchaseInvoice),
            ]);
            SourceDocumentGuard::assertOriginNotCanceled('purchase_invoices', $purchaseInvoice->return_against_id);
            ReturnAgainstItemRules::assertBoundToOrigin($purchaseInvoice, 'supplier_id');
            $this->assertLinesOfOrder($purchaseInvoice);
            $this->assertReturnedAssetsFree($purchaseInvoice);
            // Draft lama tidak melewati aturan request lagi.
            if (! $purchaseInvoice->return_against_id && SourceDocumentGuard::hasOtherCurrencyOrder('purchase_orders', $sourceOrderIds, $purchaseInvoice->currency_code)) {
                throw ValidationException::withMessages(['currency.code' => __('core/errors.source_other_currency')]);
            }
            if ($purchaseInvoice->paymentSchedules()->count() === 0) {
                $purchaseInvoice->paymentSchedules()->create([
                    'payment_scheduleable_type' => PurchaseInvoice::class,
                    'payment_scheduleable_id'   => $purchaseInvoice->id,
                    'payment_amount'            => $purchaseInvoice->amount,
                    'invoice_portion'           => 100,
                    'paid_amount'               => 0,
                    'for_internal'              => false,
                    'due_date'                  => app(InvoiceDefaultDueDate::class)->for($purchaseInvoice->date),
                    'exchange_rate'             => $purchaseInvoice->exchange_rate ?? 1,
                    'currency_code'             => $purchaseInvoice->currency_code,
                    'base_currency_code'        => $purchaseInvoice->base_currency_code,
                    'description'               => InvoiceDefaultDueDate::description($purchaseInvoice),
                ]);
            } else {
                $totalInvoicePortion = $purchaseInvoice->paymentSchedules()->sum('invoice_portion');
                if ($totalInvoicePortion != 100) {
                    throw ValidationException::withMessages([
                        'invoice_portion' => 'Total invoice portion must be 100%',
                    ]);
                }
            }
            event(new DocumentSubmitted($purchaseInvoice, $purchaseInvoice->purchaseOrder));

            $purchaseInvoice->checkApproval();
            // `checkApproval` dapat sudah meng-commit tingkat ini.
            while (DB::transactionLevel() > $level) {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack($level);

            throw $e;
        }

        return $purchaseInvoice;
    }

    /**
     * Retur faktur atas aset tanpa penerimaan diperlakukan sama dengan retur penerimaan (spec asset-cancel-and-purchase-return
     * 2.5, keputusan pemilik produk 31 Desember 2026): ditolak bila unit yang diretur dipegang aset non-draft.
     */
    private function assertReturnedAssetsFree(PurchaseInvoice $purchaseInvoice, bool $lock = false): void {
        if ($purchaseInvoice->return_against_id === null) {
            return;
        }
        $returned = $purchaseInvoice->items()->whereNotNull('return_against_item_id')->get(['return_against_item_id', 'quantity'])
            ->groupBy('return_against_item_id')->map(fn (Collection $rows): float => (float) $rows->sum('quantity'))->all();
        $errors = app(AssetPurchaseReturn::class)->returnErrors($returned, $lock, PurchaseInvoiceItem::class);
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
    }

    /**
     * Aset draft dari baris faktur asal mengikuti unit bersihnya.
     *
     * @param  Collection<int, PurchaseInvoiceItem>  $items  baris retur
     * @return list<array{0: string, 1: string, 2: string, 3: float, 4: float}> jejak `recordApplication` jalur `asset`
     */
    private function reduceReturnedAssets(Collection $items): array {
        $applications = [];
        foreach ($items->whereNotNull('return_against_item_id')->sortBy('return_against_item_id')->unique('return_against_item_id') as $item) {
            $origin = PurchaseInvoiceItem::query()->with('item.item')->lockForUpdate()->find($item->return_against_item_id);
            if ($origin === null) {
                continue;
            }
            foreach (app(AssetPurchaseReturn::class)->reduceDrafts($origin) as $assetId => $units) {
                $applications[] = [$item->id, 'asset', (string) $assetId, (float) $units, (float) $units];
            }
        }

        return $applications;
    }

    /** Retur faktur dibatalkan: unit aset draft yang dikurangi dikembalikan. Dipanggil sesudah `returned_quantity` turun. */
    private function restoreReturnedAssets(PurchaseInvoice $purchaseInvoice): void {
        $rows    = $purchaseInvoice->items()->whereNotNull('return_against_item_id')->get(['id', 'return_against_item_id', 'quantity']);
        $reduced = DB::table('return_billing_applications')->where('return_type', $purchaseInvoice::class)
            ->where('return_id', $purchaseInvoice->getKey())->where('target_type', 'asset')
            ->get(['return_item_id', 'target_id', 'applied_quantity']);

        foreach ($rows->groupBy('return_against_item_id')->sortKeys() as $originId => $returnRows) {
            $origin = PurchaseInvoiceItem::query()->with('item.item')->lockForUpdate()->find($originId);
            if ($origin === null) {
                continue;
            }
            $units = $reduced->whereIn('return_item_id', $returnRows->pluck('id')->all())
                ->pluck('applied_quantity', 'target_id')->map(fn ($quantity): int => (int) $quantity)->all();
            app(AssetPurchaseReturn::class)->restore($origin, $units, (float) $returnRows->sum('quantity'));
        }
    }

    public function onApproved(Model $purchaseInvoice): mixed {
        $this->assertBranch($purchaseInvoice);
        app(InvoiceRateOverride::class)->assertRecorded($purchaseInvoice);
        $orderIds = SourceDocumentGuard::invoiceOrderIds($purchaseInvoice, 'purchase');

        // Tanggal pembukuan = tanggal dokumen, bukan saat approve (D-21, disetujui pemilik produk 4 Desember 2026):
        // satu tanggal untuk jurnal Purchase Invoice dan pemeriksaan peran withholding. Dokumen bertanggal pada
        // periode tertutup ditolak sebelum efek apa pun (hanya bila penegakan periode aktif).
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($purchaseInvoice->date ?? now());

        DB::beginTransaction();
        try {
            SourceDocumentGuard::lockOrders('purchase_orders', $orderIds);
            $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());
            // Pesanan yang batal selagi faktur masih draft tidak boleh menerima faktur (pasangan penahan batal).
            if (! $purchaseInvoice->return_against_id) {
                SourceDocumentGuard::assertNotVoided('purchase_orders', $orderIds);
            }
            if (! $purchaseInvoice->return_against_id && SourceDocumentGuard::hasCompletedOrder('purchase_orders', $orderIds, lock: true)) {
                throw SourceDocumentGuard::completedOrderError();
            }

            $purchaseInvoice->load([
                'expenseHeadAccount',
                'creditAccount',
                'purchaseOrder',
                'returnAgainst',
                'items.returnAgainstItem',
                'items.purchaseOrderItem',
                'items.purchaseReceiptItem',
                'items.returnAgainstItem.purchaseReceiptItem',
                'items.item',
                'items.item.item',
                'items.taxLines',
            ]);

            $returnAgainst = $purchaseInvoice->returnAgainst;
            $items         = $purchaseInvoice->items;
            $purchaseOrder = $purchaseInvoice->purchaseOrder;

            // Sebelum efek apa pun: versi aturan harus masih yang berlaku pada tanggal dokumen dan peran withholding
            // harus terpetakan (keputusan pemilik produk 28 November 2026). Gagal di sini membatalkan transaksi.
            app(DocumentTaxRules::class)->assertStoredVersionsCurrent($items, app(FiscalPeriodService::class)->bookingDate($purchaseInvoice->date));
            app(WithholdingRoleGuard::class)->assertMapped(AccountRole::WithholdingPayable, (float) $items->sum('withholding_amount'), $bookingDate);

            // Nota kredit yang pasti ditolak menggagalkan persetujuan di sini; pada posting lewat antrean nota kreditnya
            // baru dibuat sesudah persetujuan tersimpan (Finance Fase 4, Requirement 6.1 dan 7.10).
            app(PaymentAllocationService::class)->assertReturnCreditNotRefused($purchaseInvoice);
            SourceDocumentGuard::assertOriginNotCanceled('purchase_invoices', $purchaseInvoice->return_against_id);
            ReturnAgainstItemRules::assertBoundToOrigin($purchaseInvoice, 'supplier_id');
            $this->assertLinesOfOrder($purchaseInvoice);

            // Retur: kunci item faktur asal, lalu item PO dan baris receipt (urut id) sebelum loop baris, sama dengan pembatalan retur.
            app(ReturnedQuantityRestorer::class)->lockBillingTargets($purchaseInvoice, 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_order_items', 'purchase_order_item_id', reverseReceiptRows: true);
            $minorUnit = DocumentTaxSnapshot::minorUnitFor($purchaseInvoice->currency_code);
            $residual  = $returnAgainst ? ReturnTaxResidual::apply($items, 'purchaseInvoice', 'purchase_invoice_id', $minorUnit) : null;
            // Unit aset yang sudah diajukan tidak boleh ikut diretur; di bawah kunci, sebelum efek apa pun.
            $this->assertReturnedAssetsFree($purchaseInvoice, lock: true);

            if (! $returnAgainst) {
                $this->assertRateChanges($purchaseInvoice, $items);
                $this->assertBillingTolerance($purchaseInvoice, $items);
            }

            if (! $returnAgainst) {
                $this->lockValuationStocks($items, $purchaseOrder);
            }

            $basicAmount       = 0;
            $taxAmount         = 0;
            $withholdingAmount = 0;
            $totalStockGL      = 0; // Untuk GL Stock/SRNB (ALUR-1)
            $applications      = [];
            $stockGLByLine     = [];

            foreach ($items as $item) {
                if ($returnAgainst && $item->return_against_item_id) {
                    ReturnAgainstItemRules::assertRemainingOnApprove('purchase_invoice_items', $item->return_against_item_id, (float) $item->quantity);
                }
                $basicAmount += $item->basic_amount - $item->discount_amount;
                $taxAmount += $item->tax_amount;
                $withholdingAmount += $item->withholding_amount;

                $poItem = $item->purchaseOrderItem;
                $qty    = $item->quantity;
                // `billed_quantity` baris PO bersatuan baris PO, sama dengan qty terima (keputusan 29 Desember 2026).
                $orderQty = $poItem ? $qty * (float) ($item->conversion_factor ?: 1) / (float) ($poItem->conversion_factor ?: 1) : 0.0;
                // Nilai persediaan memakai rate bersih setelah diskon baris (keputusan 22 November 2026, Req 14.3), dalam
                // mata uang DASAR: faktur valas dikalikan kurs faktur (keputusan pemilik produk 13 Desember 2026).
                $rate = $item->baseNetRate($purchaseInvoice);

                // Baris di luar PO (baris receipt / item bebas) tak punya PO Item:
                // status tagihan PO hanya menghitung PO Item (spec purchase-invoice-off-po-items).
                if ($returnAgainst) {
                    // Jejak penerapan tagihan untuk pembatalan retur (B-2): jalur dan selisih yang benar-benar diterapkan.
                    $applications[] = $poItem
                        ? [$item->id, 'order_item', $poItem->id, (float) $orderQty, (float) $orderQty]
                        : $this->reverseReceiptBilling($item, (float) $qty);
                }

                if ($poItem && ! $returnAgainst) {
                    app(ReturnedQuantityRestorer::class)->appendApplication($purchaseInvoice, $item->id, 'order_item', $poItem->id, (float) $orderQty);
                }
                if ($poItem) {
                    event(new PurchaseOrderItemBillingChanged(
                        $poItem,
                        $orderQty,
                        $returnAgainst ? 'decrement' : 'increment',
                        $returnAgainst ? $item->returnAgainstItem : null,
                        (float) $qty,
                    ));
                } elseif ($returnAgainst && $item->returnAgainstItem) {
                    // Retur baris off-PO: tak ada PO Item, tapi jumlah retur baris asal tetap dicatat.
                    DerivedQuantity::add($item->returnAgainstItem, 'returned_quantity', (float) $qty);
                }

                if (! $returnAgainst) {
                    $lineStockGL = 0.0;
                    if ($poItem) {
                        // === ALUR-1: Receipt sudah ada duluan → update SLE pending ===
                        $isAlreadyReceived = $poItem->received_quantity > 0;

                        if ($isAlreadyReceived) {
                            $lineStockGL = $this->updatePendingSLEs($poItem, $purchaseOrder, $qty, $rate, $purchaseInvoice, $item);
                        }
                        // ALUR-2: Receipt belum ada → tidak ada SLE pending, skip (nilai 0 dicatat)
                    } elseif ($item->purchase_receipt_item_id) {
                        $lineStockGL = $this->billReceiptRow($item, $qty, $rate, $purchaseInvoice);
                    } else {
                        $lineStockGL = $this->billFreeItem($item, $purchaseOrder, $purchaseInvoice);
                    }
                    $stockGLByLine[$item->id] = (float) $lineStockGL;
                }
            }

            // basic_amount/tax_amount item sudah net (dikurangi discount_amount) sejak
            // create()/update() -- di sini murni sum, bukan alokasi ulang diskon. `$totalAmount` = jumlah kotor
            // (bersih + pajak penambah) yang dibawa ke posting; pajak `withholding` tidak menambah total dan dipotong
            // dari `amount` dokumen (Requirement 12.4), jurnal memetakannya ke peran `withholding_payable`.
            $totalAmount = $basicAmount + $taxAmount;

            if ($returnAgainst) {
                // Sesudah loop: `returned_quantity` baris asal sudah naik.
                array_push($applications, ...$this->reduceReturnedAssets($items));
                app(ReturnedQuantityRestorer::class)->recordApplication($purchaseInvoice, $applications);
            }

            // Total dijumlah berurut id baris, urutan yang sama dengan retry, agar hasil float identik.
            ksort($stockGLByLine);
            foreach ($stockGLByLine as $lineStockGL) {
                $totalStockGL += $lineStockGL;
            }

            // Simpan nilai jurnal stok per baris (satu transaksi dengan approve) agar retry posting memakai nilai yang sama
            // persis; query builder tidak memicu event model. Retur tidak menjurnal stok sehingga tidak dicatat.
            foreach ($stockGLByLine as $lineId => $lineStockGL) {
                PurchaseInvoiceItem::whereKey($lineId)->update(['stock_gl_value' => $lineStockGL]);
            }

            // === GL posting dipindah ke queued Job (Stock/SRNB + Expense/Credit digabung 1 event) ===
            GlPostingStatus::updateOrCreate(
                ['referenceable_type' => PurchaseInvoice::class, 'referenceable_id' => $purchaseInvoice->id],
                ['status' => FormStatus::PENDING, 'retry_count' => 0, 'last_error' => null],
            );
            event(new PurchaseInvoiceGeneralLedgerPostingRequested(
                $purchaseInvoice,
                $totalStockGL,
                $totalAmount,
                (bool) $returnAgainst,
                $bookingDate,
                $purchaseInvoice->expenseHeadAccount?->id,
                $purchaseInvoice->creditAccount?->id,
                Auth::id() === null ? null : (string) Auth::id(),
            ));

            // === UPDATE STATUS PO ===
            event(new PurchaseOrderBillStatusRecalculationRequested($purchaseOrder, $returnAgainst));

            $purchaseInvoice->update([
                'amount' => round($totalAmount - $withholdingAmount, $minorUnit),
                'status' => $returnAgainst ? FormStatus::RETURNED : FormStatus::UNPAID,
                // Immutable setelah approve: yang sudah ada tidak pernah dihitung ulang (Requirement 5.3).
                'tax_breakdown' => $purchaseInvoice->tax_breakdown ?? $this->buildTaxBreakdown($purchaseInvoice, $items),
            ]);
            if ($residual !== null && array_filter($residual) !== []) {
                PaymentTermAmounts::sync($purchaseInvoice);
            }

            if ($returnAgainst) {
                // Lock returnAgainst (PurchaseInvoice asal) untuk kalkulasi status retur (Req 1.6)
                $returnAgainst      = PurchaseInvoice::where('id', $returnAgainst->id)->lockForUpdate()->first();
                $unbilledItems      = $returnAgainst->items()->select(['returned_quantity', 'quantity'])->lockForUpdate()->get();
                $countReturnedItems = $unbilledItems->sum('returned_quantity');
                $sumQuantity        = $unbilledItems->sum('quantity');

                if ($countReturnedItems == $sumQuantity) {
                    $status = Utils::replaceStatus(
                        $returnAgainst->status,
                        [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID],
                        FormStatus::PAID,
                    );
                } elseif ($countReturnedItems > 0) {
                    $status = Utils::replaceStatus(
                        $returnAgainst->status,
                        FormStatus::UNPAID,
                        // Retur sebagian tanpa pembayaran atau kredit tetap belum dibayar (PUR-12).
                        PaymentStatusResolver::resolve(PaymentStatusResolver::settled($returnAgainst->paid_amount, $returnAgainst->credited_amount), $returnAgainst->amount),
                    );
                } else {
                    $status = $returnAgainst->status;
                }
                event(new PurchaseInvoiceReturnStatusChanged($returnAgainst, $status));

                // Sakelar pelunasan nyala: retur mengurangi sisa faktur asal (Finance Fase 4, Requirement 6.1; keputusan
                // pemilik produk 4 Desember 2026, R1). Sesudah status retur di atas, sehingga status pembayaran faktur asal
                // mengikuti uang dan kreditnya. Bila posting GL masuk antrean, listener posting yang melakukannya.
                if (app(PaymentAllocationService::class)->autoAllocateCreditNote($purchaseInvoice->fresh()) !== null) {
                    $returnAgainst->refresh();
                    $purchaseInvoice->refresh();
                }
            }

            DB::commit();

            // Dispatch FixedAssetItemApproved for each fixed-asset item (retur tidak membuat aset baru)
            foreach ($returnAgainst ? [] : $items as $item) {
                $variant = $item->item;
                if (! $variant || ! $variant->item || ! $variant->item->is_fixed_asset) {
                    continue;
                }
                FixedAssetItemApproved::dispatch($purchaseInvoice, $item, $variant->item);
            }

            return $purchaseInvoice;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /** Urutan kunci approve dan pembatalan faktur: header PO, baris PO, baris receipt (urut id), baru stok dan kartu stok. */
    private function lockBillingRows(Collection $orderItemIds, Collection $receiptRowIds): void {
        PurchaseOrderItem::query()->whereIn('id', $orderItemIds->filter()->unique())->orderBy('id')->lockForUpdate()->get(['id']);
        PurchaseReceiptItem::query()->whereIn('id', $receiptRowIds->filter()->unique())->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** Stok dikunci sekali untuk semua baris faktur (urut id), sebelum kartu stok pending di bawahnya. */
    private function lockValuationStocks(Collection $items, ?PurchaseOrder $purchaseOrder): void {
        $receiptIds = $items->pluck('purchaseReceiptItem.purchase_receipt_id')->filter();
        if ($purchaseOrder) {
            $receiptIds = $receiptIds
                ->merge(PurchaseReceipt::query()->where('purchase_order_id', $purchaseOrder->id)->pluck('id'))
                ->merge(ModelConnection::where('model_type', PurchaseOrder::class)->where('model_id', $purchaseOrder->id)->where('reference_type', PurchaseReceipt::class)->pluck('reference_id'));
        }
        // Termasuk baris di luar PO yang bisa dicocokkan `billFreeItem`.
        $freeRowIds = PurchaseReceiptItem::query()->whereIn('purchase_receipt_id', $receiptIds->unique())->whereNull('purchase_order_item_id')->whereIn('item_id', $items->pluck('item_id'))->pluck('id');
        $this->lockBillingRows($items->pluck('purchase_order_item_id'), $items->pluck('purchase_receipt_item_id')->merge($freeRowIds));

        $pending = StockLedgerEntry::query()
            ->where('is_valuated', false)
            ->where('referenceable_type', PurchaseReceipt::class)
            ->whereIn('referenceable_id', $receiptIds->unique())
            ->get(['item_id']);
        if ($pending->isNotEmpty()) {
            $this->lockStocksOf($pending->pluck('item_id'));
        }
    }

    /**
     * Semua gudang barang itu (urut id): layer satu kartu stok bisa berada di gudang lain lewat retur Delivery Note.
     * Transfer tidak membawa `sle_id`.
     *
     * @return Collection<int, Stock>
     */
    private function lockStocksOf(Collection $itemIds): Collection {
        return Stock::query()->whereIn('item_variant_id', $itemIds->unique()->values())->orderBy('id')->lockForUpdate()->get();
    }

    private function assertBillingTolerance(PurchaseInvoice $purchaseInvoice, Collection $items): void {
        $tolerance = PurchaseSetting::current()->over_billing_tolerance_percent;
        if ($tolerance === null) {
            return;
        }

        $calculator  = app(ToleranceCalculator::class);
        $poItemsById = $items->filter(fn ($item) => $item->purchase_order_item_id)
            ->groupBy('purchase_order_item_id');
        $sourcePoItems = $poItemsById->isEmpty()
            ? collect()
            : PurchaseOrderItem::query()
                ->with('purchaseOrder:id,exchange_rate,currency_code')
                ->whereIn('id', $poItemsById->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        // Mata uang sama dengan PO: nilai dibandingkan apa adanya dalam mata uang dokumen (tanpa kurs).
        $currencies = app(CurrencyMatcher::class);
        $sourceInfo = [];
        foreach ($sourcePoItems as $sourceId => $source) {
            $sourceInfo[$sourceId] = [
                'currency'           => $source->purchaseOrder?->currency_code,
                'exchange_rate'      => (float) ($source->purchaseOrder?->exchange_rate ?: 1),
                'in_source_currency' => $currencies->same($source->purchaseOrder?->currency_code, $purchaseInvoice->currency_code),
            ];
        }
        $billedValues = app(InvoiceBilledValueResolver::class)->billedValues(
            PurchaseInvoiceItem::class,
            'purchaseInvoice',
            'purchase_order_item_id',
            $sourceInfo,
            $purchaseInvoice->id,
            lock: true,
        );

        foreach ($poItemsById as $sourceId => $invoiceItems) {
            $source = $sourcePoItems->get($sourceId);
            if (! $source) {
                continue;
            }

            $requestedQuantity  = (float) $invoiceItems->sum(fn ($item) => $item->quantity * ($item->conversion_factor ?: 1)) / (float) ($source->conversion_factor ?: 1);
            $inSourceCurrency   = $sourceInfo[$sourceId]['in_source_currency'];
            $requestedValue     = (float) $invoiceItems->sum(fn ($item) => ($item->basic_amount - $item->discount_amount) * ($inSourceCurrency ? 1 : (float) ($purchaseInvoice->exchange_rate ?: 1)));
            $sourceExchangeRate = $inSourceCurrency ? 1.0 : $sourceInfo[$sourceId]['exchange_rate'];
            $sourceValue        = ((float) $source->basic_amount - (float) $source->discount_amount) * $sourceExchangeRate;
            $alreadyBilledValue = (float) ($billedValues[$sourceId] ?? 0);

            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, (float) $source->billed_quantity, $tolerance)) {
                throw ValidationException::withMessages([
                    'items' => __('finances/purchaseInvoice.validation.over_billing_tolerance_exceeded', [
                        'remaining' => max(0, (float) $source->quantity - (float) $source->billed_quantity),
                        'tolerance' => $tolerance,
                    ]),
                ]);
            }

            if ($calculator->exceedsValue($requestedValue, $sourceValue, $alreadyBilledValue, $tolerance)) {
                throw ValidationException::withMessages([
                    'items' => __('finances/purchaseInvoice.validation.over_billing_value_tolerance_exceeded', [
                        'remaining' => round(max(0, $sourceValue - $alreadyBilledValue), 2),
                        'tolerance' => $tolerance,
                    ]),
                ]);
            }
        }

        $receiptItemsById = $items->filter(fn ($item) => ! $item->purchase_order_item_id && $item->purchase_receipt_item_id)
            ->groupBy('purchase_receipt_item_id');
        $sourceReceiptItems = $receiptItemsById->isEmpty()
            ? collect()
            : PurchaseReceiptItem::query()
                ->whereIn('id', $receiptItemsById->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        foreach ($receiptItemsById as $sourceId => $invoiceItems) {
            $source = $sourceReceiptItems->get($sourceId);
            if (! $source) {
                continue;
            }

            $requestedQuantity = (float) $invoiceItems->sum('quantity');
            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, (float) $source->billed_quantity, $tolerance)) {
                throw ValidationException::withMessages([
                    'items' => __('finances/purchaseInvoice.validation.over_billing_tolerance_exceeded', [
                        'remaining' => max(0, (float) $source->quantity - (float) $source->billed_quantity),
                        'tolerance' => $tolerance,
                    ]),
                ]);
            }
        }
    }

    private function assertRateChanges(PurchaseInvoice $purchaseInvoice, Collection $items): void {
        $action = PurchaseSetting::current()->rate_change_action;
        if ($action === 'none') {
            return;
        }

        $groupedItems = $items->filter(fn ($item) => $item->purchase_order_item_id)->groupBy('purchase_order_item_id');
        $sourceItems  = $groupedItems->isEmpty()
            ? collect()
            : PurchaseOrderItem::query()
                ->with('purchaseOrder:id,exchange_rate,currency_code')
                ->whereIn('id', $groupedItems->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
        $comparator = app(RateChangeComparator::class);
        $currencies = app(CurrencyMatcher::class);
        $warnings   = [];

        foreach ($groupedItems as $sourceId => $invoiceItems) {
            $source = $sourceItems->get($sourceId);
            if (! $source) {
                continue;
            }

            foreach ($invoiceItems as $item) {
                if (! $comparator->hasChanged(
                    (float) $source->rate,
                    (float) ($source->purchaseOrder?->exchange_rate ?: 1),
                    (float) ($source->conversion_factor ?: 1),
                    (float) $item->rate,
                    (float) ($purchaseInvoice->exchange_rate ?: 1),
                    (float) ($item->conversion_factor ?: 1),
                    $currencies->same($source->purchaseOrder?->currency_code, $purchaseInvoice->currency_code),
                )) {
                    continue;
                }

                $message = __('finances/purchaseInvoice.validation.rate_changed', [
                    'source'   => $source->rate,
                    'document' => $item->rate,
                ]);
                if ($action === 'stop') {
                    throw ValidationException::withMessages(['items' => $message]);
                }
                $warnings[] = $message;
            }
        }

        if ($warnings !== [] && request()->hasSession()) {
            request()->session()->flash('priceWarnings', array_values(array_unique($warnings)));
        }
    }

    /**
     * Update SLE pending (is_valuated=false) untuk ALUR-1.
     * Pecah SLE jika qty invoice < qty SLE, isi change_in_stock_value dan valuation_rate.
     * Return total nilai untuk GL Stock/SRNB.
     */
    private function updatePendingSLEs($poItem, PurchaseOrder $purchaseOrder, float $qty, float $rate, PurchaseInvoice $purchaseInvoice, PurchaseInvoiceItem $invoiceItem): float {
        // Barang non-stok (aset tetap, jasa) tidak punya nilai persediaan: biayanya didebit jurnal `expense` lewat aturan akun.
        if ($poItem->item?->is_stock_item === false) {
            return 0.0;
        }

        // Cari receipt IDs yang terkait dengan PO ini
        $receiptIds = ModelConnection::where('model_type', PurchaseOrder::class)
            ->where('model_id', $purchaseOrder->id)
            ->where('reference_type', PurchaseReceipt::class)
            ->pluck('reference_id');

        // Cari SLE pending yang berasal dari baris Receipt untuk PO item ini: baris
        // normal (`purchase_order_item_id`) ATAU baris pengganti di luar PO
        // (`replaces_purchase_order_item_id`, spec purchase-receipt-off-po-items).
        // SLE dicocokkan ke baris lewat item_id supaya baris lain di receipt yang
        // sama (mis. barang berdiri sendiri) tidak ikut dinilai invoice ini.
        $pendingSLEs = StockLedgerEntry::where('is_valuated', false)
            ->where('referenceable_type', PurchaseReceipt::class)
            ->whereIn('referenceable_id', $receiptIds)
            ->whereExists(function ($sub) use ($poItem) {
                $sub->select(DB::raw(1))
                    ->from('purchase_receipt_items as pri')
                    ->whereColumn('pri.purchase_receipt_id', 'stock_ledger_entries.referenceable_id')
                    ->whereColumn('pri.item_id', 'stock_ledger_entries.item_id')
                    ->whereNull('pri.deleted_at')
                    ->where(function ($match) use ($poItem) {
                        $match->where('pri.purchase_order_item_id', $poItem->id)
                            ->orWhere('pri.replaces_purchase_order_item_id', $poItem->id);
                    });
            })
            ->orderBy('transaction_date') // FIFO
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Barang yang sama bisa ada di dua baris PO: hanya kartu stok milik baris receipt PO Item ini yang dinilai.
        $rowIds = PurchaseReceiptItem::where('purchase_order_item_id', $poItem->id)
            ->orWhere('replaces_purchase_order_item_id', $poItem->id)
            ->pluck('id')
            ->all();
        $pendingSLEs = $pendingSLEs->filter(fn (StockLedgerEntry $sle): bool => \in_array($this->receiptRowId($sle) ?? $rowIds[0] ?? null, $rowIds, true))->values();

        // Sisa porsi yang boleh dinilai per (receipt, item): null = tanpa batas (baris
        // normal); baris pengganti dibatasi `replaced_quantity` (selebihnya tetap pending).
        // Kartu stok bersatuan stok; faktur, `billed_quantity`, dan `received_quantity` bersatuan dokumen.
        $defaultUom    = $poItem->item?->defaultUom;
        $stockFactor   = (float) ($defaultUom?->conversion_factor ?: 1);
        $fresh         = $poItem->fresh();
        $orderFactor   = (float) ($fresh->conversion_factor ?: 1);
        $invoiceFactor = (float) ($invoiceItem->conversion_factor ?: 1);
        // Porsi faktur atas barang yang sudah datang (termasuk yang sudah dinilai harga PO, keputusan 30) sudah terpakai:
        // penerimaan berikutnya hanya boleh memakai sisanya. `billed_quantity` sudah memuat baris ini.
        $uncovered = max(0.0, (float) $fresh->billed_quantity - (float) $fresh->received_quantity) * $orderFactor / $invoiceFactor;
        $covered   = round($qty - min($qty, $uncovered), 6);
        if ($covered > 0) {
            $invoiceItem->increment('allocated_qty', $covered);
        }
        // PO Item yang digantikan barang lain tidak dikonversi: `replaced_quantity` bersatuan PO dan stoknya milik barang
        // lain, sama dengan sisi penerimaan.
        if (PurchaseReceiptItem::where('replaces_purchase_order_item_id', $poItem->id)->exists()) {
            $invoiceFactor = $orderFactor = $stockFactor = 1.0;
        }
        $billed = (float) $fresh->billed_quantity * $orderFactor / $stockFactor;

        return $this->valuePendingSLEs(
            $pendingSLEs,
            round($qty * $invoiceFactor / $stockFactor, 6),
            $rate * $stockFactor / $invoiceFactor,
            $purchaseInvoice,
            fn (StockLedgerEntry $sle) => $this->eligibleQuantityForPoItem($sle, $poItem),
            [
                'item_id'           => $poItem->item_id,
                'warehouse_id'      => $poItem->target_warehouse_id,
                'item_unit_id'      => $defaultUom?->id ?? $poItem->item_unit_id,
                'conversion_factor' => $stockFactor,
                // Hanya tagihan yang belum diterima: barang yang sudah dinilai harga PO saat diterima (keputusan 26 Desember
                // 2026, no. 30) tidak masuk kartu stok lagi.
                'max' => max(0.0, round($billed - (float) $fresh->received_quantity * $orderFactor / $stockFactor, 6)),
            ],
        );
    }

    /**
     * Inti penilaian SLE pending (dipakai jalur PO Item, baris receipt, item bebas):
     * alokasi FIFO `$qty` ke `$pendingSLEs` dengan `$rate`, memecah SLE bila perlu dan
     * mengoreksi stock_queue. `$eligibleFor($sle)` = batas porsi yang boleh dinilai per
     * (receipt, item) (null = tanpa batas). `$overBill` (item/gudang/satuan fallback)
     * non-null -> sisa qty over-bill menjadi SLE pending baru yang menunjuk invoice.
     *
     * @param  Collection<int, StockLedgerEntry>  $pendingSLEs
     * @param  array{item_id: string, warehouse_id: string|null, item_unit_id: string|null, conversion_factor?: float, max?: float}|null  $overBill
     */
    private function valuePendingSLEs(Collection $pendingSLEs, float $qty, float $rate, PurchaseInvoice $purchaseInvoice, callable $eligibleFor, ?array $overBill): float {
        $eligibleLeft = [];

        $remainingQty = $qty;
        $totalValue   = 0;

        $stocks = $this->lockStocksOf($pendingSLEs->pluck('item_id'));
        // Sesudah stok terkunci, supaya retur yang baru saja disetujui ikut terbaca.
        $returned = $this->returnedPendingQuantities($pendingSLEs);

        foreach ($pendingSLEs as $sle) {
            if ($remainingQty <= 0) {
                break;
            }

            $eligibleKey = "{$sle->referenceable_id}|{$sle->item_id}";
            if (! \array_key_exists($eligibleKey, $eligibleLeft)) {
                $eligibleLeft[$eligibleKey] = $eligibleFor($sle);
            }
            $eligible = $eligibleLeft[$eligibleKey];
            if ($eligible !== null && $eligible <= 0) {
                continue;
            }

            // Dibaca ulang: saldo baris ini bisa sudah digeser penilaian layer sebelumnya pada loop ini.
            $sle->refresh();

            $sleQty = $sle->quantity_change;
            // Barang yang sudah diretur sebelum ditagih tidak lagi ada di stok, jadi tidak dinilai.
            $inStock     = round($sleQty - ($returned[$sle->id] ?? 0.0), 6);
            $allocateQty = min($inStock, $remainingQty, $eligible ?? $sleQty);
            if ($allocateQty <= 0) {
                continue;
            }

            // Pecahan yang dinilai ulang: snapshot sebelum pecahan dibuat masih memegang id baris asalnya.
            $splitTrace = $this->invoiceTraces([$sle->id])->first(fn (object $trace): bool => filled($trace->effects['origin_id'] ?? null));
            $balance    = $sle->balance_stock_value + $this->shiftStockBalances($sle, $rate, (float) $allocateQty, 1, $splitTrace?->effects['origin_id']);

            $newSle = null;
            if ($allocateQty < $sleQty) {
                // SLE perlu dipecah: buat SLE baru untuk porsi yang tervaluasi
                $newSle                        = $sle->replicate();
                $newSle->quantity_change       = $allocateQty;
                $newSle->change_in_stock_value = $rate * $allocateQty;
                $newSle->valuation_rate        = $rate;
                $newSle->balance_stock_value   = $balance;
                $newSle->is_valuated           = true;
                $newSle->save();

                // Kurangi SLE lama
                $sle->update(['quantity_change' => $sleQty - $allocateQty, 'balance_stock_value' => $balance]);
            } else {
                // Update SLE secara keseluruhan
                $sle->update([
                    'change_in_stock_value' => $rate * $allocateQty,
                    'valuation_rate'        => $rate,
                    'balance_stock_value'   => $balance,
                    'is_valuated'           => true,
                ]);
            }

            // Koreksi stock_queue di Stock: lookup by sle_id → update rate + is_valuated. Entri queue masih memegang
            // id SLE ASAL (bukan id SLE hasil pecahan), sehingga pada penagihan parsial entri dipecah: porsi yang
            // dinilai menjadi entri baru berrate bersih (`is_valuated`), sisanya tetap pending pada SLE asal.
            // Semua entri pending id ini di semua gudang: retur menambah entri terpisah, bisa di gudang lain.
            $left    = (float) $allocateQty;
            $inQueue = 0.0;
            foreach ($stocks->where('item_variant_id', $sle->item_id) as $stock) {
                $queue   = [];
                $updated = false;
                $before  = StockQueue::value((array) $stock->stock_queue);
                foreach ($stock->stock_queue ?? [] as $entry) {
                    // Layer bernilai dengan id yang sama (porsi keluar yang dikembalikan) bukan bagian yang pending.
                    if (($entry['sle_id'] ?? null) !== $sle->id || ($entry['is_valuated'] ?? false) || ($newSle !== null && $left <= 0.000001)) {
                        $queue[] = $entry;

                        continue;
                    }

                    $updated     = true;
                    $valuedEntry = [...$entry, 'rate' => $rate, 'is_valuated' => true];
                    if ($newSle === null) {
                        $queue[] = $valuedEntry;

                        continue;
                    }
                    // Bagian entri yang sudah terkonsumsi (mis. FIFO Delivery Note) tak lagi ada di queue:
                    // hanya yang tersisa yang dinilai, kuantitas tak pernah menjadi negatif.
                    $entryQuantity = (float) $entry['quantity'];
                    $valued        = min($left, $entryQuantity);
                    $left -= $valued;
                    $queue[] = [...$valuedEntry, 'quantity' => $valued, 'sle_id' => $newSle->id];
                    if ($entryQuantity - $valued > 0.000001) {
                        $queue[] = [...$entry, 'quantity' => $entryQuantity - $valued];
                    }
                }
                if ($updated) {
                    $stock->update(['stock_queue' => $queue]);
                    // Saldo kartu stok gudang lain tidak ikut digeser `shiftStockBalances`.
                    if ($stock->warehouse_id !== $sle->warehouse_id) {
                        app(PriceCorrections::class)->revaluation($newSle ?? $sle, $stock, StockQueue::value($queue) - $before);
                    }
                }
                $inQueue += $this->queuedQuantity((array) $stock->stock_queue, ($newSle ?? $sle)->id, $rate);
            }

            // Jejak untuk pembatalan faktur: kartu stok mana yang dinilai, pada harga berapa.
            $valued = $newSle ?? $sle;
            app(StockReturnApplications::class)->record($purchaseInvoice, $valued->id, $valued->id, $stocks->first(fn (Stock $candidate): bool => $candidate->item_variant_id === $sle->item_id && $candidate->warehouse_id === $sle->warehouse_id)?->id, (float) $allocateQty, 0, 0, [], [
                'sle_id' => $valued->id,
                'rate'   => $rate,
                // Yang masih di stok saat dinilai; selisihnya dengan saat pembatalan sudah keluar pada harga faktur.
                'in_queue' => $inQueue,
                // Retur/transfer yang sudah ada sebelum penilaian ini bukan urusan pembatalan faktur ini.
                'returned_before'    => $this->returnedPendingQuantities(collect([$valued]), pendingOnly: false)[$valued->id] ?? 0.0,
                'transferred_before' => $this->transferredQuantity($valued->id),
                // Baris asal pecahan: snapshot yang ditulis sebelum faktur ini masih memegang id-nya.
                'origin_id' => $newSle ? $sle->id : null,
            ]);

            $totalValue += $rate * $allocateQty;
            $remainingQty -= $allocateQty;
            if ($eligible !== null) {
                $eligibleLeft[$eligibleKey] = $eligible - $allocateQty;
            }
        }

        $remainingQty = min($remainingQty, $overBill['max'] ?? $remainingQty);

        // Sisa qty over-bill: SLE baru tanpa valuasi (pending)
        if ($remainingQty > 0 && $overBill !== null) {
            // Stok tidak bergerak: baris ini membawa saldo stok saat ini, bukan 0.
            $stock = Stock::where('item_variant_id', $pendingSLEs->first()?->item_id ?? $overBill['item_id'])
                ->where('warehouse_id', $pendingSLEs->first()?->warehouse_id ?? $overBill['warehouse_id'])
                ->first();

            StockLedgerEntry::create([
                'item_id'                    => $pendingSLEs->first()?->item_id ?? $overBill['item_id'],
                'warehouse_id'               => $pendingSLEs->first()?->warehouse_id ?? $overBill['warehouse_id'],
                'item_unit_id'               => $pendingSLEs->first()?->item_unit_id ?? $overBill['item_unit_id'],
                'conversion_factor'          => $pendingSLEs->first()?->conversion_factor ?? $overBill['conversion_factor'] ?? 1,
                'quantity_change'            => $remainingQty,
                'quantity_after_transaction' => $stock?->actual_quantity ?? 0,
                'valuation_rate'             => 0,
                'balance_stock_value'        => StockQueue::value($stock?->stock_queue ?? []),
                'change_in_stock_value'      => 0,
                'stock_queue'                => $stock?->stock_queue ?? [],
                'referenceable_type'         => PurchaseInvoice::class,
                'referenceable_id'           => $purchaseInvoice->id,
                'is_valuated'                => false,
                'transaction_date'           => $purchaseInvoice->date,
            ]);
        }

        return $totalValue;
    }

    /**
     * Keputusan pemilik produk 29 Desember 2026: pembatalan faktur mengembalikan sisa stok yang dinilainya ke harga
     * penerimaan/pesanan; barang yang sudah keluar tetap pada harga faktur. Jurnal faktur di-void hook `Submitable`,
     * selisihnya dikoreksi dengan posting baru atas penerimaannya (`postPriceCorrections`). Faktur yang disetujui
     * sebelum jejak ini ada tidak dibalik.
     *
     * - Penerimaan mendahului faktur: porsi yang masih di gudang itu kembali belum dinilai. Porsi yang sudah keluar tetap
     *   kartu stok bernilai harga faktur (pecahan baris), dan debit stoknya, yang ikut ter-void, ditulis ulang.
     * - Faktur mendahului penerimaan (`order_rate`): sisa dinilai ulang ke harga pesanan.
     *
     * Selisih harga faktur terhadap harga pesanan atas barang yang sudah terpakai/terjual masuk HPP. Barang yang diretur
     * ke pemasok atau dipindah gudang tidak dihitung terpakai.
     */
    private function revertStockValuation(PurchaseInvoice $purchaseInvoice): void {
        $applications = app(StockReturnApplications::class);
        $stockDeltas  = [];
        $cogsDeltas   = [];
        $revaluations = [];
        $active       = $applications->activeFor($purchaseInvoice);
        // Stok dikunci lebih dulu (urut id), baru jejak dan kartu stok: urutan yang sama dengan pembatalan dokumen keluar.
        $itemIds = fn (Collection $traces): Collection => StockLedgerEntry::query()->whereIn('id', $traces->pluck('effects.sle_id'))->pluck('item_id');
        $this->lockStocksOf($purchaseInvoice->items->pluck('item_id')->merge($itemIds($active)));
        // Dibaca ulang berkunci: snapshot transaksi bisa lebih tua dari penerimaan yang baru menulis jejaknya.
        $active = $applications->activeFor($purchaseInvoice, lock: true);
        $stocks = $this->lockStocksOf($itemIds($active));

        foreach ($active->reverse() as $application) {
            $sle = StockLedgerEntry::whereKey($application->effects['sle_id'])->lockForUpdate()->first();
            $own = $sle ? $this->ownLayer($sle) : null;
            if ($own === null) {
                continue;
            }

            $held      = $stocks->where('item_variant_id', $sle->item_id);
            $rate      = (float) $application->effects['rate'];
            $orderRate = $application->effects['order_rate'] ?? null;
            $inStocks  = $held->map(fn (Stock $stock): array => [$stock, $this->queuedQuantity((array) $stock->stock_queue, $sle->id, $rate)]);
            $inQueue   = (float) $inStocks->sum(1);
            $out       = max(0.0, (float) $application->effects['in_queue'] - $inQueue);
            $returned  = max(0.0, ($this->returnedPendingQuantities(collect([$sle]), pendingOnly: false)[$sle->id] ?? 0.0) - (float) ($application->effects['returned_before'] ?? 0));
            $moved     = max(0.0, $this->transferredQuantity($sle->id) - (float) ($application->effects['transferred_before'] ?? 0));
            $issued    = max(0.0, $out - $returned - $moved);
            $sleId     = $sle->id;

            if ($orderRate === null) {
                $layer   = ['rate' => $own['rate'], 'is_valuated' => false];
                $pending = (float) $sle->quantity_change - $out;
                if ($pending > 0.000001) {
                    $balance = $sle->balance_stock_value - $this->shiftStockBalances($sle, $rate, $pending, -1, $application->effects['origin_id'] ?? null);
                    if ($out > 0.000001) {
                        $gone                        = $sle->replicate();
                        $gone->quantity_change       = $out;
                        $gone->change_in_stock_value = $rate * $out;
                        $gone->balance_stock_value   = $balance;
                        $gone->save();
                    }
                    $sle->update([
                        'quantity_change'       => $pending,
                        'change_in_stock_value' => 0,
                        'valuation_rate'        => 0,
                        'balance_stock_value'   => $balance,
                        'is_valuated'           => false,
                    ]);
                }
                $stockDelta = $out * $rate;
                // Hanya baris PO yang punya harga pesanan sendiri. Barang bebas (harga 0) dan pengganti (layernya membawa
                // harga barang yang digantikan) tidak dikoreksi HPP-nya.
                $ordered   = PurchaseReceiptItem::query()->whereKey($own['receipt_item_id'] ?? null)->value('purchase_order_item_id') !== null;
                $cogsDelta = $ordered ? $issued * ((float) $own['rate'] - $rate) : 0.0;
                $corrected = $ordered ? (float) $own['rate'] : null;
            } else {
                $layer      = ['rate' => (float) $orderRate];
                $stockDelta = $inQueue * ((float) $orderRate - $rate);
                $cogsDelta  = $issued * ((float) $orderRate - $rate);
                $corrected  = (float) $orderRate;
            }

            foreach ($held as $stock) {
                $stock->update(['stock_queue' => array_map(
                    fn (array $entry): array => $this->isValuedBy($entry, $sleId, $rate) ? [...$entry, ...$layer] : $entry,
                    (array) $stock->stock_queue,
                )]);
            }

            if ($corrected !== null) {
                DB::table('stock_return_applications')->where('id', $application->id)->update(['effects' => json_encode([...$application->effects, 'corrected_rate' => $corrected, 'corrected_marker' => (string) Str::ulid()])]);
            }

            // Satu baris nilai ulang per gudang yang masih memegang layernya. ALUR-1 di gudang penerimaan sudah tercatat
            // lewat saldo kartu stoknya sendiri (`shiftStockBalances`).
            foreach ($inStocks as [$stock, $quantity]) {
                $amount = $quantity * ((float) ($orderRate ?? $own['rate']) - $rate);
                if (($orderRate !== null || $stock->warehouse_id !== $sle->warehouse_id) && abs($amount) >= 0.000001) {
                    $revaluations[] = [$sle, $stock, $amount];
                }
            }
            $receiptId                        = $sle->referenceable_id;
            $lineId                           = $own['receipt_item_id'] ?? '';
            $stockDeltas[$receiptId][$lineId] = ($stockDeltas[$receiptId][$lineId] ?? 0.0) + $stockDelta;
            $cogsDeltas[$receiptId]           = ($cogsDeltas[$receiptId] ?? 0.0) + $cogsDelta;
        }
        // Sesudah semua penilaian dibalik, supaya saldo baris nilai ulang membaca antrean akhir.
        foreach ($revaluations as [$sle, $stock, $amount]) {
            app(PriceCorrections::class)->revaluation($sle, $stock, $amount);
        }
        $applications->markReversed($purchaseInvoice);
        foreach ($stockDeltas as $receiptId => $lines) {
            app(PriceCorrections::class)->post($receiptId, $lines, $cogsDeltas[$receiptId], (string) $purchaseInvoice->getKey());
        }
    }

    /** Kuantitas kartu stok ini yang dipindah gudang (jejak Stock Entry transfer yang masih berlaku). */
    private function transferredQuantity(string $sleId): float {
        $layers = DB::table('stock_return_applications as applications')
            ->join('stock_entries', 'stock_entries.id', '=', 'applications.return_id')
            ->where('applications.return_type', StockEntry::class)
            ->where('stock_entries.type', 'item_transfer')
            ->whereNull('applications.reversed_at')
            ->where('applications.layers', 'like', "%{$sleId}%")
            ->lockForUpdate()
            ->pluck('applications.layers');

        return (float) $layers->flatMap(static fn (string $json): array => (array) json_decode($json, true))
            ->where('sle_id', $sleId)
            ->sum('quantity');
    }

    /** Porsi antrean yang dinilai pada harga ini; layer sama yang kembali dengan harga atau status lain tidak termasuk. */
    private function isValuedBy(array $entry, string $sleId, float $rate): bool {
        return ($entry['sle_id'] ?? null) === $sleId && ($entry['is_valuated'] ?? true) && ! ($entry['corrected'] ?? false)
            && abs((float) ($entry['rate'] ?? 0) - $rate) < 0.000001;
    }

    /** @param  array<int, array<string, mixed>>  $queue */
    private function queuedQuantity(array $queue, string $sleId, float $rate): float {
        return (float) collect($queue)->filter(fn (array $entry): bool => $this->isValuedBy($entry, $sleId, $rate))->sum('quantity');
    }

    /**
     * Layer milik kartu stok ini pada snapshot antreannya (dibuat sebelum `sle_id` diisi: entri terakhir tanpa id).
     *
     * @return array<string, mixed>|null
     */
    private function ownLayer(StockLedgerEntry $sle): ?array {
        return collect($sle->stock_queue)->last(fn ($entry) => \in_array($entry['sle_id'] ?? null, [null, $sle->id], true));
    }

    /** Baris receipt pemilik kartu stok, dibaca dari layer miliknya di snapshot antrean; null bila tidak tercatat. */
    private function receiptRowId(StockLedgerEntry $sle): ?string {
        return $this->ownLayer($sle)['receipt_item_id'] ?? null;
    }

    /**
     * Kuantitas yang sudah keluar lewat retur Purchase Receipt yang masih berlaku, per id kartu stok.
     *
     * @param  Collection<int, StockLedgerEntry>  $pendingSLEs
     * @return array<string, float>
     */
    private function returnedPendingQuantities(Collection $pendingSLEs, bool $pendingOnly = true): array {
        if ($pendingSLEs->isEmpty()) {
            return [];
        }

        $quantities   = [];
        $applications = DB::table('stock_return_applications as applications')
            ->join('stocks', 'stocks.id', '=', 'applications.stock_id')
            ->where('applications.return_type', PurchaseReceipt::class)
            ->whereNull('applications.reversed_at')
            ->whereIn('stocks.item_variant_id', $pendingSLEs->pluck('item_id')->unique()->values())
            ->lockForUpdate()
            ->pluck('applications.layers');
        foreach ($applications as $layers) {
            foreach ((array) json_decode($layers, true) as $layer) {
                // Retur sesudah dinilai tidak mengurangi porsi pending: pembatalan faktur sudah memecahnya keluar.
                if (($layer['sle_id'] ?? null) !== null && ! ($pendingOnly && ($layer['is_valuated'] ?? true))) {
                    $quantities[$layer['sle_id']] = ($quantities[$layer['sle_id']] ?? 0.0) + (float) $layer['quantity'];
                }
            }
        }

        return $quantities;
    }

    /**
     * `balance_stock_value` adalah nilai seluruh antrean pada saat baris ditulis, dengan layer belum ditagih pada rate
     * taksiran. Penilaian faktur hanya menggeser selisih (rate faktur - taksiran): pada baris-baris sesudahnya yang
     * masih memegang layer ini dan pada pecahan baris yang sama. Snapshot `stock_queue` tidak diubah (dipakai retry GL).
     *
     * `$sign` -1 membalik geseran itu (pembatalan faktur); nilai kembalian tetap selisih tanpa tanda.
     *
     * @return float selisih untuk baris `$sle` sendiri (ditulis pemanggil)
     */
    private function shiftStockBalances(StockLedgerEntry $sle, float $rate, float $qty, int $sign = 1, ?string $originId = null): float {
        $own = $this->ownLayer($sle);
        if ($own === null) {
            return 0.0;
        }
        $delta = ($rate - (float) $own['rate']) * $qty;

        $others = StockLedgerEntry::query()
            ->where('item_id', $sle->item_id)
            ->where('warehouse_id', $sle->warehouse_id)
            ->whereKeyNot($sle->id)
            ->where(fn ($query) => $query
                ->whereLike('stock_queue', "%{$sle->id}%")
                ->when($originId, fn ($held) => $held->orWhereLike('stock_queue', "%{$originId}%"))
                ->orWhere(fn ($split) => $split
                    ->where('referenceable_type', $sle->referenceable_type)
                    ->where('referenceable_id', $sle->referenceable_id)
                    ->where('quantity_after_transaction', $sle->quantity_after_transaction)))
            ->lockForUpdate()
            ->get();

        // Pecahan `$sle` yang sudah dinilai tagihan sebelumnya (memegang `sle_id` sendiri, bukan `$sle->id`).
        $splits = $others->filter(fn (StockLedgerEntry $row) => $row->referenceable_id === $sle->referenceable_id
            && (float) $row->quantity_after_transaction === (float) $sle->quantity_after_transaction);
        // Hanya pecahan hasil penilaian (punya jejak faktur). Baris "sudah keluar" buatan pembatalan faktur bukan pecahan:
        // unitnya tidak pernah pindah id di snapshot mana pun.
        // Kuantitas diambil dari jejaknya: `quantity_change` pecahan sudah berkurang bila fakturnya dibatalkan.
        $valuedSplits = $this->invoiceTraces($splits->pluck('id')->all())
            ->filter(fn (object $trace): bool => ($trace->effects['origin_id'] ?? null) === $sle->id)
            ->mapWithKeys(fn (object $trace): array => [$trace->origin_item_id => (float) $trace->stock_quantity]);

        foreach ($others as $other) {
            // Retur menambah entri kedua ber-id sama; entri `corrected` tidak pernah dinilai faktur pengganti.
            $entries = collect($other->stock_queue)->where('sle_id', $sle->id);
            $held    = $entries->first();
            if ($held === null && $originId !== null && ! $splits->contains('id', $other->id)) {
                // Baris sesudah penilaian yang hanya memegang baris asal tidak lagi memuat unit ini.
                $entries = collect($other->stock_queue)->where('sle_id', $originId);
                $held    = $other->id < $sle->id ? $entries->first() : false;
                if (! $held) {
                    continue;
                }
            }
            if ($held === null) {
                $shift = $delta;
            } else {
                // Baris yang ditulis sebelum pecahan dibuat masih menghitung unit pecahan itu di snapshot-nya.
                $valued   = $splits->filter(fn (StockLedgerEntry $split) => $split->id > $other->id)->sum(fn (StockLedgerEntry $split): float => $valuedSplits[$split->id] ?? 0.0);
                $quantity = (float) $entries->reject(fn (array $entry): bool => $entry['corrected'] ?? false)->sum('quantity');
                // Snapshot sesudah penilaian menyimpan layer ini pada harga faktur, tetapi saldonya dihitung terhadap
                // taksiran: saat dibalik yang digeser selisih itu, dan sesudah dibalik saldonya kembali ke taksiran.
                $from  = ($held['is_valuated'] ?? false) ? (float) $own['rate'] : (float) $held['rate'];
                $shift = ($rate - $from) * min($qty, max(0.0, $quantity - $valued));
            }
            if ($shift != 0) {
                $other->update(['balance_stock_value' => $other->balance_stock_value + $sign * $shift]);
            }
        }

        return $delta;
    }

    /** Jejak penilaian faktur atas kartu stok ini, termasuk yang sudah dibalik (`origin_item_id` = id kartu stok). */
    private function invoiceTraces(array $sleIds): Collection {
        return DB::table('stock_return_applications')
            ->where('return_type', PurchaseInvoice::class)
            ->whereIn('origin_item_id', $sleIds)
            ->orderBy('id')
            ->get(['origin_item_id', 'stock_quantity', 'effects'])
            ->each(fn (object $trace) => $trace->effects = (array) json_decode((string) $trace->effects, true));
    }

    /**
     * Nilai SLE pending milik SATU baris receipt di luar PO (receipt + item_id) sebanyak
     * `$qty` dengan `$rate`; porsi maksimal = sisa baris (`quantity − billed_quantity`).
     * `$withOverBill` true (baris receipt eksplisit): sisa qty jadi SLE pending baru.
     */
    private function valueReceiptRow(PurchaseReceiptItem $row, float $qty, float $rate, PurchaseInvoice $purchaseInvoice, bool $withOverBill, float $invoiceFactor = 1): float {
        if ($row->item?->is_stock_item === false) {
            return 0.0;
        }

        $pendingSLEs = StockLedgerEntry::where('is_valuated', false)
            ->where('referenceable_type', PurchaseReceipt::class)
            ->where('referenceable_id', $row->purchase_receipt_id)
            ->where('item_id', $row->item_id)
            ->orderBy('transaction_date') // FIFO
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (StockLedgerEntry $sle): bool => ($this->receiptRowId($sle) ?? $row->id) === $row->id)
            ->values();

        // `$qty`/`$rate` dalam satuan invoice; SLE dalam satuan stok, kapasitas baris dalam satuan receipt.
        $rowFactor   = (float) ($row->conversion_factor ?: 1);
        $stockFactor = (float) ($pendingSLEs->first()?->conversion_factor ?: $rowFactor);
        $toStock     = $invoiceFactor / $stockFactor;
        $capacity    = max(0.0, ((float) $row->quantity - (float) $row->billed_quantity) * $rowFactor / $stockFactor);

        return $this->valuePendingSLEs(
            $pendingSLEs,
            $qty * $toStock,
            $rate / $toStock,
            $purchaseInvoice,
            fn () => $capacity,
            $withOverBill
                ? ['item_id' => $row->item_id, 'warehouse_id' => $row->target_warehouse_id, 'item_unit_id' => $row->item_unit_id]
                : null,
        );
    }

    /**
     * Baris invoice yang menagih baris receipt di luar PO: nilai SLE pending baris itu,
     * over-bill diizinkan (sisa -> SLE pending), `billed_quantity` naik sebesar qty invoice.
     */
    private function billReceiptRow(PurchaseInvoiceItem $item, float $qty, float $rate, PurchaseInvoice $purchaseInvoice): float {
        $invoiceFactor = (float) ($item->conversion_factor ?: 1);
        $row           = PurchaseReceiptItem::where('id', $item->purchaseReceiptItem->id)->lockForUpdate()->first();
        $value         = $this->valueReceiptRow($row, $qty, $rate, $purchaseInvoice, true, $invoiceFactor);
        $this->billRow($purchaseInvoice, $item, $row, $qty * $invoiceFactor / ((float) ($row->conversion_factor ?: 1)));

        return $value;
    }

    /**
     * Baris invoice item bebas: cocokkan baris receipt berdiri sendiri pada PO yang sama
     * dengan `item_id` sama (FIFO urut tanggal receipt, sisa `quantity − billed_quantity`)
     * dan nilai seperti baris receipt. Yang belum punya receipt menunggu; `allocated_qty`
     * mencatat porsi yang sudah dialokasikan (dipakai receipt yang datang kemudian).
     */
    private function billFreeItem(PurchaseInvoiceItem $item, ?PurchaseOrder $purchaseOrder, PurchaseInvoice $purchaseInvoice): float {
        if (! $purchaseOrder) {
            return 0;
        }

        $rows = PurchaseReceiptItem::query()
            ->whereNull('purchase_order_item_id')
            ->whereNull('replaces_purchase_order_item_id')
            ->where('item_id', $item->item_id)
            ->whereColumn('quantity', '>', 'billed_quantity')
            ->whereHas('purchaseReceipt', function ($q) use ($purchaseOrder) {
                $q->where('purchase_order_id', $purchaseOrder->id)
                    ->whereNull('return_against_id')
                    ->whereNotNull('submitted_at')
                    ->whereJsonContains('status', 'received');
            })
            ->with('purchaseReceipt')
            ->lockForUpdate()
            ->get()
            ->sortBy(fn ($row) => $row->purchaseReceipt->date);

        $invoiceFactor = (float) ($item->conversion_factor ?: 1);
        $remaining     = (float) $item->quantity;
        $allocated     = 0.0;
        $total         = 0.0;
        foreach ($rows as $row) {
            if ($remaining <= 0) {
                break;
            }
            $rowFactor = (float) ($row->conversion_factor ?: 1);
            // kapasitas baris (satuan receipt) -> satuan invoice
            $capacity = ((float) $row->quantity - (float) $row->billed_quantity) * $rowFactor / $invoiceFactor;
            $allocate = min($remaining, $capacity);
            if ($allocate <= 0) {
                continue;
            }

            $total += $this->valueReceiptRow($row, $allocate, $item->baseNetRate($purchaseInvoice), $purchaseInvoice, false, $invoiceFactor);
            $this->billRow($purchaseInvoice, $item, $row, $allocate * $invoiceFactor / $rowFactor);
            $remaining -= $allocate;
            $allocated += $allocate;
        }

        if ($allocated > 0) {
            $item->increment('allocated_qty', $allocated);
        }

        return $total;
    }

    /** Naikkan `billed_quantity` baris receipt dan catat jejaknya untuk pembatalan faktur. */
    private function billRow(PurchaseInvoice $purchaseInvoice, PurchaseInvoiceItem $item, PurchaseReceiptItem $row, float $quantity): void {
        DerivedQuantity::add($row, 'billed_quantity', $quantity);
        app(ReturnedQuantityRestorer::class)->appendApplication($purchaseInvoice, $item->id, 'receipt_item', $row->id, $quantity);
    }

    /**
     * Pembatalan faktur biasa mengembalikan `billed_quantity` baris PO dan receipt sebanyak yang dicatat saat approve,
     * dikurangi bagian yang sudah dibalik retur aktif. Faktur yang disetujui sebelum jejak ini ada tidak dibalik.
     */
    private function restoreInvoiceBilling(PurchaseInvoice $purchaseInvoice): void {
        if ($purchaseInvoice->return_against_id) {
            return;
        }
        // Jejak tidak ditandai sesudah dibalik: status terkini (berkunci) menjaga pembatalan kedua.
        $status = (array) json_decode((string) DB::table('purchase_invoices')->where('id', $purchaseInvoice->id)->lockForUpdate()->value('status'), true);
        if (\in_array(FormStatus::CANCELED->value, $status, true)) {
            return;
        }

        $applications = DB::table('return_billing_applications')
            ->where('return_type', $purchaseInvoice::class)
            ->where('return_id', $purchaseInvoice->id)
            ->orderBy('target_id')
            ->get();
        $items = PurchaseInvoiceItem::query()->whereKey($applications->pluck('return_item_id')->unique()->values()->all())->get()->keyBy('id');
        foreach ($applications as $application) {
            $item = $items->get($application->return_item_id);
            // Retur baris item bebas tidak pernah mengurangi `billed_quantity`, jadi seluruhnya dikembalikan di sini.
            $reducedByReturn = $item && ($item->purchase_order_item_id || $item->purchase_receipt_item_id);
            $share           = $reducedByReturn && (float) $item->quantity > 0 ? max(0.0, 1 - (float) $item->returned_quantity / (float) $item->quantity) : 1.0;
            $model           = $application->target_type === 'order_item' ? PurchaseOrderItem::class : PurchaseReceiptItem::class;
            $row             = $model::query()->whereKey($application->target_id)->first();
            if ($row) {
                DerivedQuantity::add($row, 'billed_quantity', -(float) $application->applied_quantity * $share);
            }
        }

        if ($applications->isNotEmpty() && $purchaseInvoice->purchaseOrder) {
            event(new PurchaseOrderBillStatusRecalculationRequested($purchaseInvoice->purchaseOrder, null));
        }
    }

    /**
     * Retur invoice: baris receipt yang ditagih membalik `billed_quantity` (minimal 0).
     * Retur item bebas hanya membalik GL (SLE tidak dibalik, perilaku retur yang ada).
     *
     * @return array{0: string, 1: string, 2: ?string, 3: float, 4: float} baris jejak penerapan (B-2): id baris retur, jalur, id baris receipt, kuantitas retur, selisih yang benar-benar dikurangi (lebih kecil dari kuantitas retur bila terpotong di 0)
     */
    private function reverseReceiptBilling(PurchaseInvoiceItem $item, float $qty): array {
        $row = $item->returnAgainstItem?->purchaseReceiptItem ?? $item->purchaseReceiptItem;
        if (! $row) {
            return [$item->id, 'none', null, $qty, 0.0];
        }

        $row = PurchaseReceiptItem::where('id', $row->id)->lockForUpdate()->first();
        if ($row === null) {
            return [$item->id, 'none', null, $qty, 0.0];
        }

        $before = (float) $row->billed_quantity;
        $after  = max(0, $before - $qty);
        $row->update(['billed_quantity' => DerivedQuantity::normalize($after, (float) $row->quantity)]);

        return [$item->id, 'receipt_item', $row->id, $qty, $before - $after];
    }

    /**
     * Porsi SLE pending yang boleh dinilai invoice PO Item ini: null bila SLE
     * berasal dari baris normal PO Item itu (seluruhnya); selain itu jumlah
     * `replaced_quantity` baris pengganti yang menunjuk PO Item ini.
     */
    private function eligibleQuantityForPoItem(StockLedgerEntry $sle, $poItem): ?float {
        $rows = PurchaseReceiptItem::where('purchase_receipt_id', $sle->referenceable_id)
            ->where('item_id', $sle->item_id)
            ->where(function ($q) use ($poItem) {
                $q->where('purchase_order_item_id', $poItem->id)
                    ->orWhere('replaces_purchase_order_item_id', $poItem->id);
            })
            ->get();

        if ($rows->contains(fn ($row) => $row->purchase_order_item_id === $poItem->id)) {
            return null;
        }

        // Porsi yang sudah dinilai invoice sebelumnya (SLE is_valuated) mengurangi anggaran,
        // supaya tagihan berikutnya tak menilai ulang melebihi `replaced_quantity`.
        $rowIds        = $rows->pluck('id')->all();
        $alreadyValued = (float) StockLedgerEntry::where('is_valuated', true)
            ->where('referenceable_type', PurchaseReceipt::class)
            ->where('referenceable_id', $sle->referenceable_id)
            ->where('item_id', $sle->item_id)
            ->where('quantity_change', '>', 0)
            ->get()
            ->filter(fn (StockLedgerEntry $valued): bool => \in_array($this->receiptRowId($valued) ?? $rowIds[0] ?? null, $rowIds, true))
            ->sum('quantity_change');

        return max(0.0, (float) $rows->sum('replaced_quantity') - $alreadyValued);
    }

    /**
     * Update status PO untuk billed quantity (termasuk OVER_BILLED)
     */
    public function onRejected(Model $purchaseInvoice): mixed {
        $this->assertBranch($purchaseInvoice);
        DB::transaction(function () use ($purchaseInvoice): void {
            $purchaseInvoice->update([
                'status' => FormStatus::REJECTED,
            ]);
            // Termin otomatis yang belum tersentuh dibuang agar pengajuan ulang menghitung dari tanggal faktur terbaru.
            app(InvoiceDefaultDueDate::class)->discardUntouched($purchaseInvoice);
        });

        return $purchaseInvoice;
    }

    /** Header pesanan dikunci `Controller::cancel` sebelum baris dokumen (urutan yang sama dengan persetujuan). */
    public function cancelLockQuery(PurchaseInvoice $purchaseInvoice): QueryBuilder {
        return SourceDocumentGuard::orderLockQuery('purchase_orders', SourceDocumentGuard::invoiceOrderIds($purchaseInvoice, 'purchase'));
    }

    public function cancel(Model $purchaseInvoice): mixed {
        $this->assertBranch($purchaseInvoice);
        $orderIds = SourceDocumentGuard::invoiceOrderIds($purchaseInvoice, 'purchase');
        DB::transaction(function () use ($purchaseInvoice, $orderIds): void {
            SourceDocumentGuard::lockOrders('purchase_orders', $orderIds);
            // Faktur dengan alokasi pembayaran aktif tidak dibatalkan (Finance Fase 4, Task 6): batalkan pembayarannya dulu.
            // Pemeriksaan mengunci baris faktur sampai status baru tersimpan.
            // Nota kredit milik retur yang dibatalkan dibalik lebih dulu (keputusan 4 Desember 2026, D1).
            // Urutan kunci sama dengan persetujuan retur: header PO (di atas), retur dan faktur asal, item faktur asal, item PO/receipt.
            app(PaymentAllocationService::class)->lockReturnDocuments($purchaseInvoice);
            app(ReturnedQuantityRestorer::class)->lockBillingTargets($purchaseInvoice, 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_order_items', 'purchase_order_item_id', reverseReceiptRows: true);
            // Pembalikan tagihan SO/PO yang melewati toleransi kelebihan tagih ditolak sebelum penulisan apa pun (8 Desember 2026).
            app(ReturnedQuantityRestorer::class)->assertCancelWithinBillingTolerance($purchaseInvoice, 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_order_items', 'purchase_order_item_id', PurchaseSetting::current()->over_billing_tolerance_percent, reverseReceiptRows: true);
            // Nilai tagihan baris PO yang melewati toleransi sesudah pembatalan juga ditolak (12 Desember 2026), sebelum penulisan apa pun.
            app(ReturnedQuantityRestorer::class)->assertCancelWithinBillingValue(
                $purchaseInvoice,
                'purchase_invoice_items',
                'purchase_invoice_id',
                'purchase_order_items',
                'purchase_order_item_id',
                PurchaseInvoiceItem::class,
                'purchaseInvoice',
                PurchaseOrderItem::class,
                static function (PurchaseOrderItem $source): array {
                    $source->loadMissing('purchaseOrder:id,exchange_rate,currency_code');
                    $rate = (float) ($source->purchaseOrder?->exchange_rate ?: 1);
                    $net  = (float) $source->basic_amount - (float) $source->discount_amount;

                    return [
                        'currency'      => $source->purchaseOrder?->currency_code,
                        'exchange_rate' => $rate,
                        'value_source'  => $net,
                        'value_base'    => $net * $rate,
                    ];
                },
                PurchaseSetting::current()->over_billing_tolerance_percent,
            );
            // Kunci masa pajak PPN (Fase 6, Requirement 11.2): Faktur Pajak Masukan pada masa terkunci tidak boleh dikosongkan.
            // Diperiksa sebelum penulisan pertama supaya tidak ada kerja dan kunci yang sia-sia.
            if (! empty($purchaseInvoice->tax_invoice_serial_number)) {
                app(TaxPeriodLockService::class)->assertStoredDateOpen($purchaseInvoice->tax_invoice_date);
            }

            SourceDocumentGuard::assertNoActiveReturn('purchase_invoices', $purchaseInvoice->getKey());
            app(AssetPurchaseReturn::class)->cancelForInvoice($purchaseInvoice);
            app(PaymentAllocationService::class)->reverseReturnCredits($purchaseInvoice);
            app(PaymentAllocationService::class)->assertDocumentNotAllocated($purchaseInvoice);
            // `restoreInvoiceBilling` menulis baris ini sesudah stok, jadi dikunci dulu.
            $targets = DB::table('return_billing_applications')->where('return_type', $purchaseInvoice::class)->where('return_id', $purchaseInvoice->getKey())->get(['target_type', 'target_id']);
            $this->lockBillingRows($targets->where('target_type', 'order_item')->pluck('target_id'), $targets->where('target_type', 'receipt_item')->pluck('target_id'));
            $this->revertStockValuation($purchaseInvoice);
            $this->restoreInvoiceBilling($purchaseInvoice);

            // Retur yang dibatalkan mengembalikan kuantitas teretur dan tagihan PO/receipt baris faktur asal (dan status pembayarannya), setelah
            // semua pemeriksaan penolakan di atas lolos.
            if (app(ReturnedQuantityRestorer::class)->restoreOnCancel($purchaseInvoice, 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_order_items', 'purchase_order_item_id', reverseReceiptRows: true)) {
                $this->restoreReturnedAssets($purchaseInvoice);
                if ($purchaseInvoice->purchaseOrder) {
                    event(new PurchaseOrderBillStatusRecalculationRequested($purchaseInvoice->purchaseOrder, $purchaseInvoice->returnAgainst));
                }
            }

            // Faktur Pajak Masukan dikosongkan sesudah semua pemeriksaan penolakan lolos (spek finance-tax-invoice-issue,
            // U-FP-13); nilai lamanya masuk audit.
            $taxColumns    = array_keys(TaxInvoiceRules::emptyColumns());
            $taxBefore     = $purchaseInvoice->only($taxColumns);
            $hadTaxInvoice = ! empty($purchaseInvoice->tax_invoice_serial_number);

            $purchaseInvoice->update([
                'status' => FormStatus::CANCELED,
                ...($hadTaxInvoice ? TaxInvoiceRules::emptyColumns() : []),
            ]);

            if ($hadTaxInvoice) {
                event(new AuditableModelSaved($purchaseInvoice, 'tax_invoice_input_cleared', $taxBefore, TaxInvoiceRules::emptyColumns()));
            }
        });

        return $purchaseInvoice;
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
