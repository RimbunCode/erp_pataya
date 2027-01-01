<?php

namespace App\Services\Finances;

use App\Contracts\SubmitableService;
use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Core\DocumentSubmitted;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Sales\Invoice\SalesInvoiceReturnStatusChanged;
use App\Events\Sales\Invoice\SalesOrderItemBillingChanged;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Http\Requests\Sales\Rules\OffSourceItemRules;
use App\Models\Asset\Asset;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Services\Asset\AssetSaleReturnService;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\PermissionChecker;
use App\Services\Core\Setting\CurrencyMatcher;
use App\Services\Core\Setting\RateChangeComparator;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Accounting\WithholdingRoleGuard;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use App\Services\Finances\Returns\ReturnedQuantityRestorer;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use App\Services\Finances\Tax\InvoiceItemTaxCalculator;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Finances\Tax\ReturnTaxResidual;
use App\Services\Sales\RentalDurationService;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class SalesInvoiceService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data, ?SalesInvoice $existing = null) {
        // `tax_breakdown` hanya ditulis `onApproved()` dan immutable sesudahnya (Requirement 5.3).
        unset($data['tax_breakdown']);

        $data['sales_order_id'] = $data['sales_order']['id'] ?? null;
        $data['customer_id']    = $data['customer']['id'];
        $data['customer_name']  = Customer::find($data['customer']['id'])?->name;
        // Akun tidak diterima dari input (Q-P2-23, 2026-11-22): engine yang menentukan akun, kolom dokumen dikosongkan
        // pada create dan update draft sampai engine mencatatnya (Task 12.1).
        $data['income_account_id'] = null;
        $data['debit_account_id']  = null;

        // relasi cabang customer
        $data['customer_branch_id']   = $data['customer_branch']['id'];
        $data['customer_branch_name'] = Branch::find($data['customer_branch']['id'])?->name;

        $defaultCurrency            = app(SettingsService::class)->get(CoreSetting::class)->default_currency_id;
        $data['currency_code']      = $data['currency']['code'] ?? $defaultCurrency;
        $data['base_currency_code'] = $defaultCurrency;

        // Kurs dan jejak kurs dari FxEngine (tipe `transaction`, tanggal dokumen; Finance Fase 4, Requirement 3.2/3.5).
        // Selalu menimpa kolom jejak dari input; mata uang dasar: kurs 1 dan jejak null.
        $data = [...$data, ...app(DocumentExchangeRateResolver::class)->resolve($data['currency_code'], $data['date'] ?? null, $data['exchange_rate'] ?? null)];

        $data['return_against_id'] = $data['return_against']['id'] ?? null;

        // Alasan hanya disimpan bila kursnya memang diketik berbeda dari master; pelakunya ditentukan server dan nilai dari
        // input selalu ditimpa (U-10-2). Dinilai sesudah pihak, dokumen asal, dan faktur yang diretur terbentuk (N-1).
        $reason                                = trim((string) ($data['exchange_rate_override_reason'] ?? ''));
        $data['exchange_rate_override_reason'] = ($data['exchange_rate_source'] ?? null) === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT && $reason !== '' ? $reason : null;
        $data['exchange_rate_override_by_id']  = app(InvoiceRateOverride::class)->recordedActor($existing, SalesInvoice::class, $data);

        return $data;
    }

    /**
     * @param  array<string, TaxRuleVersion>  $taxRules  versi aturan berlaku pada tanggal dokumen per `tax_id` (`resolveTaxRules()`)
     */
    private function fillItemRelations(array $data, SalesInvoice $salesInvoice, array $units = [], array $taxRules = [], array $salesOrderItems = []) {
        // Baris SO mengambil identitas dari baris sumber; baris bebas (spec
        // delivery-note-sales-invoice-off-source-items) dari `item.id` (ItemVariant)
        // atau `asset.id` -- prioritas sumber > item > asset.
        $source                      = filled($data['sales_order_item']['id'] ?? null) ? $salesOrderItems[$data['sales_order_item']['id']] : null;
        $data['sales_order_item_id'] = $source?->id;
        $data['item_id']             = $source ? $source->item_id : ($data['item']['id'] ?? null);
        $data['asset_id']            = $source ? $source->asset_id : (($data['item']['id'] ?? null) ? null : ($data['asset']['id'] ?? null));

        $unitId                    = $data['asset_id'] ? null : ($data['unit']['id'] ?? null);
        $unit                      = $units[$unitId] ?? null;
        $primaryTaxId              = ItemTaxSelection::rowTaxIds($data)[0] ?? null;
        $taxRule                   = $taxRules[$primaryTaxId ?? ''] ?? null;
        $data['item_unit_id']      = $unitId;
        $data['conversion_factor'] = $unit?->conversion_factor ?? 1;
        // Pajak majemuk: kolom lama mencerminkan Pajak Utama (pajak pertama, `position` 0); semua pajak ditulis ke pivot
        // oleh `InvoiceItemTaxCalculator`.
        $data['tax_id'] = $primaryTaxId;
        // Tarif dan versinya dari aturan yang berlaku pada tanggal dokumen (Requirement 5.2); selalu ditimpa agar
        // `tax_rule_version_id` tidak dapat diisi dari request.
        $data['tax_rate']            = $taxRule !== null ? (float) $taxRule->rate : 0;
        $data['tax_rule_version_id'] = $taxRule?->getKey();
        $data['currency_code']       = $salesInvoice->currency_code;
        $data['base_currency_code']  = $salesInvoice->base_currency_code;
        $data['exchange_rate']       = $salesInvoice->exchange_rate;
        $data['price'] ??= 0;
        $data['price_base_currency'] = 0;
        // Angka hitung pajak ditulis `TaxEngine` (`applyItemTaxes()`), bukan request (Requirement 12.3): buang nilai
        // kiriman klien agar tidak dapat diisi lewat mass assignment.
        unset($data['dpp_amount'], $data['tax_amount'], $data['withholding_amount']);
        // Akun baris dicatat engine saat approve (Task 12.1); create dan update draft mengosongkannya (Q-P2-24).
        $data['posted_account_id'] = null;

        return $data;
    }

    private function batchLoadSalesOrderItems(array $data): array {
        $ids = collect($data['items'])->pluck('sales_order_item.id')->filter()->unique()->values();

        return SalesOrderItem::whereIn('id', $ids)->get()->keyBy('id')->all();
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
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @return array<string, mixed>|null
     */
    private function buildTaxBreakdown(SalesInvoice $salesInvoice, Collection $items): ?array {
        // Kegagalan snapshot tidak boleh memblokir approve (Q-P3-6).
        return app(DocumentTaxSnapshot::class)->buildOrDescribeFailure(
            $items,
            app(FiscalPeriodService::class)->bookingDate($salesInvoice->date),
            DocumentTaxSnapshot::minorUnitFor($salesInvoice->currency_code),
            'sales_invoice',
            (string) $salesInvoice->getKey(),
        );
    }

    /**
     * Alokasi diskon dokumen, lalu `dpp_amount`/`tax_amount`/`withholding_amount` item dihitung `TaxEngine` dari
     * basis bersih dengan faktor DPP dan tarif versi aturan pada tanggal dokumen (Requirement 12.3-12.4).
     *
     * @param  Collection<int, SalesInvoiceItem>  $items  item yang sudah tersimpan dan di-refresh
     * @param  array<string, TaxRuleVersion>  $taxRules  `resolveTaxRules()`
     * @param  array<string, list<string>>  $itemTaxIds  id pajak terurut per kunci item (pajak majemuk)
     * @return float total dokumen: basis bersih + pajak penambah - pajak potong
     */
    private function applyItemTaxes(array $data, SalesInvoice $salesInvoice, Collection $items, array $taxRules, array $itemTaxIds = []): float {
        $lineRules = app(DocumentTaxRules::class)->lineParameters($taxRules, $this->batchLoadTaxes($data));
        // Faktur (sebagian) dari SO berdiskon persen: nominal = persen x nilai baris faktur, bukan nominal SO penuh yang
        // bisa dikirim klien (keputusan pemilik produk 29 Desember 2026). Disimpan oleh `update()` pemanggil.
        if ($salesInvoice->sales_order_id !== null && $salesInvoice->discount_on !== null && (float) $salesInvoice->discount_rate > 0) {
            $salesInvoice->discount_amount = round(DocumentDiscountCalculator::invoiceDiscountFromRate($salesInvoice, $items, $lineRules, $itemTaxIds), 2);
        }
        $discounts = DocumentDiscountCalculator::invoiceItemDiscounts($salesInvoice, $items, $lineRules, $itemTaxIds);
        $minorUnit = DocumentTaxSnapshot::minorUnitFor($salesInvoice->currency_code);
        $totals    = app(InvoiceItemTaxCalculator::class)->apply(
            $items,
            $discounts,
            app(FiscalPeriodService::class)->bookingDate($data['date'] ?? null),
            $minorUnit,
            false,
            $itemTaxIds,
        );
        if ($salesInvoice->return_against_id !== null) {
            $residual = ReturnTaxResidual::apply($items, 'salesInvoice', 'sales_invoice_id', $minorUnit);
            $totals['tax'] += $residual['tax'];
            $totals['withholding'] += $residual['withholding'];
        }

        // Dibulatkan sama dengan jurnalnya, supaya sisa tagihan bisa dilunasi (CLS-8).
        return round($totals['net'] + $totals['tax'] - $totals['withholding'], $minorUnit);
    }

    private function fillPaymentScheduleRelations(array $data, SalesInvoice $salesInvoice) {
        $data['payment_amount']     = $salesInvoice->amount * ($data['invoice_portion'] / 100);
        $data['currency_code']      = $salesInvoice->currency_code;
        $data['base_currency_code'] = $salesInvoice->base_currency_code;
        $data['exchange_rate']      = $salesInvoice->exchange_rate;
        $data['for_internal']       = $salesInvoice->return_against_id === null ? true : false;
        $data['payment_method_id']  = $data['payment_method']['id'] ?? null;

        return $data;
    }

    public function create(array $data): Model {
        $taxRules = $this->resolveTaxRules($data);

        $data['code'] = FormatingSeries::generate(SalesInvoice::class, $data, true);
        $salesInvoice = SalesInvoice::create($this->fillRelations($data));

        $units           = $this->batchLoadUnits($data);
        $salesOrderItems = $this->batchLoadSalesOrderItems($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item      = $this->fillItemRelations($item, $salesInvoice, $units, $taxRules, $salesOrderItems);
            $itemModel = $salesInvoice->items()->create($item);
            // basic_amount generated column (quantity * price) -- belum terisi di object
            // sampai di-refresh dari DB.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $salesInvoice->update([
            'amount' => $this->applyItemTaxes($data, $salesInvoice, $items, $taxRules, $itemTaxIds),
        ]);
        foreach ($data['payment_schedules'] ?? [] as $payment_schedule) {
            $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $salesInvoice);
            $salesInvoice->paymentSchedules()->create(attributes: [
                ...$payment_schedule,
            ]);
        }

        PaymentTermAmounts::sync($salesInvoice);

        return $salesInvoice;
    }

    /**
     * Aksi atas dokumen cabang lain ditolak sebelum efek apa pun (P3); persetujuan tidak lewat controller dokumen, jadi
     * pemeriksaan ada di service.
     */
    private function assertBranch(Model $salesInvoice): void {
        app(FinanceBranchAccess::class)->assertCanActOn($salesInvoice, 'status', __('finances/salesInvoice.validation.branch_forbidden'));
    }

    /**
     * Keputusan pemilik produk 13 Desember 2026: faktur yang sudah diposting tidak boleh diubah atau diajukan ulang lewat
     * update/submit biasa; hanya draft yang boleh. Status dibaca ulang dengan kunci baris di dalam transaksi pemanggil, jadi
     * update atau submit yang mendahului dan sudah mengubah status tidak ditimpa. Kunci tidak menutup jendela singkat antara
     * commit submit dan perubahan status oleh alur approval (transaksi terpisah). Perubahan atas faktur terkirim hanya lewat amend.
     *
     * @param  string  $messageKey  `update_not_draft` atau `submit_not_draft`
     */
    private function assertDraft(Model $salesInvoice, string $messageKey = 'update_not_draft'): void {
        $locked = SalesInvoice::query()->withoutGlobalScopes()->whereKey($salesInvoice->getKey())->lockForUpdate()->first();
        if ($locked === null || ! in_array(FormStatus::DRAFT, (array) $locked->status, true)) {
            throw ValidationException::withMessages([
                'status' => __("finances/salesInvoice.errors.{$messageKey}"),
            ]);
        }
    }

    public function update(Model $salesInvoice, array $data): Model {
        $this->assertBranch($salesInvoice);
        $this->assertDraft($salesInvoice);
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang. Satu-satunya jalur yang boleh mengganti
        // cabang draft adalah hasil `DerivedDocumentBranch` dari dokumen referensi (keputusan pemilik produk 11 Desember 2026),
        // dinilai di sini oleh service sendiri; tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $derivedBranch = app(DerivedDocumentBranch::class)->forSalesInvoice($data);
        $taxRules      = $this->resolveTaxRules($data);

        $attributes = $this->fillRelations($data, $salesInvoice);
        if ($derivedBranch !== null) {
            $attributes['branch_id'] = $derivedBranch;
        }
        $salesInvoice->fillForUpdate($attributes, true);
        $salesInvoice->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $salesInvoice->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $units           = $this->batchLoadUnits($data);
        $salesOrderItems = $this->batchLoadSalesOrderItems($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $salesInvoice, $units, $taxRules, $salesOrderItems);

            if (Ulid::isValid($item['id'])) {
                $itemModel = $existingItems->get($item['id']);
                if ($itemModel) {
                    $itemModel->fill($item);
                    $itemModel->save();
                } else {
                    $itemModel = $salesInvoice->items()->create($item);
                }
            } else {
                $itemModel = $salesInvoice->items()->create($item);
            }

            // basic_amount generated column -- refresh supaya nilai terbaru (quantity/price
            // baru) terbaca sebelum dialokasikan diskon.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $salesInvoice->fill([
            'amount' => $this->applyItemTaxes($data, $salesInvoice, $items, $taxRules, $itemTaxIds),
        ]);
        $salesInvoice->save();

        // Payload tanpa termin tidak menyentuh termin tersimpan (QA SAL-18).
        if (isset($data['payment_schedules'])) {
            $salesInvoice->paymentSchedules()
                ->whereNotIn('id', array_column($data['payment_schedules'], 'id'))
                ->delete();
            $paymentScheduleIds = collect($data['payment_schedules'])
                ->pluck('id')
                ->filter(fn ($id) => Ulid::isValid((string) $id))
                ->values()
                ->all();
            $existingPaymentSchedules = $salesInvoice->paymentSchedules()
                ->whereIn('id', $paymentScheduleIds)
                ->get()
                ->keyBy('id');
            foreach ($data['payment_schedules'] as $payment_schedule) {
                $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $salesInvoice);
                if (Ulid::isValid($payment_schedule['id'])) {
                    $existingPaymentSchedules->get($payment_schedule['id'])?->update($payment_schedule);

                    continue;
                }
                $salesInvoice->paymentSchedules()->create(attributes: [
                    ...$payment_schedule,
                ]);
            }
        } else {
            // Total dapat berubah; jumlah termin mengikutinya.
            foreach ($salesInvoice->paymentSchedules()->get() as $schedule) {
                $schedule->update([
                    'payment_amount'     => $salesInvoice->amount * ($schedule->invoice_portion / 100),
                    'currency_code'      => $salesInvoice->currency_code,
                    'base_currency_code' => $salesInvoice->base_currency_code,
                    'exchange_rate'      => $salesInvoice->exchange_rate,
                ]);
            }
        }

        PaymentTermAmounts::sync($salesInvoice);

        return $salesInvoice;
    }

    public function submit(Model $salesInvoice): mixed {
        $this->assertBranch($salesInvoice);
        app(InvoiceRateOverride::class)->assertRecorded($salesInvoice);
        // Keputusan pemilik produk 13 Desember 2026: faktur wajib punya customer; buku piutang/utang harus cocok dengan sub-ledger.
        if (blank($salesInvoice->customer_id)) {
            throw ValidationException::withMessages(['customer.id' => __('finances/salesInvoice.errors.customer_required')]);
        }
        $sourceOrderIds = SourceDocumentGuard::invoiceOrderIds($salesInvoice, 'sales');
        $assetLines     = $this->assetLinesOf($salesInvoice);
        // Submit dan persetujuan otomatis satu transaksi: persetujuan yang gagal tidak meninggalkan draft bernomor resmi
        // atau cadangan (QA PUR-7, SAL-18).
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            // Urutan kunci sama dengan persetujuan dan pembatalan: header pesanan (juga untuk retur), dokumen, lalu nomor
            // seri. Semuanya sebelum pembacaan biasa, supaya snapshot MariaDB tidak terbentuk sebelum antre.
            SourceDocumentGuard::lockOrders('sales_orders', $sourceOrderIds);
            $this->lockAssets($assetLines);
            // Pesanan yang batal selagi faktur masih draft tidak boleh menerima faktur (pasangan penahan batal).
            if (! $salesInvoice->return_against_id) {
                SourceDocumentGuard::assertNotVoided('sales_orders', $sourceOrderIds);
            }
            if (! $salesInvoice->return_against_id && SourceDocumentGuard::hasCompletedOrder('sales_orders', $sourceOrderIds, lock: true)) {
                throw SourceDocumentGuard::completedOrderError();
            }
            $this->assertDraft($salesInvoice, 'submit_not_draft');
            SourceDocumentGuard::assertOriginNotCanceled('sales_invoices', $salesInvoice->return_against_id);
            ReturnAgainstItemRules::assertBoundToOrigin($salesInvoice, 'customer_id');
            $this->assertDisposalAccounts($salesInvoice);
            // Draft lama tidak melewati aturan request lagi.
            if (! $salesInvoice->return_against_id && SourceDocumentGuard::hasOtherCurrencyOrder('sales_orders', $sourceOrderIds, $salesInvoice->currency_code)) {
                throw ValidationException::withMessages(['currency.code' => __('core/errors.source_other_currency')]);
            }
            if (! $salesInvoice->return_against_id && SourceDocumentGuard::hasOtherCustomerOrder($sourceOrderIds, $salesInvoice->customer_id)) {
                throw ValidationException::withMessages(['customer.id' => __('core/errors.source_other_customer')]);
            }
            if (! $salesInvoice->return_against_id) {
                $rentals = app(RentalDurationService::class);
                $items   = $salesInvoice->items()->get();
                $rentals->assertDurations($salesInvoice, $items, $rentals->assertPeriodsFree($salesInvoice, $items));
            }
            // Sesudah pemeriksaan sewa; kegagalan sesudah ini menggulung nomornya juga.
            $salesInvoice->update([
                'code' => FormatingSeries::generate(SalesInvoice::class, $salesInvoice),
            ]);

            if ($salesInvoice->paymentSchedules()->count() === 0) {
                $salesInvoice->paymentSchedules()->create([
                    'payment_scheduleable_type' => SalesInvoice::class,
                    'payment_scheduleable_id'   => $salesInvoice->id,
                    'payment_amount'            => $salesInvoice->amount,
                    'invoice_portion'           => 100,
                    'paid_amount'               => 0,
                    'for_internal'              => false,
                    'due_date'                  => app(InvoiceDefaultDueDate::class)->for($salesInvoice->date),
                    'exchange_rate'             => $salesInvoice->exchange_rate ?? 1,
                    'currency_code'             => $salesInvoice->currency_code,
                    'base_currency_code'        => $salesInvoice->base_currency_code,
                    'description'               => InvoiceDefaultDueDate::description($salesInvoice),
                ]);
            } else {
                // check sum of invoice portion must be 100%
                $totalInvoicePortion = $salesInvoice->paymentSchedules()->sum('invoice_portion');
                if ($totalInvoicePortion != 100) {
                    throw ValidationException::withMessages([
                        'invoice_portion' => 'Total invoice portion must be 100%',
                    ]);
                }
            }
            event(new DocumentSubmitted($salesInvoice, $salesInvoice->salesOrder));

            $salesInvoice->checkApproval();
            // `checkApproval` dapat sudah meng-commit tingkat ini.
            while (DB::transactionLevel() > $level) {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack($level);

            throw $e;
        }

        return $salesInvoice;
    }

    public function onApproved(Model $salesInvoice): mixed {
        $this->assertBranch($salesInvoice);
        app(InvoiceRateOverride::class)->assertRecorded($salesInvoice);
        $orderIds   = SourceDocumentGuard::invoiceOrderIds($salesInvoice, 'sales');
        $assetLines = $this->assetLinesOf($salesInvoice);

        // Tanggal pembukuan = tanggal dokumen, bukan saat approve (D-21, disetujui pemilik produk 4 Desember 2026).
        // Satu tanggal untuk jurnal Sales Invoice, event pelepasan aset (bentuk jurnal pelepasan mengikuti tanggal ini),
        // dan pemeriksaan peran withholding, agar semuanya membaca versi profil dan cutover yang sama. Dokumen
        // bertanggal pada periode tertutup ditolak sebelum efek apa pun (hanya bila penegakan periode aktif).
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($salesInvoice->date ?? now());

        DB::beginTransaction();
        try {
            SourceDocumentGuard::lockOrders('sales_orders', $orderIds);
            // Aset dikunci sebelum header faktur mana pun (sama di submit dan pembatalan).
            $this->lockAssets($assetLines);
            $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());
            // Pesanan yang batal selagi faktur masih draft tidak boleh menerima faktur (pasangan penahan batal).
            if (! $salesInvoice->return_against_id) {
                SourceDocumentGuard::assertNotVoided('sales_orders', $orderIds);
            }
            if (! $salesInvoice->return_against_id && SourceDocumentGuard::hasCompletedOrder('sales_orders', $orderIds, lock: true)) {
                throw SourceDocumentGuard::completedOrderError();
            }

            $salesInvoice->load([
                'debitAccount',
                'incomeAccount',
                'salesOrder',
                'returnAgainst',
                'items.returnAgainstItem',
                'items.salesOrderItem',
                'items.asset',
                'items.taxLines',
            ]);

            $returnAgainst = $salesInvoice->returnAgainst;
            $items         = $salesInvoice->items;
            $this->assertDisposalAccounts($salesInvoice);

            // Sebelum efek apa pun: penjualan aset bertanggal sebelum penyusutan terposting terakhirnya ditolak (jurnal
            // pelepasan hanya mengakumulasi sampai tanggal faktur; keputusan pemilik produk 6 Desember 2026).
            $rentalOrderItemIds = SalesInvoiceItem::rentalOrderItemIds($items->pluck('sales_order_item_id'));
            if (! $returnAgainst) {
                Asset::assertNoneCanceled($items->pluck('asset_id'));
                // Baris sewa tidak melepas aset (QA W5B-30), jadi tidak ikut kedua pemeriksaan pelepasan.
                $soldAssetLines = $items->filter(fn (SalesInvoiceItem $item): bool => $item->asset_id !== null && ! \in_array($item->sales_order_item_id, $rentalOrderItemIds, true));
                // Lebih dulu: retur yang belum terposting juga membuat pemeriksaan kuota di bawah gagal dengan pesan lain.
                app(AssetSaleReturnService::class)->assertReturnsPosted($soldAssetLines);
                $this->assertAssetNotInvoicedTwice($salesInvoice, $soldAssetLines);
                $this->assertAssetDepreciationNotAfter($soldAssetLines, $bookingDate);
            }

            // Sebelum efek apa pun: versi aturan harus masih yang berlaku pada tanggal dokumen dan peran withholding
            // harus terpetakan (keputusan pemilik produk 28 November 2026). Gagal di sini membatalkan transaksi.
            app(DocumentTaxRules::class)->assertStoredVersionsCurrent($items, app(FiscalPeriodService::class)->bookingDate($salesInvoice->date));
            app(WithholdingRoleGuard::class)->assertMapped(AccountRole::WithholdingReceivable, (float) $items->sum('withholding_amount'), $bookingDate);

            // Nota kredit yang pasti ditolak menggagalkan persetujuan di sini; pada posting lewat antrean nota kreditnya
            // baru dibuat sesudah persetujuan tersimpan (Finance Fase 4, Requirement 6.1 dan 7.10).
            app(PaymentAllocationService::class)->assertReturnCreditNotRefused($salesInvoice);
            SourceDocumentGuard::assertOriginNotCanceled('sales_invoices', $salesInvoice->return_against_id);
            ReturnAgainstItemRules::assertBoundToOrigin($salesInvoice, 'customer_id');

            // Retur: kunci item faktur asal lalu item SO (urut id) sebelum loop baris, sama dengan pembatalan retur.
            app(ReturnedQuantityRestorer::class)->lockBillingTargets($salesInvoice, 'sales_invoice_items', 'sales_invoice_id', 'sales_order_items', 'sales_order_item_id');
            $minorUnit = DocumentTaxSnapshot::minorUnitFor($salesInvoice->currency_code);
            $residual  = $returnAgainst ? ReturnTaxResidual::apply($items, 'salesInvoice', 'sales_invoice_id', $minorUnit) : null;

            if (! $returnAgainst) {
                $this->assertRateChanges($salesInvoice, $items);
                $this->assertBelowCost($salesInvoice, $items);
                $rentalIds = app(RentalDurationService::class)->assertPeriodsFree($salesInvoice, $items);
                app(RentalDurationService::class)->assertDurations($salesInvoice, $items, $rentalIds);
                $this->assertBillingTolerance($salesInvoice, $items, $rentalIds);
            }

            $basicAmount       = 0;
            $taxAmount         = 0;
            $withholdingAmount = 0;
            $applications      = [];

            foreach ($items as $item) {
                if ($returnAgainst && $item->return_against_item_id) {
                    ReturnAgainstItemRules::assertRemainingOnApprove('sales_invoice_items', $item->return_against_item_id, (float) $item->quantity);
                }
                // `billed_quantity` baris SO bersatuan baris SO, sama dengan qty kirim.
                $orderQty = $item->salesOrderItem ? $this->quantityInOrderUnit($item, $item->salesOrderItem) : 0.0;
                if ($returnAgainst) {
                    // Jejak penerapan tagihan untuk pembatalan retur (B-2): baris SO yang dikurangi, sebesar kuantitas retur.
                    $applications[] = [$item->id, $item->salesOrderItem ? 'order_item' : 'none', $item->salesOrderItem?->id, $orderQty, $orderQty];
                }
                $basicAmount += $item->basic_amount - $item->discount_amount;
                $taxAmount += $item->tax_amount;
                $withholdingAmount += $item->withholding_amount;
                // Baris bebas (tanpa baris SO) tidak mengubah tagihan SO mana pun.
                if ($item->salesOrderItem) {
                    event(new SalesOrderItemBillingChanged(
                        $item->salesOrderItem,
                        $orderQty,
                        $returnAgainst ? 'decrement' : 'increment',
                        $returnAgainst ? $item->returnAgainstItem : null,
                        (float) $item->quantity,
                    ));
                } elseif ($returnAgainst && $item->returnAgainstItem) {
                    // Retur baris bebas: tak ada SO Item, tapi jumlah retur baris asal tetap dicatat.
                    $item->returnAgainstItem->increment('returned_quantity', $item->quantity);
                }

                if ($item->asset_id) {
                    // Asset bebas: cek ulang di bawah lock bahwa masih `active` (bisa berubah sejak validasi), atau sudah dikirim
                    // atas pesanan yang sama dan belum difaktur.
                    if (! $returnAgainst && ! $item->salesOrderItem
                        && ! Asset::where('id', $item->asset_id)->whereJsonContains('status', FormStatus::ACTIVE->value)->lockForUpdate()->exists()
                        && (float) $items->where('asset_id', $item->asset_id)->whereNull('sales_order_item_id')->sum('quantity')
                            > OffSourceItemRules::deliveredUnbilledAssetQuantity($salesInvoice->sales_order_id, $item->asset_id, lock: true) + 0.000001) {
                        throw ValidationException::withMessages(['items' => __('sales/offSource.asset_not_billable')]);
                    }
                    if (! \in_array($item->sales_order_item_id, $rentalOrderItemIds, true)) {
                        // Unit teretur yang ditagih ulang dicadangkan di transaksi ini, sebelum job pelepasan.
                        if (! $returnAgainst && $item->sales_order_item_id) {
                            app(AssetSaleReturnService::class)->resellOnApproval($item, Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($item->asset_id));
                        }
                        // Baris status dibuat di sini agar job antrean yang hilang tetap terlihat dan bisa diulang.
                        GlPostingStatus::create([
                            'referenceable_type' => SalesInvoiceItem::class,
                            'referenceable_id'   => $item->id,
                            'status'             => FormStatus::PENDING,
                        ]);
                        $this->dispatchDisposal($item, $bookingDate);
                    }
                }
            }
            // basic_amount/tax_amount item sudah net (dikurangi discount_amount) sejak
            // create()/update() -- di sini murni sum, bukan alokasi ulang diskon. `$totalAmount` = jumlah kotor
            // (bersih + pajak penambah) yang dibawa ke posting; pajak `withholding` tidak menambah total dan dipotong
            // dari `amount` dokumen (Requirement 12.4), jurnal memetakannya ke peran `withholding_receivable`.
            $totalAmount = $basicAmount + $taxAmount;

            if ($returnAgainst) {
                app(ReturnedQuantityRestorer::class)->recordApplication($salesInvoice, $applications);
            }

            $debitAccount  = $salesInvoice->debitAccount;
            $creditAccount = $salesInvoice->incomeAccount;

            // === GL posting dipindah ke queued Job (pola sama PurchaseInvoiceService) ===
            GlPostingStatus::updateOrCreate(
                ['referenceable_type' => SalesInvoice::class, 'referenceable_id' => $salesInvoice->id],
                ['status' => FormStatus::PENDING, 'retry_count' => 0, 'last_error' => null],
            );
            event(new SalesInvoiceGeneralLedgerPostingRequested(
                $salesInvoice,
                $totalAmount,
                (bool) $returnAgainst,
                $bookingDate,
                $debitAccount?->id,
                $creditAccount?->id,
                Auth::id() === null ? null : (string) Auth::id(),
            ));

            $salesOrder = $salesInvoice->salesOrder;
            if ($salesOrder) {
                event(new DocumentDeliveryStatusRecalculationRequested($salesOrder));
            }

            $salesInvoice->update([
                'amount' => round($totalAmount - $withholdingAmount, $minorUnit),
                'status' => $returnAgainst ? FormStatus::RETURNED : FormStatus::UNPAID,
                // Immutable setelah approve: yang sudah ada tidak pernah dihitung ulang (Requirement 5.3).
                'tax_breakdown' => $salesInvoice->tax_breakdown ?? $this->buildTaxBreakdown($salesInvoice, $items),
            ]);
            if ($residual !== null && array_filter($residual) !== []) {
                PaymentTermAmounts::sync($salesInvoice);
            }

            if ($returnAgainst) {
                // Faktur asal dan barisnya dibaca ulang berkunci: statusnya bisa sudah ditulis transaksi lain.
                $returnAgainst      = SalesInvoice::where('id', $returnAgainst->id)->lockForUpdate()->first();
                $returnedItems      = $returnAgainst->items()->select(['returned_quantity', 'quantity'])->lockForUpdate()->get();
                $countReturnedItems = $returnedItems->sum('returned_quantity');
                $sumQuantity        = $returnedItems->sum('quantity');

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
                        $returnAgainst->outstanding_amount <= 0 ? FormStatus::PAID : FormStatus::PARTIALLY_PAID,
                    );
                } else {
                    $status = $returnAgainst->status;
                }
                event(new SalesInvoiceReturnStatusChanged($returnAgainst, $status));

                // Sakelar pelunasan nyala: retur mengurangi sisa faktur asal (Finance Fase 4, Requirement 6.1; keputusan
                // pemilik produk 4 Desember 2026, R1). Sesudah status retur di atas, sehingga status pembayaran faktur asal
                // mengikuti uang dan kreditnya. Bila posting GL masuk antrean, listener posting yang melakukannya.
                if (app(PaymentAllocationService::class)->autoAllocateCreditNote($salesInvoice->fresh()) !== null) {
                    $returnAgainst->refresh();
                    $salesInvoice->refresh();
                }
            }

            DB::commit();

            return $salesInvoice;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Baris yang akan memposting jurnal pelepasan wajib punya baris akun kategori aset untuk cabang asetnya (QA RT35A-2).
     * Dilewati: baris sewa, aset berharga perolehan 0, dan retur atas asal yang tidak punya jurnal pelepasan.
     *
     * @throws ValidationException
     */
    private function assertDisposalAccounts(Model $salesInvoice): void {
        $lines           = $salesInvoice->items()->whereNotNull('asset_id')->get();
        $rentalOrderRows = SalesInvoiceItem::rentalOrderItemIds($lines->pluck('sales_order_item_id'));
        foreach ($lines as $line) {
            $asset = Asset::withoutGlobalScope('branch')->find($line->asset_id);
            if ($asset === null || (float) $asset->total_asset_cost <= 0 || \in_array($line->sales_order_item_id, $rentalOrderRows, true)) {
                continue;
            }
            if ($salesInvoice->return_against_id !== null && ($line->return_against_item_id === null || ! Journal::query()->withoutGlobalScopes()
                ->where('posting_key', "{$asset->getMorphClass()}:{$asset->id}:" . AssetDisposalRule::purpose((string) $line->return_against_item_id))
                ->exists())) {
                continue;
            }
            $asset->assertCategoryAccounts();
            if ($salesInvoice->return_against_id === null) {
                $this->assertDisposalAccountColumns($salesInvoice, $line, $asset);
            }
        }
    }

    /**
     * Kolom akun yang akan dipakai jurnal pelepasan: kosong dan tidak dipetakan Posting Profile ditolak sebelum job dikirim
     * (juga saat pengajuan). Retur membalik jurnal asal; sisanya dijaga `dispatchDisposal`.
     */
    private function assertDisposalAccountColumns(Model $salesInvoice, SalesInvoiceItem $line, Asset $asset): void {
        $bookingDate = app(FiscalPeriodService::class)->bookingDate($salesInvoice->date ?? now());
        $ratio       = (float) $line->quantity / max(1.0, (float) $asset->asset_quantity);
        $accumulated = $asset->accumulatedDepreciation($bookingDate) * $ratio;
        $proceeds    = ((float) $line->basic_amount - (float) $line->discount_amount) * (float) ($salesInvoice->exchange_rate ?: 1);
        $needed      = array_filter([
            'fixed_asset_account_id'              => AccountRole::FixedAsset,
            'accumulated_depreciation_account_id' => $accumulated > 0 ? AccountRole::AccumulatedDepreciation : null,
            'gain_loss_disposal_account_id'       => abs($proceeds + $accumulated - (float) $asset->total_asset_cost * $ratio) >= 0.005 ? AccountRole::GainLossDisposal : null,
        ]);
        $row      = $asset->assetCategory?->accounts()->where('branch_id', $asset->branch()?->id)->first();
        $resolver = app(AccountRoleResolver::class);
        foreach ($needed as $column => $role) {
            if (! $row?->getAttribute($column) && ! $resolver->isMappedOnProfile($role, $bookingDate)) {
                $asset->assertCategoryAccounts($column);
            }
        }
    }

    /** Akun yang tidak bisa di-resolve (kolom kategori kosong dan profil tidak memetakannya) dijawab 422, bukan 500. */
    private function dispatchDisposal(SalesInvoiceItem $line, CarbonInterface $bookingDate): void {
        try {
            event(new AssetSoldViaInvoice($line, $bookingDate, Auth::id() === null ? null : (string) Auth::id()));
        } catch (UnresolvedAccountRoleException $e) {
            $column = [
                AccountRole::FixedAsset->value              => 'fixed_asset_account_id',
                AccountRole::AccumulatedDepreciation->value => 'accumulated_depreciation_account_id',
                AccountRole::GainLossDisposal->value        => 'gain_loss_disposal_account_id',
            ][$e->role] ?? null;
            if ($column !== null) {
                Asset::withoutGlobalScope('branch')->findOrFail($line->asset_id)->assertCategoryAccounts($column);
            }

            throw $e->toValidationException();
        }
    }

    /**
     * Kuantitas aset yang sudah difakturkan jual ditambah faktur ini tidak boleh melebihi kuantitas aset (QA W5B-32):
     * tiap faktur memposting pelepasan sendiri. Retur hanya mengurangi hitungan bila pembalikan pelepasannya `posted`;
     * baris sewa tidak dihitung. Pemanggil sudah mengunci aset (`lockAssets`), sehingga header faktur lain cukup dibaca
     * dengan shared lock.
     *
     * @param  Collection<int, SalesInvoiceItem>  $lines
     * @param  bool  $adding  false saat retur dibatalkan: faktur asalnya sudah ikut terhitung, jadi hanya aset `$lines` yang diperiksa
     */
    private function assertAssetNotInvoicedTwice(SalesInvoice $salesInvoice, Collection $lines, bool $adding = true): void {
        if ($lines->isEmpty()) {
            return;
        }

        $assets = Asset::withoutGlobalScope('branch')->whereIn('id', $lines->pluck('asset_id')->unique())->get()->keyBy('id');
        // Baris dan header dibaca berkunci terpisah: subquery `whereHas` tidak ikut terkunci dan membaca snapshot lama.
        $others = SalesInvoiceItem::query()
            ->whereIn('asset_id', $assets->keys())
            ->where('sales_invoice_id', '!=', $salesInvoice->id)
            ->orderBy('id')
            ->sharedLock()
            ->get();
        $approved = DB::table('sales_invoices')
            ->whereIn('id', $others->pluck('sales_invoice_id')->unique())
            ->whereNull('deleted_at')
            ->whereNull('canceled_at')
            ->whereNull('return_against_id')
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'status'])
            ->filter(fn (object $invoice): bool => array_intersect((array) json_decode((string) $invoice->status, true), [
                FormStatus::UNPAID->value, FormStatus::OVERDUE->value, FormStatus::PARTIALLY_PAID->value, FormStatus::PAID->value,
            ]) !== [])
            ->pluck('id');
        $rentalOrderItemIds = SalesInvoiceItem::rentalOrderItemIds($others->pluck('sales_order_item_id'));
        $billed             = $others->filter(fn (SalesInvoiceItem $item): bool => $approved->contains($item->sales_invoice_id) && ! \in_array($item->sales_order_item_id, $rentalOrderItemIds, true));
        $reversed           = $this->reversedDisposalLines($others->whereIn('return_against_item_id', $billed->modelKeys()));

        foreach ($lines->groupBy('asset_id') as $assetId => $assetLines) {
            $total = (float) $billed->where('asset_id', $assetId)->sum('quantity')
                - (float) $reversed->where('asset_id', $assetId)->sum('quantity')
                + ($adding ? (float) $assetLines->sum('quantity') : 0.0);
            if ($total > (float) $assets->get($assetId)?->asset_quantity + 0.000001) {
                throw ValidationException::withMessages(['items' => __('finances/salesInvoice.validation.asset_already_invoiced')]);
            }
        }
    }

    /**
     * Baris retur yang pembalikan pelepasannya sudah terposting.
     *
     * @param  Collection<int, SalesInvoiceItem>  $lines
     * @return Collection<int, SalesInvoiceItem>
     */
    private function reversedDisposalLines(Collection $lines): Collection {
        $posted = GlPostingStatus::query()
            ->where('referenceable_type', SalesInvoiceItem::class)
            ->whereIn('referenceable_id', $lines->pluck('id'))
            ->where('status', FormStatus::POSTED->value)
            ->sharedLock()
            ->pluck('referenceable_id');

        return $lines->whereIn('id', $posted->all())->values();
    }

    /**
     * Tolak approve bila aset yang dijual punya jadwal penyusutan terposting bertanggal sesudah tanggal pembukuan faktur.
     * Dipanggil di titik approve (sebelum efek apa pun, juga pada mode antrean); listener pelepasan memegang pemeriksaan
     * yang sama sebagai penjaga terakhir.
     *
     * @param  iterable<SalesInvoiceItem>  $items
     *
     * @throws ValidationException
     */
    private function assertAssetDepreciationNotAfter(iterable $items, CarbonInterface $bookingDate): void {
        foreach ($items as $item) {
            if (! $item->asset_id || ! $item->asset) {
                continue;
            }

            $latest = $item->asset->latestPostedDepreciationDateAfter($bookingDate);
            if ($latest !== null) {
                throw ValidationException::withMessages(['date' => __('finances/journal.errors.asset_depreciation_later', [
                    'asset'             => $item->asset->asset_name ?? $item->asset->getKey(),
                    'depreciation_date' => $latest,
                    'date'              => app(FiscalPeriodService::class)->businessDay($bookingDate),
                ])]);
            }
        }
    }

    /** @param  list<string>  $rentalIds  baris SO sewa: kuantitas dibatasi per faktur, periode sudah dijaga `assertPeriodsFree()` */
    private function assertBillingTolerance(SalesInvoice $salesInvoice, $items, array $rentalIds = []): void {
        $tolerance = SalesSetting::current()->over_billing_tolerance_percent;
        if ($tolerance === null) {
            return;
        }

        $groupedItems = $items->filter(fn ($item) => $item->sales_order_item_id)->groupBy('sales_order_item_id');
        if ($groupedItems->isEmpty()) {
            return;
        }

        $sourceItems = SalesOrderItem::query()
            ->with('salesOrder:id,exchange_rate,currency_code')
            ->whereIn('id', $groupedItems->keys())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $calculator = app(ToleranceCalculator::class);
        // Mata uang sama dengan SO: nilai dibandingkan apa adanya dalam mata uang dokumen (tanpa kurs).
        $currencies = app(CurrencyMatcher::class);
        $sourceInfo = [];
        foreach ($sourceItems as $sourceId => $source) {
            $sourceInfo[$sourceId] = [
                'currency'           => $source->salesOrder?->currency_code,
                'exchange_rate'      => (float) ($source->exchange_rate ?: ($source->salesOrder?->exchange_rate ?: 1)),
                'in_source_currency' => $currencies->same($source->salesOrder?->currency_code, $salesInvoice->currency_code),
            ];
        }
        $billedValues = app(InvoiceBilledValueResolver::class)->billedValues(
            SalesInvoiceItem::class,
            'salesInvoice',
            'sales_order_item_id',
            $sourceInfo,
            $salesInvoice->id,
            lock: true,
        );

        foreach ($groupedItems as $sourceId => $invoiceItems) {
            $source = $sourceItems->get($sourceId);
            if (! $source) {
                continue;
            }

            $requestedQuantity = (float) $invoiceItems->sum(fn ($item) => $this->quantityInOrderUnit($item, $source));
            $inSourceCurrency  = $sourceInfo[$sourceId]['in_source_currency'];
            $requestedValue    = (float) $invoiceItems->sum(fn ($item) => ($item->basic_amount - $item->discount_amount) * ($inSourceCurrency ? 1 : (float) ($salesInvoice->exchange_rate ?: 1)));
            $sourceValue       = $inSourceCurrency
                ? (float) $source->basic_amount - (float) $source->discount_amount
                : (float) $source->basic_amount_base_currency;
            $alreadyBilledValue = (float) ($billedValues[$sourceId] ?? 0);
            $isRent             = \in_array($sourceId, $rentalIds, true);
            $billedQuantity     = $isRent ? 0.0 : (float) $source->billed_quantity;

            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, $billedQuantity, $tolerance)) {
                throw ValidationException::withMessages([
                    'items' => __('finances/salesInvoice.validation.over_billing_tolerance_exceeded', [
                        'remaining' => max(0, (float) $source->quantity - $billedQuantity),
                        'tolerance' => $tolerance,
                    ]),
                ]);
            }

            if (! $isRent && $calculator->exceedsValue($requestedValue, $sourceValue, $alreadyBilledValue, $tolerance)) {
                throw ValidationException::withMessages([
                    'items' => __('finances/salesInvoice.validation.over_billing_value_tolerance_exceeded', [
                        'remaining' => round(max(0, $sourceValue - $alreadyBilledValue), 2),
                        'tolerance' => $tolerance,
                    ]),
                ]);
            }
        }
    }

    private function quantityInOrderUnit(SalesInvoiceItem $item, SalesOrderItem $orderItem): float {
        return (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) ($orderItem->conversion_factor ?: 1);
    }

    private function assertRateChanges(SalesInvoice $salesInvoice, Collection $items): void {
        $action = SalesSetting::current()->rate_change_action;
        if ($action === 'none') {
            return;
        }

        $groupedItems = $items->filter(fn ($item) => $item->sales_order_item_id)->groupBy('sales_order_item_id');
        $sourceItems  = $groupedItems->isEmpty()
            ? collect()
            : SalesOrderItem::query()
                ->with('salesOrder:id,exchange_rate,currency_code,is_rent')
                ->whereIn('id', $groupedItems->keys())
                ->orderBy('id')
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
                // Harga baris sewa adalah nilai sekian hari; yang dibandingkan tarif bulanannya (27 Desember 2026).
                $price = $source->salesOrder?->is_rent
                    ? app(RentalDurationService::class)->impliedMonthlyRate($source, (float) $item->price, (int) $item->rental_duration_days, $item->rental_billed_from, $item->rental_billed_until ?? Carbon::parse($salesInvoice->date))
                    : (float) $item->price;
                if (! $comparator->hasChanged(
                    (float) $source->price,
                    (float) ($source->salesOrder?->exchange_rate ?: 1),
                    (float) ($source->conversion_factor ?: 1),
                    $price,
                    (float) ($salesInvoice->exchange_rate ?: 1),
                    (float) ($item->conversion_factor ?: 1),
                    $currencies->same($source->salesOrder?->currency_code, $salesInvoice->currency_code),
                )) {
                    continue;
                }

                $message = __('finances/salesInvoice.validation.rate_changed', [
                    'source'   => $source->price,
                    'document' => $price,
                ]);
                if ($action === 'stop') {
                    throw ValidationException::withMessages(['items' => $message]);
                }
                $warnings[] = $message;
            }
        }

        $this->flashPriceWarnings($warnings);
    }

    private function assertBelowCost(SalesInvoice $salesInvoice, Collection $items): void {
        $action = SalesSetting::current()->below_cost_action;
        if ($action === 'none') {
            return;
        }

        $sourceIds   = $items->filter(fn ($item) => $item->sales_order_item_id)->pluck('sales_order_item_id')->unique();
        $sourceItems = $sourceIds->isEmpty()
            ? collect()
            : SalesOrderItem::query()->whereIn('id', $sourceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $eligibleItems = $items->filter(fn ($item) => $item->item_id && ! $item->asset_id && $sourceItems->get($item->sales_order_item_id)?->source_warehouse_id);
        if ($eligibleItems->isEmpty()) {
            return;
        }

        $variants = ItemVariant::query()
            ->whereIn('id', $eligibleItems->pluck('item_id')->unique())
            ->where('is_stock_item', true)
            ->get()
            ->keyBy('id');
        $eligibleItems = $eligibleItems->filter(fn ($item) => $variants->has($item->item_id));
        if ($eligibleItems->isEmpty()) {
            return;
        }

        $warehouseIds = $eligibleItems->map(fn ($item) => $sourceItems->get($item->sales_order_item_id)?->source_warehouse_id)->filter()->unique();
        $stocks       = Stock::query()
            ->whereIn('item_variant_id', $eligibleItems->pluck('item_id')->unique())
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Stock $stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");
        $warnings   = [];
        $canSeeCost = PermissionChecker::forUser(request())->satisfies(Stock::VALUATION_RATE_VISIBILITY);

        foreach ($eligibleItems as $item) {
            $source = $sourceItems->get($item->sales_order_item_id);
            $stock  = $stocks->get("{$item->item_id}-{$source->source_warehouse_id}");
            if (! $stock || $stock->valuation_rate <= 0) {
                continue;
            }

            $quantity     = max((float) $item->quantity, 0.0000001);
            $unitFactor   = max((float) ($item->conversion_factor ?: 1), 0.0000001);
            $stockFactor  = max((float) ($stock->conversion_factor ?: 1), 0.0000001);
            $netSalesRate = (($item->basic_amount - $item->discount_amount) / $quantity)
                * (float) ($salesInvoice->exchange_rate ?: 1)
                / $unitFactor;
            $valuationRate = (float) $stock->valuation_rate / $stockFactor;
            if ($netSalesRate + 0.000001 >= $valuationRate) {
                continue;
            }

            // HPP (valuation rate) hanya boleh dilihat pemegang izin write/create StockEntry.
            $message = $canSeeCost
                ? __('finances/salesInvoice.validation.below_cost', [
                    'sales' => $netSalesRate,
                    'cost'  => $valuationRate,
                ])
                : __('finances/salesInvoice.validation.below_cost_hidden', ['sales' => $netSalesRate]);
            if ($action === 'stop') {
                throw ValidationException::withMessages(['items' => $message]);
            }
            $warnings[] = $message;
        }

        $this->flashPriceWarnings($warnings);
    }

    /** @param list<string> $warnings */
    private function flashPriceWarnings(array $warnings): void {
        if ($warnings === [] || ! request()->hasSession()) {
            return;
        }

        $existingWarnings = request()->session()->get('priceWarnings', []);
        request()->session()->flash('priceWarnings', array_values(array_unique([...$existingWarnings, ...$warnings])));
    }

    public function onRejected(Model $salesInvoice): mixed {
        $this->assertBranch($salesInvoice);
        DB::transaction(function () use ($salesInvoice): void {
            $salesInvoice->update([
                'status' => FormStatus::REJECTED,
            ]);
            // Termin otomatis yang belum tersentuh dibuang agar pengajuan ulang menghitung dari tanggal faktur terbaru.
            app(InvoiceDefaultDueDate::class)->discardUntouched($salesInvoice);
        });

        return $salesInvoice;
    }

    /**
     * Header pesanan lalu aset dikunci `Controller::cancel` sebelum baris dokumen (urutan yang sama dengan persetujuan).
     *
     * @return list<QueryBuilder>
     */
    public function cancelLockQuery(SalesInvoice $salesInvoice): array {
        return [
            SourceDocumentGuard::orderLockQuery('sales_orders', SourceDocumentGuard::invoiceOrderIds($salesInvoice, 'sales')),
            DB::table('assets')->whereIn('id', $this->assetLinesOf($salesInvoice)->pluck('asset_id')->unique()->sort()->values()->all())->orderBy('id')->select('id'),
        ];
    }

    public function cancel(Model $salesInvoice): mixed {
        $this->assertBranch($salesInvoice);
        $orderIds = SourceDocumentGuard::invoiceOrderIds($salesInvoice, 'sales');
        DB::transaction(function () use ($salesInvoice, $orderIds): void {
            $assetLines = $this->assetLinesOf($salesInvoice);
            ApprovalInstance::lockForDocument($salesInvoice);
            SourceDocumentGuard::lockOrders('sales_orders', $orderIds);

            // Kunci baris aset (urut id agar tidak deadlock) sebelum membaca status apa pun: handler posting pelepasan
            // mengunci aset yang sama, sehingga cancel dan posting berjalan bergantian, bukan bersamaan.
            $this->lockAssets($assetLines);

            $this->assertNoApprovedAssetDelivery($salesInvoice, $assetLines);

            // Faktur dengan alokasi pembayaran aktif tidak dibatalkan (Finance Fase 4, Task 6): batalkan pembayarannya dulu.
            // Diletakkan tepat sebelum update agar urutan kunci (header SO, aset, lalu faktur) tidak berubah.
            // Nota kredit milik retur yang dibatalkan dibalik lebih dulu (keputusan 4 Desember 2026, D1).
            // Urutan kunci sama dengan persetujuan: header SO (di atas), aset, retur dan faktur asal, item faktur asal, item SO.
            app(PaymentAllocationService::class)->lockReturnDocuments($salesInvoice);
            SourceDocumentGuard::assertNoActiveReturn('sales_invoices', $salesInvoice->getKey());
            // Retur dibatalkan: pelepasan aset yang sudah dibalik dipulihkan; dibaca sebelum statusnya menjadi `skipped`.
            $reversedLines = $salesInvoice->return_against_id ? $this->reversedDisposalLines($assetLines) : new Collection;
            $assetReturns  = app(AssetSaleReturnService::class);
            $this->assertAssetNotInvoicedTwice($salesInvoice, $reversedLines, adding: false);
            $assetReturns->assertCanRevert($reversedLines);
            app(ReturnedQuantityRestorer::class)->lockBillingTargets($salesInvoice, 'sales_invoice_items', 'sales_invoice_id', 'sales_order_items', 'sales_order_item_id');
            // Pembalikan tagihan SO/PO yang melewati toleransi kelebihan tagih ditolak sebelum penulisan apa pun (8 Desember 2026).
            app(ReturnedQuantityRestorer::class)->assertCancelWithinBillingTolerance($salesInvoice, 'sales_invoice_items', 'sales_invoice_id', 'sales_order_items', 'sales_order_item_id', SalesSetting::current()->over_billing_tolerance_percent);
            // Nilai tagihan baris SO yang melewati toleransi sesudah pembatalan juga ditolak (12 Desember 2026), sebelum penulisan apa pun.
            app(ReturnedQuantityRestorer::class)->assertCancelWithinBillingValue(
                $salesInvoice,
                'sales_invoice_items',
                'sales_invoice_id',
                'sales_order_items',
                'sales_order_item_id',
                SalesInvoiceItem::class,
                'salesInvoice',
                SalesOrderItem::class,
                static function (SalesOrderItem $source): array {
                    $source->loadMissing('salesOrder:id,exchange_rate,currency_code');

                    return [
                        'currency'      => $source->salesOrder?->currency_code,
                        'exchange_rate' => (float) ($source->exchange_rate ?: ($source->salesOrder?->exchange_rate ?: 1)),
                        'value_source'  => (float) $source->basic_amount - (float) $source->discount_amount,
                        'value_base'    => (float) $source->basic_amount_base_currency,
                    ];
                },
                SalesSetting::current()->over_billing_tolerance_percent,
            );
            // Membatalkan nota kredit menghidupkan lagi periode faktur asal: tolak bila periodenya sudah ditagih ulang.
            if ($salesInvoice->return_against_id && $salesInvoice->returnAgainst) {
                $creditedIds = $salesInvoice->items()->pluck('return_against_item_id')->filter()->all();
                app(RentalDurationService::class)->assertPeriodsFree(
                    $salesInvoice->returnAgainst,
                    $salesInvoice->returnAgainst->items()->whereIn('id', $creditedIds)->whereColumn('returned_quantity', '>=', 'quantity')->get(),
                );
            }
            app(PaymentAllocationService::class)->reverseReturnCredits($salesInvoice);
            app(PaymentAllocationService::class)->assertDocumentNotAllocated($salesInvoice);

            // Retur yang dibatalkan mengembalikan kuantitas teretur dan tagihan SO baris faktur asal (dan status pembayarannya), setelah
            // semua pemeriksaan penolakan di atas lolos.
            if (app(ReturnedQuantityRestorer::class)->restoreOnCancel($salesInvoice, 'sales_invoice_items', 'sales_invoice_id', 'sales_order_items', 'sales_order_item_id')
                && $salesInvoice->salesOrder) {
                event(new DocumentDeliveryStatusRecalculationRequested($salesInvoice->salesOrder));
            }

            // Sebelum status berubah: hanya faktur yang pernah disetujui yang menaikkan `billed_quantity`.
            $this->restoreInvoiceBilling($salesInvoice, $orderIds);

            $salesInvoice->update([
                'status' => FormStatus::CANCELED,
            ]);

            $this->voidAssetDisposalJournals($assetLines);
            $reversedLines->each(fn (SalesInvoiceItem $line) => $assetReturns->resell($line, Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($line->asset_id), (float) $line->quantity));
            // Juga bila job pelepasannya belum jalan atau gagal: cadangannya dibuat saat persetujuan.
            // Dibaca ulang berkunci: persetujuan bisa commit selagi pembatalan menunggu kunci aset.
            SalesInvoiceItem::query()->whereKey($assetLines->modelKeys())->where('resold_quantity', '>', 0)->lockForUpdate()->get()
                ->each(function (SalesInvoiceItem $line) use ($assetReturns): void {
                    $assetReturns->release($line, Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($line->asset_id), $line->resold_quantity);
                    $line->forceFill(['resold_quantity' => 0])->save();
                });
            // Aset terlepas lagi: hentikan penyusutan dan balik bulan yang dikejar sejak retur.
            foreach (Asset::withoutGlobalScope('branch')->whereIn('id', $reversedLines->pluck('asset_id'))->orderBy('id')->lockForUpdate()->get() as $asset) {
                if ($asset->isFullySold()) {
                    try {
                        $asset->reverseDepreciationPostedSince(Carbon::parse($reversedLines->where('asset_id', $asset->id)->min('processed_at')));
                    } catch (ClosedPeriodException $e) {
                        throw ValidationException::withMessages(['date' => __('finances/salesInvoice.validation.return_cancel_period_closed', ['reason' => $e->getMessage()])]);
                    }
                    $asset->deleteUnpostedDepreciationSchedules();
                }
            }
            $this->restoreDisposedAssetStatus($salesInvoice, $assetLines);
            $this->restoreAssetDepreciationSchedules($salesInvoice, $assetLines);
        });

        return $salesInvoice;
    }

    /**
     * Pembatalan faktur biasa mengembalikan `billed_quantity` baris SO yang dinaikkan saat approve, dikurangi bagian yang
     * sudah dibalik retur, lalu status SO dihitung ulang. Header SO sudah dikunci pemanggil (`SourceDocumentGuard`).
     *
     * @param  array<int, ?string>  $orderIds
     */
    private function restoreInvoiceBilling(SalesInvoice $salesInvoice, array $orderIds): void {
        if ($salesInvoice->return_against_id) {
            return;
        }
        $status = (array) json_decode((string) DB::table('sales_invoices')->where('id', $salesInvoice->id)->lockForUpdate()->value('status'), true);
        if (! array_intersect($status, [FormStatus::UNPAID->value, FormStatus::OVERDUE->value])) {
            return;
        }

        $lines = $salesInvoice->items()->whereNotNull('sales_order_item_id')->get();
        if ($lines->isEmpty()) {
            return;
        }
        $orderItems = SalesOrderItem::query()->whereIn('id', $lines->pluck('sales_order_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($lines as $line) {
            $orderItem = $orderItems->get($line->sales_order_item_id);
            if ($orderItem) {
                $unbilled = max(0.0, (float) $line->quantity - (float) $line->returned_quantity);
                DerivedQuantity::add($orderItem, 'billed_quantity', -$unbilled * (float) ($line->conversion_factor ?: 1) / (float) ($orderItem->conversion_factor ?: 1));
            }
        }
        foreach (SalesOrder::query()->whereIn('id', array_filter($orderIds))->get() as $salesOrder) {
            event(new DocumentDeliveryStatusRecalculationRequested($salesOrder));
        }
    }

    /**
     * Baris aset dari Sales Order boleh dibatalkan walau Delivery Note-nya berlaku: aset tetap terjual oleh pengiriman, dan
     * pembatalan Delivery Note menunggu fakturnya batal (spec asset-cancel-and-purchase-return 3).
     *
     * Baris aset bebas (tanpa Sales Order) tetap ditolak selama ada pengiriman penjualan yang berlaku (bukan batal, retur,
     * atau sewa), karena pengirimannya tidak bisa ditelusuri dari faktur. Penanda "sudah terkirim" adalah
     * `delivery_note_items.processed_at` (diisi `MarkAssetSoldFromDelivery` saat `sold_quantity` bertambah). Aset non-bulk:
     * pengiriman mana pun memblokir. Aset bulk: hanya bila ada pengiriman tanpa Sales Order dan total qty terkirim melebihi
     * qty aset dikurangi qty baris faktur ini (sebagian unit faktur ini pasti sudah terkirim). Tidak mengubah data apa pun.
     *
     * @param  Collection<int, SalesInvoiceItem>  $assetLines
     */
    private function assertNoApprovedAssetDelivery(Model $salesInvoice, Collection $assetLines): void {
        if ($salesInvoice->return_against_id !== null) {
            return;
        }

        $assetLines = $assetLines->whereNull('sales_order_item_id');
        $assetIds   = $assetLines->pluck('asset_id')->unique()->all();
        if ($assetIds === []) {
            return;
        }

        // Baris yang seluruh qty-nya penagihan ulang: pembatalannya melepas unit itu lagi, jadi tidak diperiksa.
        $assetLines = $assetLines
            ->map(fn (SalesInvoiceItem $line): SalesInvoiceItem => (clone $line)->forceFill(['quantity' => (float) $line->quantity - (float) $line->resold_quantity]))
            ->filter(fn (SalesInvoiceItem $line): bool => $line->quantity > 0.000001);
        if ($assetLines->isEmpty()) {
            return;
        }

        $delivered = DeliveryNoteItem::query()
            ->whereIn('asset_id', $assetIds)
            ->whereNotNull('processed_at')
            // Unit yang sudah diretur seluruhnya tidak lagi "terkirim".
            ->whereColumn('returned_quantity', '<', 'quantity')
            ->whereHas('deliveryNote', fn ($query) => $query
                ->whereNull('canceled_at')
                ->whereNull('return_against_id'))
            ->with('referenceable.salesOrder')
            ->get()
            ->reject(fn (DeliveryNoteItem $item): bool => $item->referenceable instanceof SalesOrderItem
                && (bool) ($item->referenceable->salesOrder?->is_rent ?? false));

        if ($delivered->isEmpty()) {
            return;
        }

        $assets = Asset::withoutGlobalScope('branch')->whereIn('id', $assetIds)->get()->keyBy('id');

        foreach ($assetLines->groupBy('asset_id') as $assetId => $lines) {
            $items = $delivered->where('asset_id', $assetId);
            if ($items->isEmpty()) {
                continue;
            }

            $asset = $assets->get($assetId);
            if (! (bool) $asset?->allow_bulk_quantity
                || ($items->contains(fn (DeliveryNoteItem $item): bool => ! ($item->referenceable instanceof SalesOrderItem))
                    && (float) $items->sum('quantity') > (float) $asset->asset_quantity - (float) $lines->sum('quantity') + 0.000001)) {
                throw ValidationException::withMessages(['asset' => __('finances/salesInvoice.validation.asset_already_delivered')]);
            }
        }
    }

    /**
     * Pulihkan jadwal penyusutan aset baris invoice yang dihentikan saat aset terjual habis (kebalikan penghentian di
     * `PostAssetDisposalGainLoss`/`Asset::addSoldQuantity`). Hanya bila aset tidak lagi terjual habis (jurnal pelepasan
     * lain atau `sold_quantity`) dan tidak berstatus scrap (jadwal aset scrap sengaja dihentikan dan tidak dipulihkan).
     * Jadwal yang sudah terposting tidak pernah dihapus sehingga tidak tersentuh. Idempoten, dan harus dipanggil setelah
     * status posting baris ditandai `skipped`.
     *
     * @param  Collection<int, SalesInvoiceItem>  $assetLines
     */
    private function restoreAssetDepreciationSchedules(Model $salesInvoice, Collection $assetLines): void {
        if ($salesInvoice->return_against_id !== null) {
            return;
        }

        $assetIds = $assetLines->pluck('asset_id')->unique()->all();

        foreach (Asset::withoutGlobalScope('branch')->whereIn('id', $assetIds)->get() as $asset) {
            if ($asset->isFullySold() || \in_array(FormStatus::SCRAPPED, (array) $asset->status, true)) {
                continue;
            }

            $asset->restoreStoppedDepreciation();
        }
    }

    /**
     * Delivery Note yang dibatalkan lebih dulu membiarkan status terjual selama jurnal pelepasan faktur masih berlaku. Sesudah
     * jurnal itu di-void, status dipulihkan di sini (jalur yang sama dengan batal Delivery Note).
     *
     * @param  Collection<int, SalesInvoiceItem>  $assetLines
     */
    private function restoreDisposedAssetStatus(Model $salesInvoice, Collection $assetLines): void {
        if ($salesInvoice->return_against_id !== null) {
            return;
        }

        foreach (Asset::withoutGlobalScope('branch')->whereIn('id', $assetLines->pluck('asset_id')->unique()->all())->orderBy('id')->lockForUpdate()->get() as $asset) {
            $statuses = (array) $asset->status;
            $sold     = \in_array(FormStatus::SOLD, $statuses, true);
            // Hanya status yang sudah basi: tidak ada lagi yang terjual, atau "terjual habis" padahal masih ada unit tersedia.
            // Sisanya yang sedang disewa semua tetap `sold` beserta `disposal_date`-nya.
            $stale = ((float) $asset->sold_quantity <= 0 && ($sold || \in_array(FormStatus::PARTIALLY_SOLD, $statuses, true)))
                || ($sold && $asset->available_quantity > 0);
            if ($stale && ! $asset->isFullySold()) {
                $asset->reduceSoldQuantity(0);
            }
        }
    }

    /**
     * Kunci baris Asset milik baris invoice, urut id agar dua pembatalan bersamaan tidak saling menunggu (deadlock).
     *
     * @param  Collection<int, SalesInvoiceItem>  $assetLines
     */
    private function lockAssets(Collection $assetLines): void {
        $assetIds = $assetLines->pluck('asset_id')->unique()->sort()->values()->all();
        if ($assetIds === []) {
            return;
        }

        Asset::withoutGlobalScope('branch')->whereIn('id', $assetIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** @return Collection<int, SalesInvoiceItem> */
    private function assetLinesOf(Model $salesInvoice): Collection {
        return SalesInvoiceItem::query()
            ->where('sales_invoice_id', $salesInvoice->getKey())
            ->whereNotNull('asset_id')
            ->get(['id', 'asset_id', 'quantity', 'sales_order_item_id', 'return_against_item_id', 'processed_at', 'resold_quantity']);
    }

    /**
     * Jurnal pelepasan aset (`disposal:{sales_invoice_item_id}`) bersumber dari aset, bukan dari Sales Invoice, sehingga
     * tidak ikut di-void oleh hook pembatalan `Submitable` (yang hanya menyentuh jurnal ber-sumber dokumen yang dibatalkan).
     * Di sini baris GL-nya di-soft-delete dan jurnalnya ditandai `voided` dengan cara yang sama seperti jurnal Sales Invoice
     * sendiri, terbatas pada baris invoice ini. Idempoten: jurnal yang sudah `voided` tidak diproses ulang.
     *
     * @param  Collection<int, SalesInvoiceItem>  $lines
     */
    private function voidAssetDisposalJournals(Collection $lines): void {
        if ($lines->isEmpty()) {
            return;
        }

        $this->markAssetDisposalPostingSkipped($lines);

        // Jurnal pelepasan dan jurnal pembaliknya (JournalReversalService: key `<asli>:reversal`, `reverses_journal_id`)
        // sama-sama di-void agar GL tidak menyisakan kebalikan pelepasan saja.
        $keys = $lines
            ->map(fn (SalesInvoiceItem $line): string => (new Asset)->getMorphClass() . ":{$line->asset_id}:disposal:{$line->id}")
            ->all();

        $originalIds = Journal::query()->withoutGlobalScopes()->whereIn('posting_key', $keys)->pluck('id');

        $journalIds = Journal::query()->withoutGlobalScopes()
            ->where(function ($query) use ($keys, $originalIds): void {
                $query->whereIn('posting_key', [...$keys, ...array_map(fn (string $key): string => $key . ':' . JournalReversalService::REVERSAL_PURPOSE, $keys)])
                    ->orWhereIn('reverses_journal_id', $originalIds);
            })
            ->whereIn('status', [JournalStatus::Posted->value, JournalStatus::Reversed->value])
            ->pluck('id');

        if ($journalIds->isEmpty()) {
            return;
        }

        // Finance Fase 5 (Requirement 3.5): proyeksi saldo dikurangi dalam transaksi yang sama.
        app(AccountBalanceProjector::class)->void(
            fn () => Journal::query()->withoutGlobalScopes()->whereIn('id', $journalIds)->whereIn('status', [JournalStatus::Posted->value, JournalStatus::Reversed->value]),
            null,
            function () use ($journalIds): void {
                GeneralLedger::query()->whereIn('journal_id', $journalIds)->update(['deleted_at' => now()]);
                Journal::query()->withoutGlobalScopes()->whereIn('id', $journalIds)->update(['status' => JournalStatus::Voided->value]);
            },
        );
    }

    /**
     * Tandai status posting baris aset sebagai `skipped` (tidak aktif), konvensi dokumen dibatalkan (Q-P2-12/Q-P2-13:
     * `CanceledSourceGuard` dan listener posting). `processed_at` dibiarkan agar job lama tidak memposting ulang baris ini.
     */
    private function markAssetDisposalPostingSkipped(Collection $lines): void {
        GlPostingStatus::query()
            ->where('referenceable_type', SalesInvoiceItem::class)
            ->whereIn('referenceable_id', $lines->pluck('id'))
            ->where('status', '!=', FormStatus::SKIPPED->value)
            ->update(['status' => FormStatus::SKIPPED->value]);
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
