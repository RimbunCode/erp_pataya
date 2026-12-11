<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\AllocationActionRequest;
use App\Http\Requests\Finances\OpenDocumentsRequest;
use App\Http\Requests\Finances\PaymentSettlementPreviewRequest;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Settlement\AllocationAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Settlement\OpenDocumentList;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Services\Finances\Settlement\PaymentSettlementPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Antarmuka alokasi pembayaran (Finance Fase 4, Requirement 11; Task 10): daftar tagihan terbuka, pratinjau form
 * Payment Entry, pemakaian uang muka dan kredit retur, serta pembalikan alokasi.
 *
 * Konstruktor menegakkan izin `PaymentAllocation` (`select` untuk membaca, `read` untuk aksi); tiap method menambah
 * izin dokumen pemiliknya dan batas cabang (UI-1) di server untuk SETIAP id dari klien.
 */
class PaymentAllocationController extends Controller {
    private const DOCUMENT_TYPES = ['salesInvoice' => SalesInvoice::class, 'purchaseInvoice' => PurchaseInvoice::class];

    public function __construct(Request $request, private readonly PaymentAllocationService $allocations, private readonly AllocationAccess $access) {
        parent::__construct($request, PaymentAllocation::class);
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'openDocuments', 'openCreditTargets', 'preview' => 'select',
            'applyAdvance', 'allocateCredit', 'reverse'     => 'read',
            default                                         => null,
        };
    }

    /** Tagihan terbuka satu pihak untuk isian alokasi Payment Entry atau pemakaian uang muka. */
    public function openDocuments(OpenDocumentsRequest $request, OpenDocumentList $list): JsonResponse {
        abort_unless($this->access->canWorkOnPayments(['create', 'write', 'submit']), 403);
        $class       = $this->classFor($request->validated('payment_type'));
        $onlyCreator = FinancePermission::onlyCreator($class, 'select');
        abort_if($onlyCreator === null, 403);

        // `across_branches`: form Payment Entry (aturan "dapat menjangkau"); dialog uang muka tetap cabang aktif.
        return response()->json($list->forParty($class, $request->validated('party_id'), $request->validated('currency'), $onlyCreator, acrossBranches: $request->boolean('across_branches')));
    }

    /** Faktur terbuka milik pihak sebuah retur yang dapat menerima sisa kreditnya. */
    public function openCreditTargets(OpenDocumentList $list, string $type, string $document): JsonResponse {
        $return      = $this->returnDocument($type, $document);
        $onlyCreator = FinancePermission::onlyCreator($return::class, 'select');
        abort_if($onlyCreator === null, 403);
        $owner = $return->getAttribute($return instanceof SalesInvoice ? 'customer_id' : 'supplier_id');
        abort_if($owner === null || $owner === '', 404);

        return response()->json($list->forParty($return::class, (string) $owner, $return->getAttribute('currency_code'), $onlyCreator, sameCurrencyOnly: true));
    }

    /** Kurs terpakai, estimasi selisih kurs, dan ringkasan isian form; tidak menulis apa pun. */
    public function preview(PaymentSettlementPreviewRequest $request, PaymentSettlementPreview $preview, PaymentPartyOwnership $ownership): JsonResponse {
        abort_unless($this->access->canWorkOnPayments(['create', 'write']), 403);
        $data = $request->validated();

        $paymentableId = $data['paymentable']['id'] ?? null;
        if ($paymentableId !== null) {
            $class = $ownership->invoiceClass($data['payment_type'], $paymentableId, $data['party_type'] ?? null);
            abort_unless($this->access->canPreviewDocument($class, $paymentableId), 403);
        }
        foreach ($data['allocations'] ?? [] as $row) {
            abort_unless($this->access->canPreviewDocument($this->classFor($data['payment_type']), $row['id']), 403);
        }

        return response()->json($preview->preview($data));
    }

    /** Memakai uang muka Payment Entry yang sudah disetujui untuk melunasi faktur (Requirement 5.8). */
    public function applyAdvance(AllocationActionRequest $request, PaymentEntry $paymentEntry): RedirectResponse {
        abort_unless($this->access->canApplyAdvance($paymentEntry), 403);
        $class = $this->classFor((string) $paymentEntry->payment_type);
        $this->assertTargets($class, $request->targetIds());

        $this->allocations->applyAdvance($paymentEntry, $request->inputs($class));

        return back()->with('success', __('finances/paymentAllocation.messages.advance_applied'));
    }

    /** Memakai kredit terbuka sebuah retur untuk melunasi faktur lain milik pihak yang sama (Requirement 6.2). */
    public function allocateCredit(AllocationActionRequest $request, string $type, string $document): RedirectResponse {
        $return = $this->returnDocument($type, $document);
        $this->assertTargets($return::class, $request->targetIds());

        $this->allocations->allocateCredit($return, $request->inputs($return::class));

        return back()->with('success', __('finances/paymentAllocation.messages.credit_allocated'));
    }

    /** Membalik satu pemakaian uang muka atau nota kredit (Requirement 5.7). */
    public function reverse(PaymentAllocation $paymentAllocation): RedirectResponse {
        abort_unless($this->access->canReverse($paymentAllocation), 403);

        $this->allocations->reverseAllocation($paymentAllocation);

        return back()->with('success', __('finances/paymentAllocation.messages.reversed'));
    }

    private function returnDocument(string $type, string $id): SalesInvoice|PurchaseInvoice {
        $class = self::DOCUMENT_TYPES[$type] ?? null;
        abort_if($class === null, 404);
        $return = $class::query()->findOrFail($id);
        abort_unless($this->access->canAllocateCredit($return), 403);

        return $return;
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  list<string>  $ids
     */
    private function assertTargets(string $class, array $ids): void {
        foreach ($ids as $id) {
            abort_unless($this->access->canUseTarget($class, $id), 403);
        }
    }

    /** @return class-string<SalesInvoice|PurchaseInvoice> */
    private function classFor(string $paymentType): string {
        return $paymentType === 'pay' ? PurchaseInvoice::class : SalesInvoice::class;
    }
}
