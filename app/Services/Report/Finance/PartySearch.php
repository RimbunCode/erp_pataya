<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pencarian pihak di server untuk filter buku besar pelanggan dan pemasok (Finance Fase 5, Task 14, U-5-37).
 *
 * Himpunan pihaknya sama dengan pilihan lama: pihak yang punya baris pada buku besar (pada cabang efektif bila
 * laporan dibatasi cabang), supaya batas cabang tidak melonggar. Hanya id dan nama yang keluar, dan hanya dengan izin
 * `select` modul pihaknya (U-5-7). Kata kunci dicocokkan sebagai teks biasa: `%`, `_`, dan karakter escape tidak
 * menjadi pola.
 */
final class PartySearch {
    /** Jumlah hasil sekali cari. */
    public const LIMIT = 20;

    /** Panjang kata kunci paling banyak; yang lebih panjang ditolak validasi. */
    public const MAX_KEYWORD_LENGTH = 100;

    /**
     * Karakter escape LIKE; dipilih agar sama pada MySQL dan SQLite. Pada SQL ditulis sebagai teks konstan (`escape '!'`),
     * bukan parameter: klausa ESCAPE harus konstan dan tidak boleh bergantung pada dukungan placeholder MySQL. SQL dan pola
     * disusun dari konstanta yang sama; nilainya konstanta kode, bukan input.
     */
    private const ESCAPE = '!';

    public function __construct(private readonly PartyDirectory $directory) {}

    /**
     * @param  string|null  $branchId  cabang efektif; null = semua cabang
     * @return array{options: list<array{value: string, label: string}>, truncated: bool}
     */
    public function search(PartySide $side, ?string $keyword, ?string $branchId, PermissionChecker $permissions, int $limit = self::LIMIT): array {
        if (! $this->directory->canName($side, $permissions)) {
            return ['options' => [], 'truncated' => false];
        }

        $class    = $side->partyClass();
        $inLedger = DB::table('general_ledgers')
            ->select('partyable_id')
            ->whereNull('deleted_at')
            ->where('partyable_type', $side->morphClass())
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId));

        $keyword = trim((string) $keyword);
        $rows    = $class::query()
            ->whereIn('id', $inLedger)
            ->when($keyword !== '', fn ($query) => $query->whereRaw("name like ? escape '" . self::ESCAPE . "'", [self::pattern($keyword)]))
            ->orderBy('name')->orderBy('id')
            // Satu lebih banyak dari batas, untuk mengetahui apakah hasilnya terpotong.
            ->limit($limit + 1)
            ->get(['id', 'name']);

        $options = $rows->take($limit)
            ->map(fn ($party) => ['value' => (string) $party->getKey(), 'label' => (string) $party->getAttribute('name')])
            ->values()->all();

        return ['options' => $options, 'truncated' => $rows->count() > $limit];
    }

    private static function pattern(string $keyword): string {
        $escape = self::ESCAPE;

        return '%' . str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $keyword) . '%';
    }
}
