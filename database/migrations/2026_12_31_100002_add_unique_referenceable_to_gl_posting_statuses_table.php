<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris status posting per dokumen sumber (semua penulis memang begitu). Indeks unik membuat pembacaan berkunci
 * hanya mengunci barisnya, bukan celah indeks. Duplikat hanya mungkin dari data lama (migrasi baris aset): yang `skipped`
 * atau berstatus sama dengan baris yang dipertahankan dihapus. Bila masih ada dokumen dengan status yang bertentangan,
 * tidak ada lagi yang dihapus dan indeks unik tidak dibuat.
 */
return new class extends Migration
{
    private const UNIQUE = 'gl_posting_statuses_referenceable_unique';
    private const INDEX  = 'gl_posting_statuses_referenceable_type_referenceable_id_index';

    public function up(): void {
        if (Schema::hasIndex('gl_posting_statuses', self::UNIQUE)) {
            return;
        }

        $priority   = ['posted' => 0, 'failed' => 1, 'pending' => 2, 'skipped' => 3];
        $conflicts  = [];
        $duplicates = DB::table('gl_posting_statuses')
            ->select('referenceable_type', 'referenceable_id')
            ->groupBy('referenceable_type', 'referenceable_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        foreach ($duplicates as $duplicate) {
            $rows = DB::table('gl_posting_statuses')
                ->where('referenceable_type', $duplicate->referenceable_type)
                ->where('referenceable_id', $duplicate->referenceable_id)
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get(['id', 'status'])
                ->sortBy(fn (object $row): int => $priority[$row->status] ?? 4)
                ->values();
            $keeper    = $rows->shift();
            $redundant = $rows->filter(fn (object $row): bool => \in_array($row->status, ['skipped', $keeper->status], true));
            DB::table('gl_posting_statuses')->whereIn('id', $redundant->pluck('id'))->delete();
            if ($redundant->count() < $rows->count()) {
                $conflicts[] = "{$duplicate->referenceable_type}:{$duplicate->referenceable_id}";
            }
        }

        if ($conflicts !== []) {
            Log::warning('gl_posting_statuses: indeks unik tidak dibuat, ada status yang bertentangan.', ['documents' => $conflicts]);

            return;
        }

        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->unique(['referenceable_type', 'referenceable_id'], self::UNIQUE);
        });
        if (Schema::hasIndex('gl_posting_statuses', self::INDEX)) {
            Schema::table('gl_posting_statuses', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }

    public function down(): void {
        if (! Schema::hasIndex('gl_posting_statuses', self::UNIQUE)) {
            return;
        }

        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->index(['referenceable_type', 'referenceable_id'], self::INDEX);
            $table->dropUnique(self::UNIQUE);
        });
    }
};
