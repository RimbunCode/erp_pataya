<?php

namespace Database\Seeders;

use App\Models\Finances\PaymentTermTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Termin pembayaran umum, hanya bila belum ada satu pun (termasuk yang terhapus lunak). */
class PaymentTermTemplateSeeder extends Seeder {
    /** Nama => daftar [jatuh tempo (hari sesudah tanggal faktur), porsi faktur (%)] */
    private const array TERMS = [
        'Tunai (COD)'                    => [[0, 100]],
        'Net 7 Hari'                     => [[7, 100]],
        'Net 14 Hari'                    => [[14, 100]],
        'Net 30 Hari'                    => [[30, 100]],
        'Net 45 Hari'                    => [[45, 100]],
        'Net 60 Hari'                    => [[60, 100]],
        'DP 50%, Sisa 30 Hari'           => [[0, 50], [30, 50]],
        'DP 30%, Sisa 30 Hari'           => [[0, 30], [30, 70]],
        'Cicilan 3 Kali (30/60/90 Hari)' => [[30, 34], [60, 33], [90, 33]],
    ];

    public function run(): void {
        if (PaymentTermTemplate::query()->withTrashed()->exists()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::TERMS as $name => $items) {
                PaymentTermTemplate::query()->create(['name' => $name])->items()->createMany(array_map(
                    static fn (array $item): array => ['due_date_based_on' => 'days_after_invoice_date', 'credit_period' => $item[0], 'invoice_portion' => $item[1]],
                    $items,
                ));
            }
        });
    }
}
