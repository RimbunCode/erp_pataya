<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aset tanpa lokasi memakai cabang dokumen pembeliannya, receipt lebih dulu lalu invoice (keputusan pemilik produk
 * 29 Desember 2026), dan cabang jadwal perawatan mengikuti cabang asetnya. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        $sources = [];
        foreach (['purchase_receipts' => 'purchase_receipt_id', 'purchase_invoices' => 'purchase_invoice_id'] as $table => $column) {
            // Kolom cabang dokumen ditambahkan saat aplikasi berjalan, bukan oleh migrasi: di database baru belum ada (dan belum ada datanya).
            if (Schema::hasColumn($table, 'branch_id')) {
                $sources[] = "(SELECT {$table}.branch_id FROM {$table} WHERE {$table}.id = assets.{$column})";
            }
        }
        if ($sources !== []) {
            $sources[] = 'NULL';
            DB::statement('UPDATE assets SET branch_id = COALESCE(' . implode(', ', $sources) . ') WHERE asset_location_id IS NULL');
        }

        DB::statement('UPDATE asset_maintenances SET branch_id = (SELECT assets.branch_id FROM assets WHERE assets.id = asset_maintenances.asset_id)');
    }

    /** Tidak dikembalikan: cabang hasil pengisian tidak bisa dibedakan dari yang diisi sesudahnya. */
    public function down(): void {}
};
