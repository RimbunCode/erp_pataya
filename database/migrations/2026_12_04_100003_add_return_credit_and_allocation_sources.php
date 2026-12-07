<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finance Fase 4, Task 8: retur dan uang muka (Requirement 5.1, 5.6, 6; keputusan pemilik produk 4 Desember 2026, R1).
 *
 * 1. `payment_allocations`: alokasi nota kredit tidak punya Payment Entry, jadi `payment_entry_id` boleh kosong dan
 *    sumbernya dicatat pada `source_type`/`source_id` (faktur retur).
 * 2. `credited_amount` pada `sales_invoices`, `purchase_invoices`, dan `payment_schedules`: bagian yang diselesaikan
 *    TANPA uang lewat alokasi nota kredit (pada faktur asal: kredit yang diterima; pada faktur retur: kredit yang sudah
 *    dipakai). Tidak masuk `paid_amount`. Selama sakelar pelunasan mati nilainya selalu 0.
 * 3. `outstanding_amount` (kolom turunan) menjadi `... - paid_amount - credited_amount`; kolom `*_base_currency`
 *    mengikuti karena merujuk `outstanding_amount`.
 * 4. View laporan invoice: invoice yang baru terisi kredit berstatus `sebagian`.
 *
 * SQLite membangun ulang tabel saat kolom turunan diubah dan menolak selama ada view yang merujuknya, jadi view dilepas
 * lebih dulu. `$withinTransaction = false`: `PRAGMA foreign_keys = OFF` yang dipakai pembangunan ulang tidak berlaku di
 * dalam transaksi, sehingga tabel anak dapat ikut terhapus lewat cascade.
 *
 * JENDELA PEMELIHARAAN (MySQL 8): mengubah ekspresi kolom *stored generated* menyalin ulang tabel dan DDL tidak
 * transaksional. Jalankan dalam mode pemeliharaan (`php artisan down`, queue worker mati), ambil backup lebih dulu, dan
 * deploy kode bersama migrasi ini. Bila terhenti di tengah, jalankan ulang `migrate`: langkah yang sudah selesai
 * dilewati dan view dibuat ulang.
 *
 * Migrasi berikutnya yang membuat ulang view laporan invoice wajib memakai definisi di sini, bukan migrasi 2026-10-15.
 * CATATAN (Desember 2026): `2026_12_09_100001_count_only_posted_payments_in_report_invoice_views` sudah membuat ulang kedua view dengan
 * definisi ini ditambah syarat Payment Entry terposting; sumber definisi terbaru ada di sana, bukan di sini.
 *
 * `down()` ditolak bila sudah ada alokasi bersumber retur atau `credited_amount` selain 0: nilainya tidak dapat
 * direpresentasikan skema lama.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, string> tabel => kolom jumlah yang dikurangi */
    private const SETTLED_TABLES = [
        'sales_invoices'    => 'amount',
        'purchase_invoices' => 'amount',
        'payment_schedules' => 'payment_amount',
    ];

    private const SOURCE_INDEX = 'payment_allocations_source_status_index';

    /** @var array<string, string> view => migrasi pembuat definisi aslinya */
    private const VIEW_MIGRATIONS = [
        'report_sales'             => '2026_10_15_100200_create_report_sales_view.php',
        'report_sales_invoices'    => '2026_10_15_100400_create_report_sales_invoice_view.php',
        'report_purchase_invoices' => '2026_10_15_100500_create_report_purchase_invoice_view.php',
    ];

    public function up(): void {
        $this->allowAllocationsWithoutPayment();
        $this->dropViews();

        foreach (self::SETTLED_TABLES as $table => $amount) {
            if (! Schema::hasColumn($table, 'credited_amount')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->double('credited_amount')->default(0);
                });
            }
            $this->defineOutstanding($table, "{$amount} - paid_amount - credited_amount");
        }

        $this->createViews();
        $this->countCreditAsPartiallySettled('report_sales_invoices');
        $this->countCreditAsPartiallySettled('report_purchase_invoices');
    }

    public function down(): void {
        $this->assertReversible();
        $this->dropViews();

        foreach (self::SETTLED_TABLES as $table => $amount) {
            $this->defineOutstanding($table, "{$amount} - paid_amount");
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('credited_amount');
            });
        }

        $this->createViews();

        Schema::table('payment_allocations', function (Blueprint $blueprint): void {
            $blueprint->dropIndex(self::SOURCE_INDEX);
        });
        Schema::table('payment_allocations', function (Blueprint $blueprint): void {
            $blueprint->dropColumn(['source_type', 'source_id']);
        });
        Schema::table('payment_allocations', function (Blueprint $blueprint): void {
            $blueprint->foreignUlid('payment_entry_id')->nullable(false)->change();
        });
    }

    private function allowAllocationsWithoutPayment(): void {
        Schema::table('payment_allocations', function (Blueprint $blueprint): void {
            $blueprint->foreignUlid('payment_entry_id')->nullable()->change();
        });

        if (! Schema::hasColumn('payment_allocations', 'source_type')) {
            Schema::table('payment_allocations', function (Blueprint $blueprint): void {
                $blueprint->string('source_type')->nullable();
                $blueprint->ulid('source_id')->nullable();
            });
        }

        if (! Schema::hasIndex('payment_allocations', self::SOURCE_INDEX)) {
            Schema::table('payment_allocations', function (Blueprint $blueprint): void {
                $blueprint->index(['source_type', 'source_id', 'status'], self::SOURCE_INDEX);
            });
        }
    }

    private function defineOutstanding(string $table, string $expression): void {
        Schema::table($table, function (Blueprint $blueprint) use ($expression): void {
            $blueprint->double('outstanding_amount')->storedAs($expression)->change();
        });
    }

    private function assertReversible(): void {
        $sourced = DB::table('payment_allocations')->whereNull('payment_entry_id')->orWhereNotNull('source_type')->count();
        if ($sourced > 0) {
            throw new RuntimeException("down() ditolak: {$sourced} alokasi nota kredit tidak punya Payment Entry.");
        }

        foreach (array_keys(self::SETTLED_TABLES) as $table) {
            $credited = DB::table($table)->where('credited_amount', '<>', 0)->count();
            if ($credited > 0) {
                throw new RuntimeException("down() ditolak: {$credited} baris {$table} memuat kredit retur.");
            }
        }
    }

    private function dropViews(): void {
        foreach (array_keys(self::VIEW_MIGRATIONS) as $view) {
            DB::statement("DROP VIEW IF EXISTS {$view}");
        }
    }

    /** Membuat ulang view dengan menjalankan `up()` migrasi aslinya (satu sumber definisi). */
    private function createViews(): void {
        foreach (self::VIEW_MIGRATIONS as $file) {
            $migration = require __DIR__ . '/' . $file;
            $migration->up();
        }
    }

    /**
     * Mengganti satu syarat `payment_status` pada definisi view yang baru dibuat: kredit retur juga berarti sebagian.
     * Definisinya dibaca dari berkas migrasi asli, jadi tidak disalin ke sini.
     */
    private function countCreditAsPartiallySettled(string $view): void {
        $source = file_get_contents(__DIR__ . '/' . self::VIEW_MIGRATIONS[$view]);
        if (preg_match("/<<<'SQL'\\R(.*?)\\R\\s*SQL\\)/s", (string) $source, $match) !== 1) {
            throw new RuntimeException("Definisi view {$view} tidak ditemukan pada migrasi aslinya.");
        }

        $sql = preg_replace('/WHEN (\w+)\.paid_amount > 0 THEN \'sebagian\'/', "WHEN $1.paid_amount + $1.credited_amount > 0 THEN 'sebagian'", $match[1], -1, $count);
        if ($count !== 1) {
            throw new RuntimeException("Syarat status 'sebagian' pada view {$view} tidak dapat diganti.");
        }

        DB::statement("DROP VIEW IF EXISTS {$view}");
        DB::statement($sql);
    }
};
