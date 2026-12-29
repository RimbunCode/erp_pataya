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

    /**
     * Adakah dokumen turunan yang masih berlaku (sudah disetujui dan tidak batal atau ditolak). Tanpa global scope,
     * supaya turunan di cabang lain ikut terhitung. Draft dan yang menunggu persetujuan tidak menahan pembatalan;
     * persetujuannya yang ditolak karena sumbernya batal.
     */
    public static function hasActiveDependent(string $table, string $sourceType, string $sourceId): bool {
        $query = DB::table($table)
            ->where('referenceable_type', $sourceType)
            ->where('referenceable_id', $sourceId)
            ->whereNull('deleted_at')
            ->whereNull('canceled_at');
        foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain('status', $inactive->value);
        }

        return $query->exists();
    }
}
