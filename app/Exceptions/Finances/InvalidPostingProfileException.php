<?php

namespace App\Exceptions\Finances;

use RuntimeException;

/**
 * Posting Profile tidak valid atau transisi statusnya tidak diizinkan (Finance Fase 2, Requirement 2.2-2.4):
 * profil `active` tumpang-tindih, akun group/nonaktif/terhapus, mengubah profil yang bukan `draft`, rentang tanggal
 * terbalik. Pesan berlokalisasi lewat `lang/{id,en}/finances/postingProfile.php` (`errors.*`).
 */
class InvalidPostingProfileException extends RuntimeException {
    public static function invalidRange(): self {
        return new self(__('finances/postingProfile.errors.invalid_range'));
    }

    public static function overlap(string $profileName, string $from, ?string $to): self {
        return new self(__('finances/postingProfile.errors.overlap', [
            'name' => $profileName,
            'from' => $from,
            'to'   => $to ?? __('finances/postingProfile.open_ended'),
        ]));
    }

    public static function notDraft(string $status): self {
        return new self(__('finances/postingProfile.errors.not_draft', ['status' => $status]));
    }

    public static function copyFromDraft(): self {
        return new self(__('finances/postingProfile.errors.copy_draft'));
    }

    public static function notActive(string $status): self {
        return new self(__('finances/postingProfile.errors.not_active', ['status' => $status]));
    }

    public static function versionStartsBeforePrevious(string $previousFrom): self {
        return new self(__('finances/postingProfile.errors.version_starts_before_previous', ['from' => $previousFrom]));
    }

    public static function versionNotContiguous(string $expectedFrom): self {
        return new self(__('finances/postingProfile.errors.version_not_contiguous', ['from' => $expectedFrom]));
    }

    public static function versionEndsBeforePrevious(?string $previousTo): self {
        return new self(__('finances/postingProfile.errors.version_ends_before_previous', ['to' => $previousTo ?? __('finances/postingProfile.open_ended')]));
    }

    /**
     * Aktivasi ditolak: profil menjangkau tanggal cutover diskon terpisah yang sudah terisi tetapi tidak memetakan
     * peran `discount` untuk jenis dokumen itu (keputusan pemilik produk 22 November 2026, Requirement 14.4).
     *
     * @param  bool  $requiresDocumentRule  Purchase Invoice: wajib aturan bersyarat `document_type = purchase_invoice`
     */
    public static function discountUnmappedAfterCutover(string $role, string $documentLabel, string $from, bool $requiresDocumentRule = false): self {
        $key = $requiresDocumentRule ? 'discount_split_unmapped_purchase' : 'discount_split_unmapped';

        return new self(__("finances/postingProfile.errors.{$key}", ['role' => $role, 'document' => $documentLabel, 'from' => $from]));
    }

    /** Akun barang diterima belum ditagih dipakai peran lain, atau peran itu menunjuk akun berjenis lain (QA W5C-C4). */
    public static function stockReceivedMisused(string $account, string $role): self {
        return new self(__('finances/postingProfile.errors.stock_received_misused', ['account' => $account, 'role' => $role]));
    }

    /** Faktur dari Purchase Order hanya menutup akun barang diterima bila akun beban bawaannya sama (QA V-01). */
    public static function expenseNotStockReceived(string $expected, string $actual): self {
        return new self(__('finances/postingProfile.errors.expense_not_stock_received', ['expected' => $expected, 'actual' => $actual]));
    }

    /** Faktur jasa atau aset akan mengendap di akun barang diterima, karena penerimaannya tidak mengkredit akun itu. */
    public static function nonStockUsesStockReceived(string $types): self {
        return new self(__('finances/postingProfile.errors.non_stock_uses_stock_received', ['types' => $types]));
    }

    public static function roleTooLong(int $max): self {
        return new self(__('finances/postingProfile.errors.field_too_long', ['field' => 'role', 'max' => $max]));
    }

    public static function referencedByNewerVersion(): self {
        return new self(__('finances/postingProfile.errors.delete_referenced'));
    }

    public static function roleRequired(): self {
        return new self(__('finances/postingProfile.errors.role_required'));
    }

    /**
     * @param  string  $problem  kunci `finances/posting.account_problems.*`
     */
    public static function accountProblem(string $role, string $accountLabel, string $problem): self {
        return new self(__('finances/postingProfile.errors.account_problem', [
            'role'    => $role,
            'account' => $accountLabel,
            'reason'  => __("finances/posting.account_problems.{$problem}"),
        ]));
    }
}
