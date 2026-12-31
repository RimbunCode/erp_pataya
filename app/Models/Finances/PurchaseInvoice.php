<?php

namespace App\Models\Finances;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\Currency;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\PurchaseInvoiceService;
use App\Traits\DataTable;
use App\Traits\ExposesInvoicePrintTax;
use App\Traits\GuardsGenericLookup;
use App\Traits\LimitsFinanceBranch;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseInvoice extends Model {
    use DataTable, ExposesInvoicePrintTax, GuardsGenericLookup, HasUlids, LimitsFinanceBranch, SoftDeletes, Submitable;

    protected $appends = [
        'withholding_amount',
        'printed_dpp_amount',
    ];
    public static string $service = PurchaseInvoiceService::class;
    public string $formComponent  = 'Finances/PurchaseInvoice/Form';
    protected $guarded            = ['id'];
    protected $casts              = [
        'date'                             => 'datetime',
        'tax_breakdown'                    => 'array',
        'exchange_rate'                    => 'float',
        'amount'                           => 'float',
        'amount_base_currency'             => 'float',
        'paid_amount'                      => 'float',
        'credited_amount'                  => 'float',
        'paid_amount_base_currency'        => 'float',
        'outstanding_amount'               => 'float',
        'outstanding_amount_base_currency' => 'float',
        'discount_rate'                    => 'float',
        'discount_amount'                  => 'float',
        'discount_amount_base_currency'    => 'float',
        'tax_invoice_date'                 => 'datetime',
        'tax_invoice_dpp_amount'           => 'float',
        'tax_invoice_ppn_amount'           => 'float',
        'tax_invoice_ppnbm_amount'         => 'float',
    ];
    protected static string $defaultFormatCode = '@[branch_code]/PurchaseINV-@[iiii]/@[yy]';

    /** Pemilih faktur memakai izin "hanya milik sendiri" (faktur buatan pengguna saja); lihat `GuardsGenericLookup`. */
    public static function lookupHonorsOnlyCreator(): bool {
        return true;
    }

    public function codeRelations() {
        return [
            'branch_code:branch.code',
            'branch_name:branch.name',
        ];
    }

    public $keyBreadcrumb = 'code';

    /**
     * Aksi sama dengan dropdown di Finances/PurchaseInvoice/Show.jsx. Tombol
     * debit note di dropdown itu bukan panel relasi dan tidak dideklarasikan di sini.
     */
    public static function expectedRelationPanels(): array {
        return [
            PaymentEntry::class => [
                'action' => [
                    'route'      => 'paymentEntries.create',
                    'params'     => ['ref' => 'purchaseInvoice/{id}'],
                    'label'      => 'finances.purchaseInvoice.actions.create_payment_entry',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    public $translateKey = 'finances.purchaseInvoice';

    /**
     * Kolom yang dicari teks bebas Search Bar DataTable2 (chip "Cari") --
     * lihat DataTable::getSearchScope().
     *
     * @var list<string>
     */
    protected static array $searchScope = ['code', 'external_note', 'tax_invoice_serial_number', 'supplier.name'];

    protected array $configColumns = [
        'withholding_amount' => [
            'type'      => 'currency',
            'show'      => false,
            'dependsOn' => ['items'],
        ],
        'printed_dpp_amount' => [
            'type'      => 'currency',
            'show'      => false,
            'dependsOn' => ['items'],
        ],
        'code' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'date' => [
            'type'  => 'date',
            'show'  => true,
            'order' => 1,
        ],
        'purchaseOrder' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
        'supplier' => [
            'show'      => true,
            'order'     => 3,
            'groupable' => true,
        ],
        'status' => [
            'show'  => true,
            'order' => 4,
        ],
        'currency' => [
            'groupable' => true,
        ],
        'branch' => [
            'hidden'     => true,
            'groupable'  => false,
            'searchable' => false,
        ],
        'base_currency_code' => [
            'hidden' => true,
        ],
        'exchange_rate_id'              => ['ignore' => true],
        'exchange_rate_type'            => ['ignore' => true],
        'exchange_rate_date'            => ['ignore' => true],
        'exchange_rate_source'          => ['ignore' => true],
        'exchange_rate_override_reason' => ['ignore' => true],
        'exchange_rate_override_by_id'  => ['ignore' => true],
        'amount_base_currency'          => [
            'hidden' => true,
        ],
        'outstanding_amount_base_currency' => [
            'hidden' => true,
        ],
        'paid_amount_base_currency' => [
            'hidden' => true,
        ],
        'credited_amount' => [
            'type' => 'currency',
        ],
        'supplier_name' => [
            'ignore' => true,
        ],
        'expenseHeadAccount',
        'creditAccount',
        'returnAgainst',
        'items' => [
            'show'  => true,
            'order' => 10,
        ],
        'paymentSchedules',
        'tax_invoice_transaction_code' => [
            'valueTrans' => 'finances.taxInvoice.transaction_code.options',
            'groupable'  => true,
        ],
        'tax_invoice_serial_number' => [
            'digitsOnly' => true,
        ],
        'tax_invoice_date' => [
            'type' => 'date',
        ],
        'tax_invoice_dpp_amount' => [
            'type' => 'currency',
        ],
        'tax_invoice_ppn_amount' => [
            'type' => 'currency',
        ],
        'tax_invoice_ppnbm_amount' => [
            'type' => 'currency',
        ],
    ];

    /**
     * `override_exchange_rate`: menyimpan kurs yang berbeda dari kurs master, dengan alasan (U-10-2; `InvoiceRateOverride`).
     */
    protected static function extraPermissions(): array {
        return ['override_exchange_rate', 'record_tax_invoice'];
    }

    protected static function loadRelationsOnShow() {
        return [
            'items',
            'items.purchaseOrderItem',
            'items.purchaseOrderItem.item',
            'items.purchaseReceiptItem',
            'items.purchaseReceiptItem.item',
            'items.item',
            'items.unit',
            'items.targetWarehouse',
            'items.tax',
            'items.taxes',
            'branch',
            'currency',
            'supplier',
            'purchaseOrder',
            'paymentSchedules',
            'paymentSchedules.paymentMethod',
            'expenseHeadAccount',
            'creditAccount',
            'returnAgainst',
        ];
    }

    public function returnAgainst() {
        return $this->belongsTo(PurchaseInvoice::class, 'return_against_id');
    }

    public function expenseHeadAccount() {
        return $this->belongsTo(Account::class, 'expanse_head_account_id');
    }

    public function creditAccount() {
        return $this->belongsTo(Account::class, 'credit_account_id');
    }

    public function purchaseOrder() {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public static function relationPanel(): array {
        return [
            'title'   => 'purchase.purchaseOrder.panel.invoice.title',
            'columns' => [
                ['key' => 'code', 'label' => 'purchase.purchaseOrder.panel.invoice.code', 'align' => 'left'],
                ['key' => 'date', 'label' => 'purchase.purchaseOrder.panel.invoice.date', 'align' => 'left', 'format' => 'date'],
                ['key' => 'total', 'label' => 'purchase.purchaseOrder.panel.invoice.total', 'align' => 'right', 'format' => 'currency', 'aggregate' => 'sum', 'aggregate_key' => 'total_base'],
            ],
        ];
    }

    /**
     * `total` memakai `amount` (mata uang transaksi) supaya baris menampilkan
     * nilai asli dokumen. Baris total memakai `total_base`, karena invoice pada
     * satu PO boleh berbeda currency_code: lihat PurchaseInvoiceService saat
     * mengisi `currency_code` dari input, bukan mewarisi dari PO.
     */
    public function relationPanelRow(): array {
        return [
            'code'       => $this->code,
            'date'       => $this->date,
            'total'      => $this->amount,
            'total_base' => $this->amount_base_currency,
        ];
    }

    public static function relationPanelDetail(): array {
        return [
            'columns' => [
                ['key' => 'item', 'label' => 'purchase.purchaseOrder.columns.item', 'align' => 'left'],
                ['key' => 'quantity', 'label' => 'purchase.purchaseOrder.columns.quantity', 'align' => 'right', 'format' => 'number'],
            ],
            'eager' => ['items.item'],
        ];
    }

    public function relationPanelDetailRows(): array {
        return $this->items
            ->map(fn (PurchaseInvoiceItem $item): array => [
                'item'     => $item->item?->item_name ?? $item->item_name,
                'quantity' => $item->quantity,
            ])
            ->all();
    }

    public function items() {
        return $this->hasMany(PurchaseInvoiceItem::class)->orderBy('purchase_invoice_items.position')->orderBy('purchase_invoice_items.id');
    }

    public function supplier() {
        return $this->belongsTo(Supplier::class);
    }

    public function branch() {
        return $this->belongsTo(Branch::class);
    }

    public function currency() {
        return $this->belongsTo(Currency::class, 'currency_code');
    }

    public function paymentSchedules() {
        return $this->morphMany(PaymentSchedule::class, 'payment_scheduleable')
            ->orderBy('due_date', 'asc');
    }

    public function canCancel(): bool {
        $blockingStatuses = [
            FormStatus::PAID,
            FormStatus::PARTIALLY_PAID,
        ];

        foreach ($blockingStatuses as $status) {
            if (\in_array($status, (array) $this->status, true)) {
                return false;
            }
        }

        // Kueri turunan hanya di halaman rincian; jalur batal memeriksanya sendiri.
        return ! $this->isShowContext || ! $this->hasActiveDownstream();
    }

    public function hasActiveDownstream(): bool {
        return SourceDocumentGuard::activeDependents($this)->isNotEmpty();
    }

    /**
     * `tax_breakdown` dihitung ulang saat revisi di-approve (Finance Fase 3, Requirement 5.3); tidak boleh terbawa.
     *
     * @return array<int, string>
     */
    protected function amendExcludedColumns(): array {
        return [
            'tax_breakdown', 'paid_amount', 'credited_amount', 'exchange_rate_override_reason', 'exchange_rate_override_by_id',
            // Faktur Pajak Masukan menempel pada dokumen asal; nomornya unik, jadi revisi tidak membawanya (spek finance-tax-invoice-issue, Requirement 4.9).
            'tax_invoice_transaction_code', 'tax_invoice_serial_number', 'tax_invoice_date',
            'tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_ppnbm_amount',
        ];
    }

    /**
     * Halaman show memuat panel "Rincian Pajak" (Finance Fase 3, Requirement 10.2).
     */
    public static function hasTaxBreakdownPanel(): bool {
        return true;
    }
}
