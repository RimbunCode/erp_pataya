<?php

namespace App\Services\Core;

use App\Enums\FormStatus;
use Illuminate\Support\Facades\DB;

/**
 * Dokumen sumber (pesanan) dari pengiriman dan penerimaan (temuan QA akar H): harus aktif dan milik pihak yang sama.
 */
final class SourceDocumentGuard {
    /** Status yang tidak boleh menjadi sumber dokumen baru (sama dengan `isValidStatus` di frontend). */
    private const INACTIVE = [
        FormStatus::DRAFT,
        FormStatus::NEED_APPROVAL,
        FormStatus::CANCELED,
        FormStatus::REJECTED,
        FormStatus::DELETED,
        FormStatus::CLOSED,
        FormStatus::INACTIVE,
    ];

    /** Saat persetujuan hanya sumber yang sudah batal atau ditolak yang menggagalkan. */
    public const VOIDED = [FormStatus::CANCELED, FormStatus::REJECTED];

    /**
     * @param  ?string  $partyColumn  kolom pelanggan/pemasok pada dokumen sumber
     * @param  list<FormStatus>  $blocked
     * @return 'inactive'|'other_party'|null null bila sumber boleh dipakai atau tidak ditemukan (diurus aturan `exists`)
     */
    public static function problem(string $table, ?string $id, ?string $partyColumn = null, ?string $partyId = null, array $blocked = self::INACTIVE, bool $lock = false): ?string {
        $query = DB::table($table)->where('id', (string) $id);
        $row   = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null) {
            return null;
        }

        $statuses = (array) json_decode((string) $row->status, true);
        if ($row->deleted_at !== null || array_intersect(array_column($blocked, 'value'), $statuses) !== []) {
            return 'inactive';
        }

        $party = $partyColumn === null ? null : $row->{$partyColumn};

        return $party !== null && strcasecmp($party, (string) $partyId) !== 0 ? 'other_party' : null;
    }
}
