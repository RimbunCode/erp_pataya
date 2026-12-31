<?php

namespace Tests\Support;

use App\Models\Asset\AssetService;
use App\Models\CRM\Quotation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;

/** Penahan batal membaca kolom status semua dokumen turunan; kolom itu dibuat `initPermissions()`, bukan migrasi. */
trait InitsDependentTables {
    protected function initDependentTables(): void {
        foreach ([
            AssetService::class,
            Quotation::class,
            PaymentEntry::class,
            PurchaseInvoice::class,
            SalesInvoice::class,
            DeliveryNote::class,
            StockEntry::class,
            PurchaseOrder::class,
            PurchaseReceipt::class,
            PurchaseRequest::class,
            InternalOrder::class,
            SalesOrder::class,
            WorkOrder::class,
        ] as $model) {
            $model::initPermissions();
        }
    }
}
