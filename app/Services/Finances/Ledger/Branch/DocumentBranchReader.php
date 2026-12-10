<?php

namespace App\Services\Finances\Ledger\Branch;

use App\Services\Finances\InListLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Membaca kolom `branch_id` dokumen langsung dari database (query builder: tanpa global scope, sehingga dokumen yang
 * di-soft-delete tetap terbaca; Requirement 1.2). Kolom `branch_id` model `Submitable` dibuat saat runtime oleh
 * `DataTable::initPermissions()`, jadi bisa saja belum ada (mis. skema uji): tabel tanpa kolom itu dibaca sebagai
 * "dokumen ada, tanpa cabang", tidak melempar galat (Requirement 1.3). Karena itu dry-run backfill tidak dapat membedakan masalah
 * skema dari dokumen yang memang tanpa cabang (alasan `document_without_branch`, daftar alasan dikunci Requirement 5.10); pembeda
 * hanya baris log peringatan di bawah, satu kali per tabel per instance.
 *
 * Cache hidup selama instance ini (didaftarkan `scoped`, jadi satu request/job): hasil `read()`/`preload()` per dokumen dan hasil
 * pemeriksaan kolom per tabel, termasuk "kolom tidak ada". Aman karena cabang dokumen yang sudah diajukan tidak berubah dan
 * kolom runtime tidak muncul/hilang di tengah satu request; `flush()` mengosongkan cache dokumen.
 */
final class DocumentBranchReader {
    /** @var array<string, bool> */
    private array $tablesWithBranch = [];

    /** @var array<string, array<string, array{exists: bool, branch: string|null}>> */
    private array $loaded = [];

    /**
     * @return array{exists: bool, branch: string|null}
     */
    public function read(string $table, string $id): array {
        if (isset($this->loaded[$table][$id])) {
            return $this->loaded[$table][$id];
        }

        $row = DB::table($table)->where('id', $id)->first($this->hasBranchColumn($table) ? ['id', 'branch_id'] : ['id']);

        return $this->loaded[$table][$id] = $this->summarize($row);
    }

    /**
     * @param  list<string>  $ids
     */
    public function preload(string $table, array $ids): void {
        $ids = array_values(array_unique(array_filter($ids, fn (string $id): bool => ! isset($this->loaded[$table][$id]))));
        if ($ids === []) {
            return;
        }

        $columns = $this->hasBranchColumn($table) ? ['id', 'branch_id'] : ['id'];
        foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
            foreach (DB::table($table)->whereIn('id', $batch)->get($columns) as $row) {
                $this->loaded[$table][(string) $row->id] = $this->summarize($row);
            }
        }
        // Id yang tidak ditemukan dicatat sebagai tidak ada, supaya `read()` tidak mengulang query per id.
        foreach ($ids as $id) {
            $this->loaded[$table][$id] ??= ['exists' => false, 'branch' => null];
        }
    }

    public function flush(): void {
        $this->loaded = [];
    }

    public function hasBranchColumn(string $table): bool {
        if (! isset($this->tablesWithBranch[$table])) {
            $this->tablesWithBranch[$table] = Schema::hasColumn($table, 'branch_id');
            if (! $this->tablesWithBranch[$table]) {
                Log::warning('Tabel dokumen sumber jurnal tidak punya kolom branch_id; dokumennya dibaca sebagai tanpa cabang.', ['table' => $table]);
            }
        }

        return $this->tablesWithBranch[$table];
    }

    /**
     * @return array{exists: bool, branch: string|null}
     */
    private function summarize(?object $row): array {
        if ($row === null) {
            return ['exists' => false, 'branch' => null];
        }

        $branch = $row->branch_id ?? null;

        return ['exists' => true, 'branch' => $branch === null || $branch === '' ? null : (string) $branch];
    }
}
