<?php

namespace Database\Seeders;

use App\Models\Finances\Account;
use App\Models\Finances\PaymentMethod;
use Illuminate\Database\Seeder;

/** Metode pembayaran umum, hanya bila belum ada satu pun (termasuk yang terhapus lunak). Butuh `AccountSeeder`. */
class PaymentMethodSeeder extends Seeder {
    private const array METHODS = [
        ['name' => 'Tunai', 'account' => '1211', 'description' => 'Uang tunai diterima atau dibayar langsung.'],
        ['name' => 'Kas Kecil', 'account' => '1212', 'description' => 'Pengeluaran kecil sehari-hari.'],
        ['name' => 'Transfer Bank', 'account' => '1221', 'description' => 'Transfer antar rekening, termasuk virtual account.'],
        ['name' => 'QRIS', 'account' => '1221', 'description' => 'Pembayaran QRIS yang masuk ke rekening bank.'],
        ['name' => 'Kartu Debit/Kredit', 'account' => '1221', 'description' => 'Pembayaran kartu lewat mesin EDC.'],
        ['name' => 'Cek/Giro', 'account' => '1221', 'description' => 'Cek atau bilyet giro yang dicairkan ke rekening bank.'],
    ];

    public function run(): void {
        if (PaymentMethod::query()->withTrashed()->exists()) {
            return;
        }

        foreach (self::METHODS as $method) {
            PaymentMethod::query()->create([
                'name'               => $method['name'],
                'description'        => $method['description'],
                'default_account_id' => Account::query()->where('account_number', $method['account'])->whereIn('account_type', ['cash', 'bank'])->where('is_group', false)->value('id'),
            ]);
        }
    }
}
