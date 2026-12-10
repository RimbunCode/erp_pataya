<?php

namespace App\Services\Finances\Ledger\Branch;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alokasi pembayaran aktif yang sisi pemberinya bercabang berbeda dari dokumen yang dilunasi (Finance G1b, U-G1b-3; review
 * putaran 3, I-1, 10 Desember 2026). SATU definisi yang dipakai hitungan backfill dan peringatan laporan per cabang, supaya
 * keduanya selalu sepakat.
 *
 * Cabang dibaca dari DOKUMEN, bukan dari jurnal: sisi pemberi adalah Payment Entry (alokasi `invoice` dan
 * `advance_application`) atau, pada alokasi `credit_note` yang tidak punya Payment Entry, faktur retur pada
 * `source_type`/`source_id` (tabel faktur yang sama dengan dokumen sasarannya). Sisi yang tidak bercabang tidak dihitung.
 *
 * Kolom `branch_id` dokumen adalah kolom runtime (`Submitable`), jadi keberadaannya diperiksa dulu, sekali per instance.
 */
final class CrossBranchAllocations {
    /** Cabang sisi pemberi: Payment Entry, atau faktur retur bila alokasinya nota kredit. */
    private const GIVER_BRANCH = 'COALESCE(pe.branch_id, src.branch_id)';

    /** @var array<string, string>|null */
    private ?array $tables = null;

    /**
     * Dokumen yang dilunasi alokasi (faktur penjualan dan pembelian) beserta tabelnya, hanya bila kolom cabangnya ada.
     *
     * @return array<string, string> morph class => nama tabel
     */
    public function documentTables(): array {
        if ($this->tables !== null) {
            return $this->tables;
        }
        $this->tables = [];
        if (! Schema::hasTable('payment_allocations') || ! Schema::hasColumn('payment_entries', 'branch_id')) {
            return $this->tables;
        }
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $class) {
            $model = new $class;
            if (Schema::hasColumn($model->getTable(), 'branch_id')) {
                $this->tables[$model->getMorphClass()] = $model->getTable();
            }
        }

        return $this->tables;
    }

    /**
     * Alokasi lintas cabang atas satu jenis dokumen. Kolom pada query: `pa` (alokasi), `d` (dokumen yang dilunasi),
     * `pe` (Payment Entry, bisa kosong), dan `src` (faktur retur, bisa kosong).
     *
     * @param  string|null  $branchId  hanya alokasi yang melibatkan cabang ini pada salah satu sisinya
     */
    public function query(string $morph, string $table, ?string $branchId = null): Builder {
        return DB::table('payment_allocations as pa')
            ->join("{$table} as d", 'd.id', '=', 'pa.allocatable_id')
            ->leftJoin('payment_entries as pe', 'pe.id', '=', 'pa.payment_entry_id')
            ->leftJoin("{$table} as src", function ($join) use ($morph): void {
                $join->on('src.id', '=', 'pa.source_id')->where('pa.source_type', '=', $morph);
            })
            ->where('pa.allocatable_type', $morph)
            ->where('pa.status', 'active')
            ->whereNotNull('d.branch_id')
            ->whereRaw(self::GIVER_BRANCH . ' IS NOT NULL')
            ->whereRaw(self::GIVER_BRANCH . ' <> d.branch_id')
            ->when($branchId !== null, fn (Builder $q) => $q->where(
                fn (Builder $either) => $either->whereRaw(self::GIVER_BRANCH . ' = ?', [$branchId])->orWhere('d.branch_id', $branchId),
            ));
    }
}
