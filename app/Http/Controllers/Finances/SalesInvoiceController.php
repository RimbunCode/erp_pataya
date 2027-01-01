<?php

namespace App\Http\Controllers\Finances;

use App\Enums\DefaultsDocumentType;
use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Http\Requests\Finances\SalesTaxInvoiceReplaceRequest;
use App\Http\Requests\Finances\SalesTaxInvoiceRequest;
use App\Http\Requests\Finances\TaxInvoiceCancelRequest;
use App\Models\Finances\SalesInvoice;
use App\Models\Sales\SalesOrder;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\DocumentDiscountCalculator;
use App\Services\Finances\ReturnPrefill;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationPanel;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoicePanel;
use App\Services\Sales\RentalDurationService;
use App\Utils;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SalesInvoiceController extends Controller {
    public function __construct(Request $request, SalesInvoiceService $service) {
        $this->service = $service;
        parent::__construct($request, SalesInvoice::class);
    }

    /**
     * Aksi Faktur Pajak Keluaran (spek finance-tax-invoice-issue, U-FP-1) memakai izin tambahan `issue_tax_invoice`.
     */
    protected function enforcePermission(string $method) {
        return \in_array($method, ['recordTaxInvoice', 'cancelTaxInvoice', 'replaceTaxInvoice'], true) ? 'issue_tax_invoice' : parent::enforcePermission($method);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        SalesInvoice::dataTable($request);

        return Inertia::render('Finances/SalesInvoice/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::SalesInvoice),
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
                    case 'salesOrder':
                        $so = SalesOrder::find($split[1]);
                        // Sumber hanya dimuat bila cabangnya boleh diakses dan pengguna boleh melihatnya (izin `select`: Finance Officer bawaan
                        // memegang `select` saja, keputusan 10 Desember 2026; termasuk aturan "hanya milik sendiri"). Id yang tidak ada,
                        // cabang lain, dan izin kurang dijawab sama: 404.
                        abort_unless($so !== null
                            && app(FinanceBranchAccess::class)->canUseAsSource(SalesOrder::class, $so->id)
                            && FinancePermission::allows(SalesOrder::class, 'select', $so), 404);
                        // Pesanan "Selesai" tidak ditawarkan sebagai sumber.
                        if (! \in_array(FormStatus::COMPLETED, (array) $so->status, true)) {
                            $salesInvoice = SalesInvoice::where('sales_order_id', $so->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($salesInvoice) {
                                return redirect()->route('salesInvoices.show', $salesInvoice);
                            }
                            $so->loadRelations();
                            $rentalDurationService = app(RentalDurationService::class);
                            $rentalCutoffDate      = $request->query('rental_cutoff_date')
                                ? Carbon::parse($request->query('rental_cutoff_date'))
                                : null;

                            $defaultData = [
                                'date'            => now(),
                                'sales_order'     => $so,
                                'customer'        => $so?->customer,
                                'customer_branch' => $so?->customerBranch,
                                'currency'        => $so?->currency,
                                'amount'          => $so?->amount,
                                'discount_on'     => $so?->discount_on,
                                'discount_type'   => DocumentDiscountCalculator::copiedType($so?->discount_on, $so?->discount_rate),
                                'discount_rate'   => $so?->discount_rate,
                                'discount_amount' => $so?->discount_amount,
                                'exchange_rate'   => $so?->exchange_rate,
                                'external_note'   => $so?->external_note,
                                'items'           => $so?->items->map(function ($item) use ($so, $rentalDurationService, $rentalCutoffDate) {
                                    $itemData = [
                                        ...$item->toArray(),
                                        'id'               => Utils::generateRandom(5),
                                        'sales_order_item' => $item,
                                        // Pajak majemuk: invoice dari SO membawa seluruh pajak baris SO (Requirement 14.4).
                                        'taxes'               => DocumentTaxRules::prefillTaxes($item),
                                        'tax_rule_version_id' => null,
                                    ];

                                    if ($so->is_rent) {
                                        // Periode kosong paling awal; cut-off bawaan = hari ini, sama dengan yang disimpan di
                                        // `rental_billed_until` dan diperiksa saat submit (keputusan 26 dan 27 Desember 2026).
                                        $period   = $rentalDurationService->nextUnbilledPeriod($item, $rentalCutoffDate ?? $rentalDurationService->today());
                                        $segments = collect($period['duration']['segments']);
                                        $day      = fn ($date) => $date === null ? null : Carbon::parse($date)->toDateString();

                                        $itemData['price']                = $item->price * $rentalDurationService->billingFactor($item, $segments->all());
                                        $itemData['rental_duration_days'] = $period['days'];
                                        $itemData['rental_shipped_date']  = $segments->first()['start_date'] ?? null;
                                        $itemData['rental_monthly_rate']  = $item->price;
                                        $itemData['rental_status']        = $period['duration']['status'];
                                        $itemData['rental_billed_until']  = $period['until']->toDateString();
                                        $itemData['rental_billed_from']   = $day($period['from'] ?? $segments->min('start_date'));
                                        // Untuk hitung ulang di form saat cut-off diubah, sama dengan server.
                                        $itemData['rental_period_end'] = $day($period['end']);
                                        $itemData['rental_segments']   = $segments->map(fn (array $segment) => [
                                            'quantity' => $rentalDurationService->segmentQuantity($item, $segment),
                                            'start'    => $day($segment['start_date']),
                                            'end'      => $day($segment['returned_date']),
                                        ])->all();
                                    }

                                    return $itemData;
                                }),
                                'payment_schedules' => $so?->paymentSchedules->map(fn ($paymentSchedule) => [
                                    ...$paymentSchedule->toArray(),
                                    'id' => Utils::generateRandom(5),
                                ]),
                            ];
                        }
                        break;

                    case 'salesInvoice':
                        $salesInvoice = SalesInvoice::find($split[1]);
                        // Retur atas faktur cabang lain atau yang tidak boleh dibaca tidak menyalin isinya (P3); dijawab 404 sama seperti faktur yang tidak ada.
                        abort_unless($salesInvoice !== null && (app(FinanceBranchAccess::class)->canUseAsSource(SalesInvoice::class, $salesInvoice->id) && FinancePermission::allows(SalesInvoice::class, 'read', $salesInvoice)), 404);
                        if ($salesInvoice) {
                            $salesInvoiceTarget = SalesInvoice::where('return_against_id', $salesInvoice->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($salesInvoiceTarget) {
                                return redirect()->route('salesInvoices.show', $salesInvoiceTarget);
                            }
                            $salesInvoice->loadRelations();
                            // Retur tanpa default akun: kolom flag akun kontra dihapus (Task 14.2) dan akun diisi engine posting (Q-P2-23).
                            $defaultData = [
                                'return_against'  => $salesInvoice,
                                'is_return'       => true,
                                'date'            => now(),
                                'sales_order'     => $salesInvoice->salesOrder,
                                'customer'        => $salesInvoice?->customer,
                                'customer_branch' => $salesInvoice?->customerBranch,
                                'currency'        => $salesInvoice?->currency,
                                'amount'          => $salesInvoice?->amount,
                                'discount_on'     => $salesInvoice?->discount_on,
                                'discount_type'   => DocumentDiscountCalculator::copiedType($salesInvoice?->discount_on, $salesInvoice?->discount_rate),
                                'discount_rate'   => $salesInvoice?->discount_rate,
                                'discount_amount' => ReturnPrefill::discountAmount($salesInvoice->discount_amount, $salesInvoice->items),
                                'exchange_rate'   => $salesInvoice?->exchange_rate,
                                'external_note'   => $salesInvoice?->external_note,
                                'items'           => ReturnPrefill::items($salesInvoice->items),

                                'payment_schedules' => $salesInvoice?->paymentSchedules->map(fn ($paymentSchedule) => [
                                    ...$paymentSchedule->toArray(),
                                    'id' => Utils::generateRandom(5),
                                ]),
                            ];
                        }
                        break;

                }
            }
        }

        $this->setBreadcrumbs('finances.salesInvoice.new');

        return Inertia::render('Finances/SalesInvoice/Show', [
            'rateSettings'    => app(InvoiceRateOverride::class)->pageProps(SalesInvoice::class),
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'defaultData'     => $defaultData ?? [],
            'defaults'        => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::SalesInvoice),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SalesInvoiceRequest $request) {
        $data = $request->validated();
        // Cabang dokumen referensi (SO, dan faktur yang diretur) bila ada; tanpa referensi: cabang yang dipilih, atau cabang
        // bawaan yang sah bila belum memilih. Pengguna berbatas tanpa cabang yang boleh diakses ditolak sebelum apa pun ditulis
        // (P2 dan P3).
        $data['branch_id'] = app(DerivedDocumentBranch::class)->forSalesInvoice($data) ?? app(FinanceBranchAccess::class)->branchForNewDocument('date', __('finances/salesInvoice.validation.branch_forbidden'));
        DB::beginTransaction();

        $data['created_by_id'] = $request->user()->id;

        // create SO
        $so = $this->service->create($data);

        DB::commit();
        app(FinanceBranchAccess::class)->noticeSavedBranch($so->branch_id);

        return redirect()->route('salesInvoices.show', $so)->with('id', $so->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(SalesInvoice $salesInvoice) {
        $this->setBreadcrumbs($salesInvoice);
        $salesInvoice->showDetail();

        return Inertia::render('Finances/SalesInvoice/Show', [
            ...app(AllocationPanel::class)->pageProps($salesInvoice),
            'rateSettings'    => app(InvoiceRateOverride::class)->pageProps(SalesInvoice::class, $salesInvoice),
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'salesInvoice'    => function () use ($salesInvoice) {
                $salesInvoice->loadRelations();

                return $salesInvoice;
            },
            'taxInvoice' => fn () => app(TaxInvoicePanel::class)->forSales($salesInvoice),
        ]);
    }

    /**
     * Catat Faktur Pajak Keluaran hasil Coretax (nomor dan tanggal diketik dari Coretax). Syarat dan keunikan diperiksa
     * ulang oleh service pada baris faktur terkunci.
     */
    public function recordTaxInvoice(SalesTaxInvoiceRequest $request, SalesInvoice $salesInvoice, SalesInvoiceTaxInvoiceService $taxInvoices): RedirectResponse {
        $data = $request->validated();
        $taxInvoices->record($salesInvoice, $data['tax_invoice_transaction_code'], $data['tax_invoice_serial_number'], $data['tax_invoice_date']);

        return redirect()->back()->with('success', __('finances/taxInvoice.success.recorded'));
    }

    /**
     * Tandai Faktur Pajak aktif dibatalkan (pembatalan dilakukan dan dikonfirmasi di Coretax; ERP hanya mencatat hasilnya).
     */
    public function cancelTaxInvoice(TaxInvoiceCancelRequest $request, SalesInvoice $salesInvoice, SalesInvoiceTaxInvoiceService $taxInvoices): RedirectResponse {
        $taxInvoices->markCanceled($salesInvoice, $request->validated()['reason']);

        return redirect()->back()->with('success', __('finances/taxInvoice.success.canceled'));
    }

    /**
     * Catat Faktur Pajak pengganti hasil "Ganti/Amend" di Coretax, pada faktur ini atau hasil amend dari faktur asal.
     */
    public function replaceTaxInvoice(SalesTaxInvoiceReplaceRequest $request, SalesInvoice $salesInvoice, SalesInvoiceTaxInvoiceService $taxInvoices): RedirectResponse {
        $data = $request->validated();
        $taxInvoices->recordReplacement($salesInvoice, $data['tax_invoice_transaction_code'], $data['tax_invoice_serial_number'], $data['tax_invoice_date'], $data['reason'] ?? null);

        return redirect()->back()->with('success', __('finances/taxInvoice.success.replaced'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SalesInvoiceRequest $request, SalesInvoice $salesInvoice) {
        $data = $request->validated();
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang; service menurunkan ulang cabang dari
        // dokumen referensi (keputusan pemilik produk 11 Desember 2026); tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $updated = DB::transaction(fn () => $this->service->update($salesInvoice, $data));
        app(FinanceBranchAccess::class)->noticeSavedBranch($updated->branch_id);

        return redirect()->back();
    }

    /**
     * Submit Sales Order.
     */
    public function submit(SalesInvoice $salesInvoice) {
        $salesInvoice = $this->service->submit($salesInvoice);

        return redirect()->back();
    }

    /**
     * Faktur yang sudah dibayar lewat nota kredit ditolak `canCancel` dengan pesan umum; retur aktifnya disebut lebih dulu
     * (QA RT35A-3).
     */
    public function cancel(string $id) {
        SourceDocumentGuard::assertNoActiveReturn('sales_invoices', $this->model::findOrFail($id)->getKey());

        return parent::cancel($id);
    }
}
