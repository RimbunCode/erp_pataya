<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Migrasi 2026_12_31_200005 semula memakai nama kelas Quotation yang salah, sehingga templat Quotation tersimpan masih
 * membulatkan harga. Migrasi itu aman dijalankan ulang, jadi basis data yang sudah melewatinya menjalankannya lagi.
 */
return new class extends Migration
{
    public function up(): void {
        (require __DIR__ . '/2026_12_31_200005_fix_rounding_and_totals_in_stored_print_templates.php')->up();
    }

    public function down(): void {}
};
