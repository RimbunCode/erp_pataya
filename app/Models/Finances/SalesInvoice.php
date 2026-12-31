<?php

namespace App\Models\Finances;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\Currency;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\SalesInvoiceService;
use App\Traits\DataTable;
use App\Traits\ExposesInvoicePrintTax;
use App\Traits\GuardsGenericLookup;
use App\Traits\LimitsFinanceBranch;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesInvoice extends Model {
    use DataTable, ExposesInvoicePrintTax, GuardsGenericLookup, HasFactory, HasUlids, LimitsFinanceBranch, SoftDeletes, Submitable;

    public static string $service = SalesInvoiceService::class;
    public string $formComponent  = 'Finances/SalesInvoice/Form';
    protected $guarded            = ['id'];
    protected $casts              = [
        'date'                             => 'datetime',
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
        'tax_breakdown'                    => 'array',
    ];
    protected static string $defaultFormatCode = '@[branch_code]/SalesInvoice-@[iiii]/@[yy]';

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
     * Aksi sama dengan dropdown di Finances/SalesInvoice/Show.jsx. Tombol credit
     * note di dropdown itu bukan panel relasi dan tidak dideklarasikan di sini.
     */
    public static function expectedRelationPanels(): array {
        return [
            PaymentEntry::class => [
                'action' => [
                    'route'      => 'paymentEntries.create',
                    'params'     => ['ref' => 'salesInvoice/{id}'],
                    'label'      => 'finances.salesInvoice.actions.create_payment_entry',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    protected $appends = [
        'is_return',
        'dpp_amount',
        'withholding_amount',
        'printed_dpp_amount',
    ];

    protected function getIsReturnAttribute() {
        return $this->return_against_id != null;
    }

    public function getDppAmountAttribute(): ?float {
        if (! $this->relationLoaded('items')) {
            return null;
        }

        return (float) $this->items->sum('dpp_amount');
    }

    public $translateKey = 'finances.salesInvoice';

    /**
     * Kolom yang dicari teks bebas Search Bar DataTable2 (chip "Cari") --
     * lihat DataTable::getSearchScope().
     *
     * @var list<string>
     */
    protected static array $searchScope = ['code', 'external_note', 'tax_invoice_serial_number', 'customer.name'];

    protected array $configColumns = [
        'is_return' => [
            'dependsOn' => ['return_against_id'],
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
        'salesOrder' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
        'customer' => [
            'type'      => 'relation',
            'show'      => true,
            'order'     => 3,
            'groupable' => true,
        ],
        'status' => [
            'show'  => true,
            'order' => 4,
        ],
        'customerBranch' => [
            'disabledNavigation' => true,
        ],
        'currency' => [
            'groupable' => true,
        ],
        'currency_code' => [
            'hidden' => true,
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
        'amount' => [
            'type' => 'currency',
        ],
        'paid_amount' => [
            'type' => 'currency',
        ],
        'outstanding_amount' => [
            'type' => 'currency',
        ],
        'credited_amount' => [
            'type' => 'currency',
        ],
        'discount_amount' => [
            'type' => 'currency',
        ],
        'outstanding_amount_base_currency' => [
            'hidden' => true,
        ],
        'paid_amount_base_currency' => [
            'hidden' => true,
        ],
        'customer_branch_name' => [
            'ignore' => true,
        ],
        'customer_name' => [
            'ignore' => true,
        ],
        'incomeAccount',
        'debitAccount',
        'returnAgainst',
        'items' => [
            'show'  => true,
            'order' => 10,
        ],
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
        'dpp_amount' => [
            'type'      => 'currency',
            'show'      => false,
            'dependsOn' => ['items'],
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
     * Izin tambahan: menambah baris di luar dokumen sumber (ItemVariant/Asset bebas) --
     * harga/pajak baris itu berasal dari input (spec delivery-note-sales-invoice-off-source-items).
     * `override_exchange_rate`: menyimpan kurs yang berbeda dari kurs master, dengan alasan (U-10-2; `InvoiceRateOverride`).
     * `issue_tax_invoice`: mencatat, menandai dibatalkan, dan mencatat pengganti Faktur Pajak Keluaran hasil Coretax
     * (spek finance-tax-invoice-issue, U-FP-1).
     */
    protected static function extraPermissions(): array {
        return ['manage_off_source_items', 'override_exchange_rate', 'issue_tax_invoice'];
    }

    protected static function loadRelationsOnShow() {
        return [
            'salesOrder',
            'customer',
            'customerBranch',
            'branch',
            'currency',
            'items',
            'items.item',
            'items.tax',
            'items.taxes',
            'items.unit',
            'items.salesOrderItem',
            'items.salesOrderItem.item',
            'items.salesOrderItem.asset',
            'items.asset',
            'paymentSchedules',
            'paymentSchedules.paymentMethod',
            'incomeAccount',
            'debitAccount',
            'returnAgainst',
        ];
    }

    public static function relationPanel(): array {
        return [
            'title'   => 'finances.salesInvoice.panel.title',
            'columns' => [
                ['key' => 'code', 'label' => 'finances.salesInvoice.panel.code', 'align' => 'left'],
                ['key' => 'date', 'label' => 'finances.salesInvoice.panel.date', 'align' => 'left', 'format' => 'date'],
                ['key' => 'total', 'label' => 'finances.salesInvoice.panel.total', 'align' => 'right', 'format' => 'currency', 'aggregate' => 'sum', 'aggregate_key' => 'total_base'],
            ],
        ];
    }

    /**
     * `total` menampilkan mata uang transaksi, `total_base` yang dijumlahkan
     * untuk baris total, sama seperti PurchaseInvoice.
     */
    public function relationPanelRow(): array {
        return [
            'code'       => $this->code,
            'date'       => $this->date,
            'total'      => $this->amount,
            'total_base' => $this->amount_base_currency,
        ];
    }

    public function returnAgainst() {
        return $this->belongsTo(SalesInvoice::class, 'return_against_id');
    }

    public function salesOrder() {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function items() {
        return $this->hasMany(SalesInvoiceItem::class)->orderBy('sales_invoice_items.position')->orderBy('sales_invoice_items.id');
    }

    /**
     * Riwayat Faktur Pajak Keluaran faktur ini. Tidak ikut disalin saat amend (`amendExcludedRelations()`).
     */
    public function taxInvoices() {
        return $this->hasMany(SalesInvoiceTaxInvoice::class, 'sales_invoice_id');
    }

    public function customer() {
        return $this->belongsTo(Customer::class);
    }

    public function customerBranch() {
        return $this->belongsTo(Branch::class, 'customer_branch_id');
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

    public function debitAccount() {
        return $this->belongsTo(Account::class, 'debit_account_id');
    }

    public function incomeAccount() {
        return $this->belongsTo(Account::class, 'income_account_id');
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
            // Faktur Pajak dibuat di Coretax untuk dokumen asal; revisi tidak membawanya (nomor unik; spek finance-tax-invoice-issue, Requirement 4.9).
            'tax_invoice_transaction_code', 'tax_invoice_serial_number', 'tax_invoice_date',
            'tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_ppnbm_amount',
        ];
    }

    /**
     * Riwayat Faktur Pajak punya indeks unik pada nomor dan tertaut ke dokumen asal; tidak boleh direplikasi ke revisi.
     *
     * @return array<int, string>
     */
    protected function amendExcludedRelations(): array {
        return ['taxInvoices'];
    }

    /**
     * Halaman show memuat panel "Rincian Pajak" (Finance Fase 3, Requirement 10.2).
     */
    public static function hasTaxBreakdownPanel(): bool {
        return true;
    }
}
