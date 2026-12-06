<?php

namespace App\Services\Report;

use App\Enums\Permission;
use App\Models\Finances\GeneralLedger;
use App\Services\Core\PermissionChecker;
use Illuminate\Http\Request;

/**
 * Pemeriksaan akses baca laporan (spec modul-laporan, Req 6.1 dan 6.2).
 *
 * Laporan tidak punya kolom pembuat, jadi aturan only_creator dari modul sumber tidak bisa
 * diterapkan per baris. Pengguna yang hanya punya izin only_creator ditolak, supaya tidak
 * melihat total seluruh dokumen. Pengguna dengan izin penuh pada modul tetap boleh.
 */
final class ReportAccess {
    public static function canRead(Request $request, string $model): bool {
        return self::allows(PermissionChecker::forUser($request), $model);
    }

    public static function allows(PermissionChecker $checker, string $model): bool {
        return $checker->can($model, Permission::Select) && ! $checker->isOnlyCreator($model, Permission::Select);
    }

    /**
     * Isi buku besar (saldo akun kontrol, akun, kode dan deskripsi jurnal) pada laporan yang izinnya mengikuti modul lain:
     * aturan yang sama dengan laporan keuangan (Finance Fase 5, U-5-30). Tanpa ini datanya tidak boleh dikirim.
     */
    public static function canReadLedger(PermissionChecker $checker): bool {
        return self::allows($checker, GeneralLedger::class);
    }
}
