<?php

namespace App\Http\Controllers\Finances;

use App\Enums\DefaultsDocumentType;
use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\PurchaseTaxInvoiceRequest;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Purchase\PurchaseOrder;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\DocumentDiscountCalculator;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\ReturnPrefill;
use App\Services\Finances\Settlement\AllocationPanel;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoicePanel;
use App\Utils;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PurchaseInvoiceController extends Controller {
    public function __construct(Request $request, PurchaseInvoiceService $service) {
        $this->service = $service;
        parent::__construct($request, PurchaseInvoice::class);
    }

    /**
     * Aksi Faktur Pajak Masukan (spek finance-tax-invoice-issue, U-FP-1) memakai izin tambahan `record_tax_invoice`.
     */
    protected function enforcePermission(string $method) {
        return $method === 'recordTaxInvoice' ? 'record_tax_invoice' : parent::enforcePermission($method);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        PurchaseInvoice::dataTable($request);

        return Inertia::render('Finances/PurchaseInvoice/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseInvoice),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ?string $ref = null) {
        if ($ref) {
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            if ($modelOri) {
                switch ($modelOri) {
                    case 'purchaseOrder':
                        $po = PurchaseOrder::find($split[1]);
                        // Sumber hanya dimuat bila cabangnya boleh diakses dan pengguna boleh melihatnya (izin `select`: Finance Officer bawaan
                        // memegang `select` saja, keputusan 10 Desember 2026; termasuk aturan "hanya milik sendiri"). Id yang tidak ada,
                        // cabang lain, dan izin kurang dijawab sama: 404.
                        abort_unless($po !== null
                            && app(FinanceBranchAccess::class)->canUseAsSource(PurchaseOrder::class, $po->id)
                            && FinancePermission::allows(PurchaseOrder::class, 'select', $po), 404);
                        // Pesanan "Selesai" tidak ditawarkan sebagai sumber.
                        if (! \in_array(FormStatus::COMPLETED, (array) $po->status, true)) {
                            $purchaseInvoice = PurchaseInvoice::where('purchase_order_id', $po->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($purchaseInvoice) {
                                return redirect()->route('purchaseInvoices.show', $purchaseInvoice);
                            }
                            $po->loadRelations();
                            $defaultData = [
                                'date'            => now(),
                                'purchase_order'  => $po,
                                'supplier'        => $po?->supplier,
                                'currency'        => $po?->currency,
                                'amount'          => $po?->amount,
                                'discount_on'     => $po?->discount_on,
                                'discount_type'   => DocumentDiscountCalculator::copiedType($po?->discount_on, $po?->discount_rate),
                                'discount_rate'   => $po?->discount_rate,
                                'discount_amount' => $po?->discount_amount,
                                'exchange_rate'   => $po?->exchange_rate,
                                'external_note'   => $po?->external_note,
                                'items'           => $po?->items->map(fn ($item) => [
                                    ...$item->toArray(),
                                    'id'                     => Utils::generateRandom(5),
                                    'purchase_order_item'    => $item,
                                    'purchase_order_item_id' => $item->id,
                                    // Pajak majemuk: invoice dari PO membawa seluruh pajak baris PO (Requirement 14.4).
                                    'taxes'               => DocumentTaxRules::prefillTaxes($item),
                                    'tax_rule_version_id' => null,
                                ]),
                                'payment_schedules' => $po?->paymentSchedules->map(fn ($paymentSchedule) => [
                                    ...$paymentSchedule->toArray(),
                                    'id' => Utils::generateRandom(5),
                                ]),
                            ];
                        }
                        break;

                    case 'purchaseInvoice':
                        $purchaseInvoice = PurchaseInvoice::find($split[1]);
                        // Retur atas faktur cabang lain atau yang tidak boleh dibaca tidak menyalin isinya (P3); dijawab 404 sama seperti faktur yang tidak ada.
                        abort_unless($purchaseInvoice !== null && (app(FinanceBranchAccess::class)->canUseAsSource(PurchaseInvoice::class, $purchaseInvoice->id) && FinancePermission::allows(PurchaseInvoice::class, 'read', $purchaseInvoice)), 404);
                        if ($purchaseInvoice) {
                            $purchaseInvoiceTarget = PurchaseInvoice::where('return_against_id', $purchaseInvoice->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($purchaseInvoiceTarget) {
                                return redirect()->route('purchaseInvoices.show', $purchaseInvoiceTarget);
                            }
                            $purchaseInvoice->loadRelations();
                            $defaultData = [
                                'return_against'  => $purchaseInvoice,
                                'is_return'       => true,
                                'date'            => now(),
                                'purchase_order'  => $purchaseInvoice->purchaseOrder,
                                'supplier'        => $purchaseInvoice?->supplier,
                                'currency'        => $purchaseInvoice?->currency,
                                'amount'          => $purchaseInvoice?->amount,
                                'discount_on'     => $purchaseInvoice?->discount_on,
                                'discount_type'   => DocumentDiscountCalculator::copiedType($purchaseInvoice?->discount_on, $purchaseInvoice?->discount_rate),
                                'discount_rate'   => $purchaseInvoice?->discount_rate,
                                'discount_amount' => ReturnPrefill::discountAmount($purchaseInvoice->discount_amount, $purchaseInvoice->items),
                                'exchange_rate'   => $purchaseInvoice?->exchange_rate,
                                'external_note'   => $purchaseInvoice?->external_note,
                                'items'           => ReturnPrefill::items($purchaseInvoice->items),

                                'payment_schedules' => $purchaseInvoice?->paymentSchedules->map(fn ($paymentSchedule) => [
                                    ...$paymentSchedule->toArray(),
                                    'id' => Utils::generateRandom(5),
                                ]),
                            ];
                        }
                        break;

                }
            }
        }

        $this->setBreadcrumbs('finances.purchaseInvoice.new');

        return Inertia::render('Finances/PurchaseInvoice/Show', [
            'rateSettings'    => app(InvoiceRateOverride::class)->pageProps(PurchaseInvoice::class),
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'defaultData'     => $defaultData ?? [],
            'defaults'        => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseInvoice),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PurchaseInvoiceRequest $request) {
        $data = $request->validated();
        // Cabang dokumen referensi (PO, Purchase Receipt, dan faktur yang diretur) bila ada; tanpa referensi: cabang yang
        // dipilih, atau cabang bawaan yang sah bila belum memilih. Pengguna berbatas tanpa cabang yang boleh diakses ditolak
        // sebelum apa pun ditulis (P2 dan P3).
        $data['branch_id'] = app(DerivedDocumentBranch::class)->forPurchaseInvoice($data) ?? app(FinanceBranchAccess::class)->branchForNewDocument('date', __('finances/purchaseInvoice.validation.branch_forbidden'));
        DB::beginTransaction();

        $data['created_by_id'] = $request->user()->id;

        // create SO
        $purchaseInvoice = $this->service->create($data);

        DB::commit();
        app(FinanceBranchAccess::class)->noticeSavedBranch($purchaseInvoice->branch_id);

        return redirect()->route('purchaseInvoices.show', $purchaseInvoice)->with('id', $purchaseInvoice->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(PurchaseInvoice $purchaseInvoice) {
        $this->setBreadcrumbs($purchaseInvoice);
        $purchaseInvoice->showDetail();

        // Load fixed-asset items for completion indicator
        $itemIds     = $purchaseInvoice->items()->pluck('id');
        $fixedAssets = Asset::whereIn('purchase_invoice_item_id', $itemIds)
            ->select('id', 'asset_name', 'code', 'asset_quantity', 'asset_category_id', 'asset_location_id', 'purchase_invoice_item_id')
            ->get();

        return Inertia::render('Finances/PurchaseInvoice/Show', [
            ...app(AllocationPanel::class)->pageProps($purchaseInvoice),
            'rateSettings'    => app(InvoiceRateOverride::class)->pageProps(PurchaseInvoice::class, $purchaseInvoice),
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'purchaseInvoice' => function () use ($purchaseInvoice) {
                $purchaseInvoice->loadRelations();

                return $purchaseInvoice;
            },
            'fixedAssets' => $fixedAssets,
            'taxInvoice'  => fn () => app(TaxInvoicePanel::class)->forPurchase($purchaseInvoice),
        ]);
    }

    /**
     * Catat atau ubah Faktur Pajak Masukan dari dokumen pemasok. Syarat dan keunikan diperiksa ulang oleh service pada baris
     * faktur terkunci.
     */
    public function recordTaxInvoice(PurchaseTaxInvoiceRequest $request, PurchaseInvoice $purchaseInvoice, PurchaseInvoiceTaxInvoiceService $taxInvoices): RedirectResponse {
        $data = $request->validated();
        $taxInvoices->record($purchaseInvoice, $data['tax_invoice_transaction_code'], $data['tax_invoice_serial_number'], $data['tax_invoice_date']);

        return redirect()->back()->with('success', __('finances/taxInvoice.success.input_recorded'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PurchaseInvoiceRequest $request, PurchaseInvoice $purchaseInvoice) {
        $data = $request->validated();
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang; service menurunkan ulang cabang dari
        // dokumen referensi (keputusan pemilik produk 11 Desember 2026); tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $so = DB::transaction(fn () => $this->service->update($purchaseInvoice, $data));
        app(FinanceBranchAccess::class)->noticeSavedBranch($so->branch_id);

        return redirect()->back();
    }

    public function submit(Request $request, PurchaseInvoice $purchaseInvoice) {
        $this->service->submit($purchaseInvoice);

        return redirect()->back();
    }

    /**
     * Faktur yang sudah dibayar lewat nota kredit ditolak `canCancel` dengan pesan umum; retur aktifnya disebut lebih dulu
     * (QA RT35A-3).
     */
    public function cancel(string $id) {
        SourceDocumentGuard::assertNoActiveReturn('purchase_invoices', $this->model::findOrFail($id)->getKey());

        return parent::cancel($id);
    }
}
