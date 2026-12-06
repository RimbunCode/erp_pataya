<?php

namespace App\Services\Report\Finance;

use App\Enums\Permission;
use App\Services\Core\PermissionChecker;
use Illuminate\Support\Facades\DB;

/**
 * Nama pihak pada laporan pihak (Finance Fase 5, Requirement 7.3 dan 7.5). Mengikuti U-5-7: nama hanya diberikan bila
 * pengguna boleh `select` modul pihaknya (hanya-pembuat dianggap tidak boleh).
 */
final class PartyDirectory {
    private const BATCH = 500;

    public function __construct(private readonly LedgerReferenceResolver $references) {}

    public function canName(PartySide $side, PermissionChecker $permissions): bool {
        return $this->references->allowed($permissions, $side->partyClass(), Permission::Select);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => nama; kosong tanpa izin. Pihak terhapus ikut diberi nama.
     */
    public function names(PartySide $side, array $ids, PermissionChecker $permissions): array {
        if (! $this->canName($side, $permissions)) {
            return [];
        }

        $class = $side->partyClass();
        $names = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            foreach ($class::query()->withTrashed()->whereKey($batch)->get(['id', 'name']) as $party) {
                $names[(string) $party->getKey()] = (string) $party->getAttribute('name');
            }
        }

        return $names;
    }

    /**
     * True bila pihak jenis sisi ini tercatat pada buku besar, atau ada pada tabelnya dan pengguna boleh `select`
     * modulnya: tanpa izin itu filter tidak dapat dipakai menebak keberadaan data master.
     */
    public function exists(PartySide $side, string $id, PermissionChecker $permissions): bool {
        if (DB::table('general_ledgers')->where('partyable_type', $side->morphClass())->where('partyable_id', $id)->exists()) {
            return true;
        }
        $class = $side->partyClass();

        return $this->canName($side, $permissions) && DB::table((new $class)->getTable())->where('id', $id)->exists();
    }
}
