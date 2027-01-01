<?php

namespace App\Http\Controllers\Finances;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\PaymentEntryRequest;
use App\Models\Finances\ExchangeRate;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\AllocationAccess;
use App\Services\Finances\Settlement\AllocationPanel;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Settlement\PaymentImpliedRateGuard;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PaymentEntryController extends Controller {
    public function __construct(Request $request, PaymentEntryService $service) {
        $this->service = $service;
        parent::__construct($request, PaymentEntry::class);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        PaymentEntry::dataTable($request);

        return Inertia::render(
            'Finances/PaymentEntries/Index',
            [],
        );
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ?string $ref = null) {
        if ($ref) {
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            $id       = $split[1] ?? null;
            if ($modelOri) {
                $model = match ($modelOri) {
                    'paymentSchedule' => PaymentSchedule::class,
                    default           => null,
                };
                switch ($modelOri) {
                    case 'paymentSchedule':
                        $paymentSchedule = PaymentSchedule::find($id);
                        // Jadwal milik faktur cabang lain tidak boleh dibaca (P3); jadwal yang tidak ada dijawab sama.
                        abort_unless($paymentSchedule !== null
                            && \in_array($paymentSchedule->payment_scheduleable_type, [SalesInvoice::class, PurchaseInvoice::class], true)
                            && app(FinanceBranchAccess::class)->canUseAsSource($paymentSchedule->payment_scheduleable_type, $paymentSchedule->payment_scheduleable_id)
                            && FinancePermission::allows($paymentSchedule->payment_scheduleable_type, 'read', $paymentSchedule->referenceTo), 403);

                        $modelReference = $paymentSchedule->payment_scheduleable_type;

                        if ($modelReference == SalesInvoice::class) {
                            $partyable = $paymentSchedule->referenceTo->customer;
                            $currency  = $paymentSchedule->referenceTo->currency;
                        }
                        break;

                    case 'salesInvoice':
                        $salesInvoice = SalesInvoice::find($id);
                        $this->assertInvoiceBranch($salesInvoice);
                        $paymentEntry = PaymentEntry::where('paymentable_type', SalesInvoice::class)
                            ->where('paymentable_id', $salesInvoice->id)
                            ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                            ->where('created_by_id', $request->user()->id)
                            ->first();
                        if ($paymentEntry) {
                            return redirect()->route('paymentEntries.show', $paymentEntry);
                        }
                        $salesInvoice->loadRelations();
                        ['amount' => $amount, 'paymentMethod' => $paymentMethod] = PaymentSchedule::getDetailPayment($salesInvoice->paymentSchedules);
                        // Pada retur, sisa tagihan = kredit yang masih terbuka untuk dikembalikan.
                        $amount = max(0.0, min((float) $amount, (float) $salesInvoice->outstanding_amount));

                        $defaultData = [
                            'date'           => now(),
                            'paymentable'    => $salesInvoice,
                            'payment_type'   => $salesInvoice->return_against_id === null ? 'receive' : 'pay',
                            'party_type'     => 'customer',
                            'partyable'      => $salesInvoice->customer,
                            'currency'       => $salesInvoice->currency,
                            'exchange_rate'  => $this->defaultRate($salesInvoice->exchange_rate),
                            'paid_amount'    => $amount,
                            'payment_method' => $paymentMethod,
                        ];
                        break;

                    case 'purchaseInvoice':
                        $purchaseInvoice = PurchaseInvoice::find($id);
                        $this->assertInvoiceBranch($purchaseInvoice);
                        $paymentEntry = PaymentEntry::where('paymentable_type', PurchaseInvoice::class)
                            ->where('paymentable_id', $purchaseInvoice->id)
                            ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                            ->where('created_by_id', $request->user()->id)
                            ->first();
                        if ($paymentEntry) {
                            return redirect()->route('paymentEntries.show', $paymentEntry);
                        }
                        $purchaseInvoice->loadRelations();
                        ['amount' => $amount, 'paymentMethod' => $paymentMethod] = PaymentSchedule::getDetailPayment($purchaseInvoice->paymentSchedules);
                        // Pada retur, sisa tagihan = kredit yang masih terbuka untuk dikembalikan.
                        $amount = max(0.0, min((float) $amount, (float) $purchaseInvoice->outstanding_amount));

                        $defaultData = [
                            'date'           => now(),
                            'paymentable'    => $purchaseInvoice,
                            'payment_type'   => $purchaseInvoice->return_against_id === null ? 'pay' : 'receive',
                            'party_type'     => 'supplier',
                            'partyable'      => $purchaseInvoice->supplier,
                            'currency'       => $purchaseInvoice->currency,
                            'exchange_rate'  => $this->defaultRate($purchaseInvoice->exchange_rate),
                            'paid_amount'    => $amount,
                            'payment_method' => $paymentMethod,
                        ];
                        break;

                }
            }
        }

        $this->setBreadcrumbs('finances.paymentEntry.new');

        return Inertia::render('Finances/PaymentEntries/Show', [
            'defaultData'     => $defaultData ?? null,
            'paymentSettings' => fn () => $this->paymentSettings(null),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PaymentEntryRequest $request) {
        $data = $request->validated();
        // Cabang faktur yang dibayar (satu cabang; campur cabang ditolak 422), keputusan pemilik produk 11 Desember 2026.
        // Pembayaran tanpa faktur (uang muka murni) memakai cabang yang dipilih, atau cabang bawaan pengguna bila belum
        // memilih (keputusan 5 Desember 2026, P2).
        $data['branch_id'] = app(DerivedDocumentBranch::class)->forPaymentEntry($data) ?? app(FinanceBranchAccess::class)->effectiveBranchId();
        $paymentEntry      = $this->service->create($data);
        app(FinanceBranchAccess::class)->noticeSavedBranch($paymentEntry->branch_id);

        return redirect()->route('paymentEntries.show', $paymentEntry)->with('id', $paymentEntry->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(PaymentEntry $paymentEntry) {
        $this->setBreadcrumbs($paymentEntry);
        $paymentEntry->showDetail();

        return Inertia::render('Finances/PaymentEntries/Show', [
            'paymentEntry' => function () use ($paymentEntry) {
                $paymentEntry->loadRelations([], withTrashed: true);
                $this->exposeAllocationLines($paymentEntry);

                return $paymentEntry;
            },
            'paymentSettings' => fn () => $this->paymentSettings($paymentEntry),
            ...app(AllocationPanel::class)->pageProps($paymentEntry),
        ]);
    }

    /**
     * Pengisian dari faktur hanya untuk faktur pada cabang yang boleh diakses (Finance Fase 4, Task 10, UI-1); faktur
     * yang tidak ada dijawab sama.
     */
    private function assertInvoiceBranch(SalesInvoice|PurchaseInvoice|null $invoice): void {
        abort_unless($invoice !== null
            && app(FinanceBranchAccess::class)->canUseAsSource($invoice::class, $invoice->id)
            && FinancePermission::allows($invoice::class, 'read', $invoice), 403);
    }

    /**
     * Selagi sakelar pelunasan nyala kurs tidak disalin dari faktur: server memakai kurs master tanggal pembayaran,
     * dan nilai lain adalah override ber-izin (Requirement 3.5, 11.2).
     */
    private function defaultRate(mixed $invoiceRate): mixed {
        return app(PaymentSettlementSwitch::class)->isEnabled() ? null : $invoiceRate;
    }

    /**
     * Apa yang berlaku bagi pengguna pada form. Hanya untuk tampilan; setiap aksi diperiksa lagi di server.
     *
     * @return array{allocationEnabled: bool, canAllocate: bool, canPreview: bool, canOverrideRate: bool, rateWarningPercent: float, canManageRates: bool}
     */
    private function paymentSettings(?PaymentEntry $paymentEntry): array {
        $access = app(AllocationAccess::class);

        return [
            'allocationEnabled' => app(PaymentSettlementSwitch::class)->isEnabled(),
            'canAllocate'       => $access->canViewAllocations(),
            'canPreview'        => $access->canViewAllocations() && $access->canWorkOnPayments(['create', 'write']),
            'canOverrideRate'   => FinancePermission::allows(PaymentEntry::class, PaymentRateOverride::PERMISSION, $paymentEntry),
            // Ambang peringatan (bukan penolakan) kurs ketikan yang jauh dari master: sama dengan toleransi kurs tersirat.
            'rateWarningPercent' => (float) app(PaymentImpliedRateGuard::class)->tolerancePercent(),
            'canManageRates'     => FinancePermission::onlyCreator(ExchangeRate::class, 'select') !== null,
        ];
    }

    /**
     * Baris alokasi tersimpan pada draft menjadi isian form `allocations`. Faktur yang tidak boleh dilihat pengguna tidak
     * disertakan (menyimpan atau menyetujui draft itu juga ditolak service).
     */
    private function exposeAllocationLines(PaymentEntry $paymentEntry): void {
        $lines = $paymentEntry->allocation_lines ?? [];
        $paymentEntry->makeHidden('allocation_lines');
        $status = (array) $paymentEntry->status;
        if ($lines === [] || \in_array(FormStatus::PAID, $status, true) || \in_array(FormStatus::CANCELED, $status, true)
            || ! app(PaymentSettlementSwitch::class)->isEnabled()) {
            return;
        }

        $access = app(AllocationAccess::class);
        $rows   = [];
        foreach ($lines as $line) {
            if (! $access->canSeeDraftLine($line)) {
                continue;
            }
            $invoice = $line['document_type']::query()->find($line['document_id']);
            $rows[]  = [
                'id'             => (string) $line['document_id'],
                'code'           => $invoice?->code,
                'currency_code'  => $invoice?->currency_code,
                'amount'         => $line['amount'],
                'payment_amount' => $line['payment_amount'] ?? null,
            ];
        }
        $paymentEntry->setAttribute('allocations', $rows);
    }

    /**
     * Show the form for editing the specified resource.
     */

    /**
     * Update the specified resource in storage.
     */
    public function update(PaymentEntryRequest $request, PaymentEntry $paymentEntry) {
        $data = $request->validated();
        // Cabang pembayaran tetap sejak dibuat: nilai yang disisipkan dari cabang sesi tidak boleh memindahkannya.
        unset($data['branch_id'], $data['branch']);
        // Faktur yang dibayar berganti: service menurunkan ulang cabang dari faktur (11 Desember 2026); tanpa faktur tetap.
        $paymentEntry = $this->service->update($paymentEntry, $data);
        app(FinanceBranchAccess::class)->noticeSavedBranch($paymentEntry->branch_id);

        return back();
    }

    // Opsional: log internal invoice submit
    public function submit(PaymentEntry $paymentEntry) {
        $this->service->submit($paymentEntry);

        return back();
    }
}
