<?php

namespace App\Providers;

use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Events\Asset\AssetDepreciationDue;
use App\Events\Asset\AssetMovementApproved;
use App\Events\Asset\AssetRentalDeliveryApproved;
use App\Events\Asset\AssetRentalReturnApproved;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetServiceCompleted;
use App\Events\Asset\AssetSoldViaDelivery;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Events\Asset\FixedAssetItemApproved;
use App\Events\Core\ApprovalDecided;
use App\Events\Core\AuditableModelSaved;
use App\Events\Core\DeskDeleted;
use App\Events\Core\DocumentCanceled;
use App\Events\Core\DocumentStatusChanged;
use App\Events\Core\DocumentSubmitted;
use App\Events\CRM\LeadConvertedToCustomer;
use App\Events\Finances\PaymentApplied;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Inventory\StockReservationChanged;
use App\Events\Purchase\Invoice\PurchaseInvoiceReturnStatusChanged;
use App\Events\Purchase\Invoice\PurchaseOrderItemBillingChanged;
use App\Events\Purchase\Order\PurchaseOrderBillStatusRecalculationRequested;
use App\Events\Purchase\Order\PurchaseOrderReceiveStatusRecalculationRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Events\Purchase\Request\PurchaseRequestReceiveStatusRecalculationRequested;
use App\Events\Sales\Invoice\SalesInvoiceReturnStatusChanged;
use App\Events\Sales\Invoice\SalesOrderItemBillingChanged;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Jobs\Asset\RecalculateAssetPurchaseValuationJob;
use App\Listeners\Asset\CreateAssetFromPurchase;
use App\Listeners\Asset\Depreciation\PostDepreciationEntry;
use App\Listeners\Asset\Depreciation\PostScrapWriteOff;
use App\Listeners\Asset\Depreciation\PostValueAdjustmentEntry;
use App\Listeners\Asset\Maintenance\ReactivateAssetFromService;
use App\Listeners\Asset\Movement\UpdateAssetLocationFromMovement;
use App\Listeners\Asset\Rental\MarkAssetSoldFromDelivery;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Listeners\Asset\Rental\ReturnAssetFromRent;
use App\Listeners\Asset\Rental\SetAssetInRent;
use App\Listeners\Core\Approval\AttachApprovalPdf;
use App\Listeners\Core\Approval\CancelPendingApprovalSteps;
use App\Listeners\Core\Approval\NotifyApprovalDecision;
use App\Listeners\Core\Approval\NotifyNextApprover;
use App\Listeners\Core\Audit\RecordAuditLog;
use App\Listeners\Core\Desk\ClearDefaultDeskForUsers;
use App\Listeners\Core\Desk\DeleteDeskDashboard;
use App\Listeners\Core\Desk\DetachDeskAssignments;
use App\Listeners\Core\Submission\CreateDocumentConnection;
use App\Listeners\Core\Submission\NotifyRoleOnStatusChange;
use App\Listeners\CRM\CreateCustomerFromLead;
use App\Listeners\Finances\Ledger\PostPurchaseInvoiceGeneralLedger;
use App\Listeners\Finances\Ledger\PostSalesInvoiceGeneralLedger;
use App\Listeners\Finances\Payment\UpdatePaymentableStatus;
use App\Listeners\Inventory\Ledger\PostDeliveryNoteGeneralLedger;
use App\Listeners\Inventory\Stock\UpdateStockReservation;
use App\Listeners\Purchase\Invoice\UpdatePurchaseInvoiceReturnStatus;
use App\Listeners\Purchase\Invoice\UpdatePurchaseOrderItemBilling;
use App\Listeners\Purchase\Ledger\PostPurchaseReceiptGeneralLedger;
use App\Listeners\Purchase\Order\RecalculatePurchaseOrderBillStatus;
use App\Listeners\Purchase\Order\RecalculatePurchaseOrderReceiveStatus;
use App\Listeners\Purchase\Request\RecalculatePurchaseRequestReceiveStatus;
use App\Listeners\Sales\Invoice\UpdateSalesInvoiceReturnStatus;
use App\Listeners\Sales\Invoice\UpdateSalesOrderItemBilling;
use App\Listeners\Sales\Order\RecalculateDocumentDeliveryStatus;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoice;
use App\Services\Finances\Posting\PostingExecutionRouter;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider {
    /**
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        DeskDeleted::class => [
            ClearDefaultDeskForUsers::class,
            DetachDeskAssignments::class,
            DeleteDeskDashboard::class,
        ],
        DocumentCanceled::class => [
            CancelPendingApprovalSteps::class,
        ],
        AuditableModelSaved::class => [
            RecordAuditLog::class,
        ],
        ApprovalDecided::class => [
            AttachApprovalPdf::class,
            NotifyApprovalDecision::class,
            NotifyNextApprover::class,
        ],
        DocumentStatusChanged::class => [
            NotifyRoleOnStatusChange::class,
        ],
        DocumentSubmitted::class => [
            CreateDocumentConnection::class,
        ],
        StockReservationChanged::class => [
            UpdateStockReservation::class,
        ],
        PaymentApplied::class => [
            UpdatePaymentableStatus::class,
        ],
        DocumentDeliveryStatusRecalculationRequested::class => [
            RecalculateDocumentDeliveryStatus::class,
        ],
        PurchaseOrderBillStatusRecalculationRequested::class => [
            RecalculatePurchaseOrderBillStatus::class,
        ],
        PurchaseOrderReceiveStatusRecalculationRequested::class => [
            RecalculatePurchaseOrderReceiveStatus::class,
        ],
        PurchaseRequestReceiveStatusRecalculationRequested::class => [
            RecalculatePurchaseRequestReceiveStatus::class,
        ],
        SalesOrderItemBillingChanged::class => [
            UpdateSalesOrderItemBilling::class,
        ],
        SalesInvoiceReturnStatusChanged::class => [
            UpdateSalesInvoiceReturnStatus::class,
        ],
        PurchaseOrderItemBillingChanged::class => [
            UpdatePurchaseOrderItemBilling::class,
        ],
        PurchaseInvoiceReturnStatusChanged::class => [
            UpdatePurchaseInvoiceReturnStatus::class,
        ],
        LeadConvertedToCustomer::class => [
            CreateCustomerFromLead::class,
        ],
        FixedAssetItemApproved::class => [
            CreateAssetFromPurchase::class,
        ],
        AssetMovementApproved::class => [
            UpdateAssetLocationFromMovement::class,
        ],
        AssetServiceCompleted::class => [
            ReactivateAssetFromService::class,
        ],
        AssetRentalDeliveryApproved::class => [
            SetAssetInRent::class,
        ],
        AssetRentalReturnApproved::class => [
            ReturnAssetFromRent::class,
        ],
        AssetSoldViaDelivery::class => [
            MarkAssetSoldFromDelivery::class,
        ],
    ];

    /**
     * Listener posting GL didaftarkan lewat `PostingExecutionRouter` (bukan `$listen`): setiap event dijalankan inline
     * (sinkron, dalam transaksi dokumen) atau diantrekan menurut setting `posting_executions` (Finance Fase 2,
     * Requirement 9; D-1 opsi C, 2026-11-21). Default `inline`.
     */
    public function boot(): void {
        $routed = [
            SalesInvoiceGeneralLedgerPostingRequested::class    => [PostSalesInvoiceGeneralLedger::class, PostingDocumentType::SalesInvoice],
            PurchaseInvoiceGeneralLedgerPostingRequested::class => [PostPurchaseInvoiceGeneralLedger::class, PostingDocumentType::PurchaseInvoice],
            DeliveryNoteGeneralLedgerPostingRequested::class    => [PostDeliveryNoteGeneralLedger::class, PostingDocumentType::DeliveryNote],
            PurchaseReceiptGeneralLedgerPostingRequested::class => [PostPurchaseReceiptGeneralLedger::class, PostingDocumentType::PurchaseReceipt],
            AssetDepreciationDue::class                         => [PostDepreciationEntry::class, PostingDocumentType::AssetDepreciation],
            AssetScrapped::class                                => [PostScrapWriteOff::class, PostingDocumentType::AssetScrap],
            AssetValueAdjustmentApproved::class                 => [PostValueAdjustmentEntry::class, PostingDocumentType::AssetValueAdjustment],
            AssetSoldViaInvoice::class                          => [PostAssetDisposalGainLoss::class, PostingDocumentType::AssetDisposal],
        ];

        foreach ($routed as $event => [$listener, $type]) {
            Event::listen($event, fn (object $payload) => app(PostingExecutionRouter::class)->route($listener, $type, $payload));
        }

        // Faktur pembelian batal, atau retur faktur disetujui/dibatalkan: nilai aset draft dihitung ulang dari faktur yang
        // berlaku (retur: faktur asalnya), lewat job sesudah commit.
        PurchaseInvoice::updated(function (PurchaseInvoice $invoice): void {
            if (! $invoice->wasChanged('status')) {
                return;
            }
            $canceled = \in_array(FormStatus::CANCELED, (array) $invoice->status, true);
            if ($invoice->return_against_id !== null) {
                // Hanya saat retur mulai berlaku atau dibatalkan, bukan tiap perubahan status sesudahnya (mis. pembayaran).
                if ($canceled || (\in_array(FormStatus::RETURNED, (array) $invoice->status, true)
                    && ! \in_array(FormStatus::RETURNED, (array) $invoice->getOriginal('status'), true))) {
                    RecalculateAssetPurchaseValuationJob::dispatch(invoiceId: $invoice->return_against_id)->afterCommit();
                }
            } elseif ($canceled) {
                RecalculateAssetPurchaseValuationJob::dispatch(invoiceId: $invoice->id)->afterCommit();
            }
        });

        // Revisi aset (dibuat `Controller::amend` langsung di model) langsung memakai alokasi baris penerimaannya.
        Asset::created(function (Asset $asset): void {
            if ($asset->amended_from_id !== null && $asset->purchase_receipt_item_id !== null) {
                RecalculateAssetPurchaseValuationJob::dispatch(receiptItemId: $asset->purchase_receipt_item_id)->afterCommit();
            }
        });
    }

    /**
     * Nonaktifkan auto-discovery listener dari app/Listeners/ untuk instance
     * provider ini. $listen manual di atas adalah satu-satunya sumber
     * kebenaran registrasi event di proyek ini.
     *
     * Catatan: Laravel selalu mendaftarkan Illuminate\Foundation\Support\
     * Providers\EventServiceProvider (base class) sebagai provider TERPISAH
     * lewat Application::configure()->withEvents() (default), independen
     * dari provider App ini. Override method ini TIDAK mencegah instance
     * base class tersebut auto-discover — pencegahannya ada di
     * bootstrap/app.php via withEvents(discover: false). Override ini
     * murni defense-in-depth untuk instance App\Providers\EventServiceProvider.
     */
    public function shouldDiscoverEvents(): bool {
        return false;
    }
}
