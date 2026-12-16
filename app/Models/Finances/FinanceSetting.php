<?php

namespace App\Models\Finances;

use App\Enums\PostingDocumentType;
use App\Models\Core\ModuleSetting;
use App\Services\Finances\Currency\Decimal;
use App\Services\Report\Finance\AgingBuckets;
use Closure;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceSetting extends ModuleSetting {
    use HasFactory;

    /** Eksekusi posting GL (D-1 opsi C, 2026-11-21): `inline` = dalam transaksi dokumen, `queue` = lewat antrean. */
    public const POSTING_EXECUTION_INLINE = 'inline';

    public const POSTING_EXECUTION_QUEUE = 'queue';
    public const POSTING_EXECUTIONS      = [self::POSTING_EXECUTION_INLINE, self::POSTING_EXECUTION_QUEUE];

    /**
     * Kolom tanggal cutover posting diskon terpisah per jenis dokumen (Finance Fase 2, Requirement 14.1): nama logis
     * `finance_discount_split_from.{type}`. Null = tidak aktif.
     */
    public const DISCOUNT_SPLIT_COLUMNS = [
        'sales_invoice'    => 'discount_split_from_sales_invoice',
        'purchase_invoice' => 'discount_split_from_purchase_invoice',
    ];

    /**
     * Jenis dokumen yang memiliki cutover pemisahan baris pajak (`finance_tax_split_from.{type}`, Requirement 7.5).
     *
     * @var list<string>
     */
    public const TAX_SPLIT_DOCUMENT_TYPES = ['sales_invoice', 'purchase_invoice'];

    /** Batas atas `finance_payment_tolerance` dalam mata uang dasar (Finance Fase 4, Requirement 7.8). */
    public const PAYMENT_TOLERANCE_MAX = '1000';

    public string $translateKey = 'finances.setting';

    // Dedicated module so role profiles in AdministratorSeeder cannot
    // implicitly open this page to non-admin roles (Requirement 9.4).
    // Access is granted explicitly in ModuleSettingPermissionSeeder.
    protected static ?string $permissionModule = 'Setting';

    /**
     * Batas toleransi dijaga di model agar setiap penulisan lewat model terkena (perintah operator,
     * `updateInternal()`, kode lain), keputusan pemilik produk 4 Desember 2026.
     */
    protected static function booted(): void {
        parent::booted();

        // Penegakan periode tidak boleh dimatikan selama ada tahun buku yang `closed` (keputusan pemilik produk 7 Desember
        // 2026): tanpa penegakan, `hard_closed` tidak menahan posting dan saldo laba rugi tahun tertutup dapat bergeser.
        static::saving(function (self $setting): void {
            if (! $setting->exists || ! $setting->isDirty('enforce_fiscal_period') || $setting->enforce_fiscal_period || ! (bool) $setting->getOriginal('enforce_fiscal_period')) {
                return;
            }

            // Dibaca dengan kunci bersama: bila penutupan tahun sedang berjalan (kunci eksklusif pada baris tahun), penjaga
            // menunggu sampai selesai lalu melihat tahun `closed`. `YearEndClosingService` tidak pernah mengunci setting,
            // jadi urutan setting lalu tahun tidak membentuk siklus kunci.
            $closed = FiscalYear::query()->where('status', FiscalYear::STATUS_CLOSED)->orderBy('start_date')->sharedLock()->pluck('name');
            if ($closed->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'enforce_fiscal_period' => __('finances/fiscalPeriod.errors.enforcement_year_closed', ['years' => $closed->take(5)->implode(', ')]),
                ]);
            }
        });

        static::saving(function (self $setting): void {
            if (! $setting->isDirty('payment_tolerance')) {
                return;
            }

            $value = $setting->getAttributes()['payment_tolerance'] ?? null;
            if (! is_numeric($value) || Decimal::compare(Decimal::normalize($value), '0') < 0 || Decimal::compare(Decimal::normalize($value), self::PAYMENT_TOLERANCE_MAX) > 0) {
                throw ValidationException::withMessages([
                    'payment_tolerance' => __('finances/paymentAllocation.errors.tolerance_out_of_range', ['max' => self::PAYMENT_TOLERANCE_MAX]),
                ]);
            }
        });
    }

    protected function casts(): array {
        return [
            'singleton'                      => 'boolean',
            'tax_invoice_serial_range_start' => 'integer',
            'tax_invoice_serial_range_end'   => 'integer',
            'tax_invoice_serial_last_used'   => 'integer',
            'enforce_fiscal_period'          => 'boolean',
            'posting_executions'             => 'array',
            'tax_split_from'                 => 'array',
            'company_is_pkp'                 => 'boolean',
            'tax_engine_calc_enabled'        => 'boolean',
            'fx_max_age_days'                => 'integer',
            'fx_allow_inverse'               => 'boolean',
            'payment_allocation_enabled'     => 'boolean',
            'payment_tolerance'              => 'decimal:4',
            'aging_buckets'                  => 'array',
            'close_sequential'               => 'boolean',
            'pending_doc_check_types'        => 'array',
        ];
    }

    /**
     * Tanggal cutover posting diskon terpisah (`Y-m-d`) untuk jenis dokumen itu, atau null bila tidak aktif atau jenis
     * dokumen tidak mengenal posting diskon.
     *
     * Kolom sengaja TIDAK memakai cast `date`: halaman setting mengirim atribut apa adanya ke Inertia dan form mengirim
     * ulang seluruh nilai awal saat simpan, sehingga cast akan menghasilkan timestamp ISO yang ditolak `date_format:Y-m-d`.
     */
    public function discountSplitFrom(PostingDocumentType $type): ?string {
        $column = self::DISCOUNT_SPLIT_COLUMNS[$type->value] ?? null;
        $value  = $column === null ? null : $this->{$column};

        return $value === null || $value === '' ? null : substr((string) $value, 0, 10);
    }

    protected static function defaults(): array {
        return [
            'tax_invoice_serial_range_start' => 0,
            'tax_invoice_serial_range_end'   => 0,
            'tax_invoice_serial_last_used'   => 0,
            // PRD D-25 `finance_enforce_fiscal_period`; Q-P1-2: nonaktif dulu, diaktifkan manual.
            'enforce_fiscal_period' => false,
            // D-1 opsi C (2026-11-21): posting GL sinkron untuk semua jenis dokumen; `queue` hanya lewat sakelar.
            'posting_executions' => array_fill_keys(PostingDocumentType::values(), self::POSTING_EXECUTION_INLINE),
            // Requirement 14.1: posting diskon terpisah nonaktif sampai tanggal cutover diisi.
            'discount_split_from_sales_invoice'    => null,
            'discount_split_from_purchase_invoice' => null,
            // Finance Fase 3, Requirement 7.5: cutover pemisahan baris pajak per jenis dokumen; kosong = tidak aktif.
            'tax_split_from' => array_fill_keys(self::TAX_SPLIT_DOCUMENT_TYPES, null),
            // Finance Fase 3, Requirement 7.9 (`finance_company_is_pkp`, default true; menunggu D-12/Q-P3-2).
            'company_is_pkp' => true,
            // Finance Fase 3, Requirement 2.7 (`finance_tax_engine_calc_enabled`): true sejak migrasi Bagian B
            // (`2026_11_27_100001`); baris setting yang dibuat sesudahnya ikut aktif.
            'tax_engine_calc_enabled' => true,
            // Finance Fase 4, Requirement 2.1-2.2 (`finance_fx_max_age_days`, `finance_fx_allow_inverse`).
            'fx_max_age_days'  => 7,
            'fx_allow_inverse' => true,
            // Finance Fase 4, Requirement 7.8 dan 12.1 (`finance_payment_allocation_enabled`, `finance_payment_tolerance`).
            'payment_allocation_enabled' => false,
            'payment_tolerance'          => 0,
            // Finance Fase 5, Requirement 7.1 (`finance_aging_buckets`): batas hari umur piutang/utang; null = bawaan.
            'aging_buckets' => AgingBuckets::DEFAULT,
            // Finance Fase 6, Task 2.4: `finance_close_sequential` (D-23, 4 Desember 2026: penutupan berurutan, default
            // true) dan `finance_pending_doc_check_types` (jenis dokumen yang diperiksa `PendingDocumentsCheck`, Task 4;
            // null = bawaan check itu).
            'close_sequential'        => true,
            'pending_doc_check_types' => null,
            // Finance Fase 6, Task 12: kunci masa pajak PPN (`finance_tax_lock_date`); null = tanpa kunci.
            'tax_lock_date' => null,
        ];
    }

    public static function rules(): array {
        return [
            // Kolom NOT NULL default 0: null harus ditolak validasi (422), bukan lolos lalu 500.
            'tax_invoice_serial_range_start' => ['sometimes', 'required', 'integer', 'min:0'],
            'tax_invoice_serial_range_end'   => ['sometimes', 'required', 'integer', 'min:0'],
            'tax_invoice_serial_last_used'   => ['sometimes', 'required', 'integer', 'min:0'],
            'enforce_fiscal_period'          => ['sometimes', 'required', 'boolean'],
            // Requirement 14.1: kosong = nonaktif. Validasi peran `discount` terpetakan (14.4) ada di SettingsService.
            'discount_split_from_sales_invoice'    => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'discount_split_from_purchase_invoice' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Setting FX Engine (Finance Fase 4, Requirement 2.1-2.2): dibuka di halaman Pengaturan Keuangan
            // (keputusan pemilik produk 2026-11-28). Kolom NOT NULL: null ditolak validasi (422).
            'fx_max_age_days'  => ['sometimes', 'required', 'integer', 'min:0', 'max:3650'],
            'fx_allow_inverse' => ['sometimes', 'required', 'boolean'],
            // Penutupan periode (Finance Fase 6, Task 2.4). Kolom NOT NULL: null ditolak validasi (422).
            'close_sequential'        => ['sometimes', 'required', 'boolean'],
            'pending_doc_check_types' => ['sometimes', 'nullable', 'array', static function (string $attribute, mixed $value, Closure $fail): void {
                $types = \is_array($value) ? $value : [];
                // Elemen harus string (elemen bertingkat ditolak sebelum dibandingkan) dan jenis dokumen posting yang dikenal.
                if (array_filter($types, static fn (mixed $type): bool => ! \is_string($type)) !== [] || array_diff($types, PostingDocumentType::values()) !== []) {
                    $fail(__('finances/setting.closing.pending_doc_check_types_invalid'));
                }
            }],
            // Umur piutang/utang (Finance Fase 5, Requirement 7.1): tiga batas hari yang naik; kosong = bawaan. Satu
            // aturan untuk seluruh array, karena halaman setting mengirim balik setiap kunci aturan.
            'aging_buckets' => ['sometimes', 'nullable', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! AgingBuckets::isValid($value)) {
                    $fail(__('report.finance.aging.invalid_buckets', ['count' => AgingBuckets::COUNT, 'max' => AgingBuckets::MAX_DAYS]));
                }
            }],
        ];
    }

    public static function readonlyColumns(): array {
        // Maintained exclusively by TaxInvoiceSerialAllocator (Requirement 7.6).
        return ['tax_invoice_serial_last_used'];
    }

    /**
     * Kolom yang tidak muncul di halaman Finance Settings dan tidak dapat ditulis lewat form pengaturan umum:
     * `posting_executions` hanya ditulis `PostingExecutionService` (izin `switch_posting_mode`). Setting
     * `posting_modes` dihapus 2026-11-22 (Q-P2-23, opsi A): engine selalu aktif.
     *
     * @return array<string, mixed>
     */
    public static function internalRules(): array {
        return [
            'posting_executions'   => ['required', 'array:' . implode(',', PostingDocumentType::values())],
            'posting_executions.*' => ['string', Rule::in(self::POSTING_EXECUTIONS)],
            // Setting Tax Engine (Fase 3): ditulis hanya oleh service/migrasi khusus, bukan halaman setting umum.
            'tax_split_from'          => ['required', 'array:' . implode(',', self::TAX_SPLIT_DOCUMENT_TYPES)],
            'tax_split_from.*'        => ['nullable', 'date_format:Y-m-d'],
            'company_is_pkp'          => ['required', 'boolean'],
            'tax_engine_calc_enabled' => ['required', 'boolean'],
            // Jurnal pelunasan (Fase 4): ditulis hanya lewat `PaymentSettlementSwitch`; menyalakan sakelar diperiksa
            // `SettingsService::updateInternal()` terhadap `SettlementReadiness` (Requirement 12.2).
            'payment_allocation_enabled' => ['required', 'boolean'],
            // Batas atas (dan pesannya) dijaga model, lihat `booted()`.
            'payment_tolerance' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            // Kunci masa pajak PPN (Fase 6, Task 12): ditulis hanya lewat `TaxPeriodLockService::change()` (izin
            // `lock_tax_period`, alasan, dan riwayat), bukan halaman setting umum. Tanpa cast `date`: lihat `discountSplitFrom()`.
            'tax_lock_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
