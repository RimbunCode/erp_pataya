<?php

namespace App\Services\Finances\Posting\Contexts;

use App\Enums\PostingDocumentType;
use App\Services\Finances\Ledger\ForeignAmount;
use Carbon\CarbonInterface;

/**
 * DTO netral-modul yang diserahkan modul bisnis ke Posting Engine (Finance Fase 2, Requirement 4.1). Hanya memuat
 * ID, tipe morph, angka bernama, akun master, dan baris beratribut barang; engine tidak mengenal model dokumen
 * (aturan ketergantungan P-8). Pabrik konteks hidup di domain pemilik dokumen.
 */
final readonly class PostingContext {
    public const VARIANT_NORMAL = 'normal';
    public const VARIANT_RETURN = 'return';

    /**
     * @param  array<string, float|int|string>  $amounts  jumlah bernama, mis. `['total' => 1500000.0, 'stock_total' => 0]`
     * @param  array<string, mixed>  $flags  mis. `['is_return' => true]`
     * @param  array<string, string>  $masterAccounts  peta peran => `accounts.id` dari konfigurasi master
     * @param  list<LineAttributes>  $lines  baris beratribut barang; kosong untuk dokumen tanpa barang
     * @param  array{type: string, id: string}|null  $party
     * @param  list<TaxComponentLine>  $taxComponents  komponen pajak invoice dari nilai tersimpan (Finance Fase 3); kosong = bentuk lama
     * @param  ForeignAmount|null  $controlForeign  jumlah asing + kurs baris akun kontrol (`receivable`/`payable`) invoice mata
     *                                              uang asing (Finance Fase 4, Requirement 3.3); semua angka lain konteks sudah dalam
     *                                              mata uang dasar. Null = dokumen mata uang dasar (bentuk lama).
     * @param  array{type: string, id: string}|null  $guardDocument  dokumen yang statusnya diperiksa guard cancel (default
     *                                                               sumber); mis. disposal aset memakai Sales Invoice
     * @param  list<AllocationLine>  $allocations  alokasi pembayaran untuk jurnal pelunasan (Finance Fase 4, Requirement 7.1;
     *                                             hanya Payment Entry berbendera `settlement`); pada konteks itu
     *                                             `controlForeign` adalah jumlah asing uang muka
     * @param  array<string, string>  $pinnedAccounts  peta peran => `accounts.id` yang saldonya sedang dipindahkan di buku
     *                                                 besar (reklasifikasi uang muka); mendahului akun master dan profil
     * @param  ForeignAmount|null  $destinationForeign  jumlah asing sisi tujuan transfer internal lintas mata uang (T-4a, 13 Desember 2026);
     *                                                  `controlForeign` memuat sisi asalnya. Null = tujuan bermata uang sama dengan asal
     */
    public function __construct(
        public PostingDocumentType $documentType,
        public string $sourceType,
        public string $sourceId,
        public CarbonInterface $transactionDate,
        public ?string $branchId,
        public array $amounts,
        public array $flags = [],
        public array $masterAccounts = [],
        public array $lines = [],
        public ?array $party = null,
        public ?string $description = null,
        public ?array $guardDocument = null,
        public array $ruleDocumentTypes = [],
        public array $taxComponents = [],
        public ?ForeignAmount $controlForeign = null,
        public array $allocations = [],
        public array $pinnedAccounts = [],
        public ?ForeignAmount $destinationForeign = null,
    ) {}

    /**
     * Tipe dokumen untuk mencocokkan kolom `document_type` aturan akun bersyarat bagi peran ini; default `documentType`.
     * `ruleDocumentTypes` (peta peran => tipe) dipakai mis. oleh pelepasan aset agar `revenue`/`discount` di-resolve
     * sebagai Sales Invoice (akun sama dengan jurnal SI sumber).
     */
    public function ruleTypeFor(string $role): PostingDocumentType {
        return $this->ruleDocumentTypes[$role] ?? $this->documentType;
    }

    /**
     * Tipe dokumen yang statusnya diperiksa guard cancel; default sumber (Q-P2-13).
     */
    public function guardType(): string {
        return $this->guardDocument['type'] ?? $this->sourceType;
    }

    public function guardId(): string {
        return (string) ($this->guardDocument['id'] ?? $this->sourceId);
    }

    public function isReturn(): bool {
        return (bool) ($this->flags['is_return'] ?? false);
    }

    /**
     * Varian dokumen untuk aturan akun bersyarat (Requirement 12.1): `return` bila berbendera `is_return`.
     */
    public function variant(): string {
        return $this->isReturn() ? self::VARIANT_RETURN : self::VARIANT_NORMAL;
    }

    public function amount(string $name): float {
        return (float) ($this->amounts[$name] ?? 0);
    }

    public function flag(string $name, mixed $default = null): mixed {
        return $this->flags[$name] ?? $default;
    }
}
