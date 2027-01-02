<?php

namespace App\Models\CRM;

use App\Models\Core\CoreSetting;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\SourceDocumentGuard;
use App\Services\CRM\QuotationService;
use App\Traits\DataTable;
use App\Traits\ExposesOrderWithholding;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class Quotation extends Model {
    use DataTable, ExposesOrderWithholding, HasUlids, SoftDeletes, Submitable;

    /**
     * Nama template cetak untuk tiap jenis surat. Dipakai QuotationController::print()
     * untuk memilih template dan QuotationPrintTemplateSeeder untuk membuatnya.
     */
    public const PRINT_TEMPLATE_BY_TYPE = [
        'spare_part' => 'Default - Quotation Spare Part',
        'new_unit'   => 'Default - Quotation New Unit',
        'rental'     => 'Default - Quotation Rental',
    ];

    public static string $service = QuotationService::class;
    protected $guarded            = ['id'];
    public $keyBreadcrumb         = 'code';
    public $translateKey          = 'crm.quotation';
    public string $formComponent  = 'CRM/Quotations/Form';
    protected $appends            = ['issued_date', 'withholding_amount'];
    protected $casts              = [
        'date'         => 'datetime',
        'valid_until'  => 'date',
        'basic_amount' => 'float',
        'tax_amount'   => 'float',
        'amount'       => 'float',
    ];

    /**
     * Aksi sama dengan tombol di CRM/Quotations/Show.jsx.
     */
    public static function expectedRelationPanels(): array {
        return [
            SalesOrder::class => [
                'action' => [
                    'route'      => 'salesOrders.create',
                    'params'     => ['ref' => 'quotation/{id}'],
                    'label'      => 'crm.quotation.actions.create_sales_order',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    protected static string $defaultFormatCode = '@[branch_code]/QTN-@[iiii]/@[yy]';

    public function codeRelations() {
        return [
            'branch_code:branch.code',
            'branch_name:branch.name',
        ];
    }

    protected array $configColumns = [
        'withholding_amount' => [
            'type'      => 'currency',
            'show'      => false,
            'dependsOn' => ['items'],
        ],
        'code' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'customer' => [
            'show'      => true,
            'order'     => 1,
            'groupable' => true,
        ],
        'date' => [
            'show'  => true,
            'order' => 2,
        ],
        'valid_until' => [
            'show'  => true,
            'order' => 3,
        ],
        'amount' => [
            'show'           => true,
            'order'          => 4,
            'groupAggregate' => 'sum',
        ],
        'status' => [
            'show'  => true,
            'order' => 5,
        ],
        'type' => [
            'show'  => false,
            'order' => 6,
        ],
        'opportunity',
        'branch',
        'referenceable',
        'items' => [
            'show'  => true,
            'order' => 10,
        ],
        'sections' => [
            'show'  => false,
            'order' => 11,
        ],
        // Tanggal surat tanpa jam, untuk template cetak. `date` menyimpan jam juga.
        'issued_date' => [
            'type'      => 'date',
            'show'      => false,
            'dependsOn' => ['date'],
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'referenceable',
            'items',
            'items.item',
            'items.itemUnit',
            'items.tax',
            'items.taxes',
            'sections',
            'customer',
            'opportunity',
            'branch',
        ];
    }

    /**
     * Tanggal surat (tanpa jam) dalam zona waktu perusahaan, mis. 2026-09-22.
     */
    protected function issuedDate(): Attribute {
        return Attribute::get(function () {
            if (! $this->date) {
                return null;
            }

            $timezone = app(SettingsService::class)->get(CoreSetting::class)->timezone;

            return $this->date->copy()->timezone($timezone ?: config('app.timezone'))->toDateString();
        });
    }

    /** Masa berlaku sudah lewat menurut tanggal hari ini di zona perusahaan; hari terakhir masa berlaku masih sah. */
    public function isExpired(): bool {
        $timezone = app(SettingsService::class)->get(CoreSetting::class)->timezone ?: config('app.timezone');

        return $this->valid_until !== null && $this->valid_until->toDateString() < now($timezone)->toDateString();
    }

    public static function relationPanel(): array {
        return [
            'title'   => 'crm.quotation.panel.title',
            'columns' => [
                ['key' => 'code', 'label' => 'crm.quotation.panel.code', 'align' => 'left'],
                ['key' => 'status', 'label' => 'crm.quotation.panel.status', 'align' => 'left', 'format' => 'status'],
            ],
        ];
    }

    public function relationPanelRow(): array {
        return [
            'code'   => $this->code,
            'status' => $this->status,
        ];
    }

    public function referenceable() {
        return $this->morphTo('referenceable', 'referenceable_type', 'referenceable_id');
    }

    public function opportunity() {
        return $this->belongsTo(Opportunity::class);
    }

    public function customer() {
        return $this->belongsTo(Customer::class);
    }

    public function items() {
        return $this->hasMany(QuotationItem::class)->orderBy('quotation_items.position')->orderBy('quotation_items.id');
    }

    public function sections() {
        return $this->hasMany(QuotationSection::class)->orderBy('order');
    }

    /**
     * Kueri turunan hanya saat halaman rincian, supaya daftar tidak N+1; jalur batal memanggil
     * `hasActiveDownstream()` sendiri di bawah kunci baris.
     */
    public function canCancel(): bool {
        return ! $this->isShowContext || ! $this->hasActiveDownstream();
    }

    /** Pembatalan urut dari dokumen turunan: ditahan selama ada Sales Order atau Internal Order yang berlaku. */
    public function hasActiveDownstream(): bool {
        return SourceDocumentGuard::activeDependents($this)->isNotEmpty();
    }
}
