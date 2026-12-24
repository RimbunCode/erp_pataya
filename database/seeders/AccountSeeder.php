<?php

namespace Database\Seeders;

use App\Models\Core\Currency;
use App\Models\Finances\Account;
use Illuminate\Database\Seeder;

class AccountSeeder extends Seeder {
    /** Kategori arus kas akun neraca bawaan (metode tidak langsung; praktik umum, pemilik produk 24 Desember 2026). */
    private const array CASH_FLOW_CATEGORIES = [
        'cash'                => ['1211', '1212', '1221'],
        'operating'           => ['1231', '1241', '1251.1', '1260', '1271', '1272', '1280', '1290', '2211', '2212', '2214', '2221', '2230', '2240', '2250', '2310', '2320', '2330', '2350'],
        'non_cash_adjustment' => ['1120'],
        // Surplus revaluasi selalu berpasangan dengan nilai aset tetap, jadi keduanya saling meniadakan di investasi.
        'investing' => ['1110', '1130', '3300'],
        'financing' => ['2111', '3110', '3120', '3210', '3220'],
    ];

    /**
     * Seeder "buat bila belum ada": akun yang sudah ada (termasuk yang dihapus lunak) tidak pernah diubah, sehingga nama,
     * tipe, induk, dan saldo normal hasil penyesuaian admin tetap. Akun yang sudah ada tetap dipakai sebagai induk untuk
     * akun bawaan baru di bawahnya.
     */
    private function createAccounts(array $data, ?Account $accountParent = null): void {
        foreach ($data as $account) {
            $children      = $account['children'] ?? [];
            $normalBalance = $account['normal_balance'] ?? null;
            unset($account['children'], $account['normal_balance']);

            $acc = Account::withTrashed()->where('account_number', $account['account_number'])->first();
            if ($acc?->trashed()) {
                // Akun bawaan yang sengaja dihapus admin tidak dibuat ulang; akun anak ikut dilewati.
                continue;
            }
            $currencyCode = $account['currency_code'] ?? null;
            $hasCurrency  = $currencyCode !== null && Currency::where('code', $currencyCode)->exists();
            if ($currencyCode !== null && ! $hasCurrency) {
                // Mata uang belum ada (CountrySeeder belum berhasil): akun dibuat tanpa mata uang supaya seed tidak gagal pada
                // FK; mata uangnya diisi pada deploy berikutnya begitu tersedia (hanya bila kosong).
                unset($account['currency_code']);
            }
            if ($acc !== null && ! $acc->trashed() && $hasCurrency && $acc->currency_code === null) {
                $acc->forceFill(['currency_code' => $currencyCode])->saveQuietly();
            }
            if ($acc === null) {
                $acc = new Account;
                $acc->fill([
                    'account_name'      => $account['account_name'],
                    'have_transactions' => true,
                    ...$account,
                    'is_group'     => $account['is_group'] ?? false,
                    'account_type' => ($account['is_group'] ?? false) ? null : $account['account_type'] ?? null,
                    ...($accountParent ? [
                        'parent_id'    => $accountParent->id,
                        'root_type'    => $accountParent->root_type,
                        'report_type'  => $accountParent->report_type,
                        'balance_type' => $normalBalance ?? $accountParent->balance_type,
                    ] : []),
                ])->save();
            }

            if (($account['is_group'] ?? false) && $acc->is_group) {
                $this->createAccounts($children, $acc);
            }
        }
    }

    /**
     * Run the database seeds.
     */
    public function run(): void {
        $accounts = [
            [
                'account_name'   => 'Asset',
                'account_number' => '1000',
                'is_group'       => true,
                'root_type'      => 'asset',
                'report_type'    => 'balance_sheet',
                'balance_type'   => 'debit',
                'children'       => [
                    [
                        'account_name'   => 'Asset Tetap',
                        'account_number' => '1100',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Aset Tetap',
                                'account_number' => '1110',
                                'account_type'   => 'fixed_asset',
                            ],
                            [
                                'account_name'   => 'Akumulasi Penyusutan',
                                'account_number' => '1120',
                                'account_type'   => 'accumulated_depreciation',
                            ],
                            [
                                'account_name'   => 'Aset Dalam Penyelesaian',
                                'account_number' => '1130',
                                'account_type'   => 'capital_work_in_progress',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Asset Bergerak',
                        'account_number' => '1200',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Tunai',
                                'account_number' => '1210',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Tunai Rupiah',
                                        'account_number' => '1211',
                                        'account_type'   => 'cash',
                                        'currency_code'  => 'IDR',
                                    ],
                                    [
                                        'account_name'   => 'Kas Kecil',
                                        'account_number' => '1212',
                                        'account_type'   => 'cash',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Bank',
                                'account_number' => '1220',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Bank Rupiah',
                                        'account_number' => '1221',
                                        'account_type'   => 'bank',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Piutang',
                                'account_number' => '1230',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Piutang Dagang',
                                        'account_number' => '1231',
                                        'account_type'   => 'receivable',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Persediaan Barang',
                                'account_number' => '1240',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Persediaan Barang',
                                        'account_type'   => 'stock',
                                        'account_number' => '1241',
                                    ],
                                ],
                            ],
                            [
                                'account_number' => '1250',
                                'account_name'   => 'Current Assets',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_number' => '1251',
                                        'account_name'   => 'Work in Progress',
                                        'is_group'       => true,
                                        'children'       => [
                                            [
                                                'account_number' => '1251.1',
                                                'account_name'   => 'WIP Service',
                                                'account_type'   => 'current_asset',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Uang Muka Pemasok',
                                'account_number' => '1260',
                                'account_type'   => 'current_asset',
                            ],
                            [
                                'account_name'   => 'Pajak Dibayar di Muka',
                                'account_number' => '1270',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'PPN Masukan',
                                        'account_number' => '1271',
                                        'account_type'   => 'tax',
                                    ],
                                    [
                                        'account_name'   => 'PPh Dibayar di Muka',
                                        'account_number' => '1272',
                                        'account_type'   => 'tax',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Biaya Dibayar di Muka',
                                'account_number' => '1280',
                                'account_type'   => 'current_asset',
                            ],
                            [
                                'account_name'   => 'Akun Penampung Sementara',
                                'account_number' => '1290',
                                'account_type'   => 'temporary',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'account_name'   => 'Liability',
                'account_number' => '2000',
                'is_group'       => true,
                'root_type'      => 'liability',
                'report_type'    => 'balance_sheet',
                'balance_type'   => 'credit',
                'children'       => [
                    [
                        'account_name'   => 'Liability Tetap',
                        'account_number' => '2100',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Hutang pada Bank',
                                'is_group'       => true,
                                'account_number' => '2110',
                                'children'       => [
                                    [
                                        'account_name'   => 'Hutang Bank',
                                        'account_number' => '2111',
                                        'account_type'   => 'liability',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Liability Bergerak',
                        'account_number' => '2200',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Hutang Dagang',
                                'account_number' => '2210',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Hutang Dagang Dalam Negeri',
                                        'account_number' => '2211',
                                        'account_type'   => 'payable',
                                    ],
                                    [
                                        'account_name'   => 'Hutang Dagang Luar Negeri',
                                        'account_number' => '2212',
                                        'account_type'   => 'payable',
                                    ],
                                    [
                                        'account_name'   => 'Stock Diterima Tapi Belum Dibayar',
                                        'account_number' => '2214',
                                        'account_type'   => 'stock_received_but_not_billed',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Biaya Yang Harus Dibayar',
                                'account_number' => '2220',
                                'is_group'       => true,
                                'children'       => [
                                    [
                                        'account_name'   => 'Biaya Yang Harus Dibayar',
                                        'account_number' => '2221',
                                        'account_type'   => 'expense_included_in_valuation',
                                    ],
                                ],
                            ],
                            [
                                'account_name'   => 'Hutang Pajak',
                                'account_number' => '2230',
                                'account_type'   => 'payable',
                            ],
                            [
                                'account_name'   => 'Uang Muka Pelanggan',
                                'account_number' => '2240',
                            ],
                            [
                                'account_name'   => 'Hutang Gaji',
                                'account_number' => '2250',
                                'account_type'   => 'current_liability',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Kewajiban dan Pajak',
                        'account_number' => '2300',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'PPN Keluaran',
                                'account_number' => '2310',
                                'account_type'   => 'tax',
                            ],
                            [
                                'account_name'   => 'Hutang PPh 21',
                                'account_number' => '2320',
                                'account_type'   => 'tax',
                            ],
                            [
                                'account_name'   => 'Hutang PPh Potong/Pungut',
                                'account_number' => '2330',
                                'account_type'   => 'tax',
                            ],
                            [
                                'account_name'   => 'Hutang PPh Badan',
                                'account_number' => '2350',
                                'account_type'   => 'tax',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'account_name'   => 'Equity',
                'account_number' => '3000',
                'is_group'       => true,
                'root_type'      => 'equity',
                'report_type'    => 'balance_sheet',
                'balance_type'   => 'credit',
                'children'       => [
                    [
                        'account_name'   => 'Modal',
                        'account_number' => '3100',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Pembukaan Stock',
                                'account_number' => '3110',
                                'account_type'   => 'stock',
                            ],
                            [
                                'account_name'   => 'Modal Disetor',
                                'account_number' => '3120',
                                'account_type'   => 'equity',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Laba',
                        'account_number' => '3200',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Laba Ditahan',
                                'account_number' => '3210',
                            ],
                            [
                                'account_name'   => 'Dividen dan Prive',
                                'account_number' => '3220',
                                'account_type'   => 'equity',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Surplus Revaluasi Aset',
                        'account_number' => '3300',
                    ],
                ],
            ],
            [
                'account_name'   => 'Income',
                'account_number' => '4000',
                'is_group'       => true,
                'root_type'      => 'income',
                'report_type'    => 'profit_and_loss',
                'balance_type'   => 'credit',
                'children'       => [
                    [
                        'account_name'   => 'Penjualan Barang',
                        'account_number' => '4100',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Penjualan',
                                'account_number' => '4110',
                                'account_type'   => 'income_account',
                            ],
                            [
                                'account_name'   => 'Retur Penjualan',
                                'account_number' => '4120',
                                'account_type'   => 'income_account',
                            ],
                            [
                                'account_name'   => 'Potongan Penjualan',
                                'account_number' => '4130',
                                'account_type'   => 'discount',
                            ],
                            [
                                'account_name'   => 'Pendapatan Jasa',
                                'account_number' => '4140',
                                'account_type'   => 'direct_income',
                            ],
                            [
                                'account_name'   => 'Pendapatan Sewa',
                                'account_number' => '4150',
                                'account_type'   => 'direct_income',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Harga Pokok Pembelian',
                        'account_number' => '4200',
                        'is_group'       => true,
                        // Beban di bawah akar Pendapatan: saldo normalnya debit (pemilik produk, 5 Desember 2026).
                        'normal_balance' => 'debit',
                        'children'       => [
                            [
                                'account_name'   => 'HPP Pembelian',
                                'account_number' => '4210',
                                'account_type'   => 'cost_of_goods_sold',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Pendapatan Lain-Lain',
                        'account_number' => '4300',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Laba Pelepasan Aset',
                                'account_number' => '4310',
                                'account_type'   => 'income_account',
                            ],
                            [
                                'account_name'   => 'Untung Selisih Kurs',
                                'account_number' => '4320',
                                'account_type'   => 'indirect_income',
                            ],
                            [
                                'account_name'   => 'Untung Selisih Kurs Belum Terealisasi',
                                'account_number' => '4330',
                                'account_type'   => 'indirect_income',
                            ],
                            [
                                'account_name'   => 'Pendapatan Bunga',
                                'account_number' => '4340',
                                'account_type'   => 'indirect_income',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'account_name'   => 'Expense',
                'account_number' => '5000',
                'is_group'       => true,
                'root_type'      => 'expense',
                'report_type'    => 'profit_and_loss',
                'balance_type'   => 'debit',
                'children'       => [
                    [
                        'account_name'   => 'Beban Penjualan',
                        'account_number' => '5100',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Penyesuaian Stok',
                                'account_number' => '5110',
                                'account_type'   => 'stock_adjustment',
                            ],
                            [
                                'account_name'   => 'Beban Pemasaran dan Iklan',
                                'account_number' => '5120',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Pengiriman',
                                'account_number' => '5130',
                                'account_type'   => 'indirect_expense',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Beban Operasional',
                        'account_number' => '5200',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Beban Penyusutan',
                                'account_number' => '5210',
                                'account_type'   => 'depreciation',
                            ],
                            [
                                'account_name'   => 'Beban Gaji dan Tunjangan',
                                'account_number' => '5220',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Sewa',
                                'account_number' => '5230',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Listrik, Air, dan Telekomunikasi',
                                'account_number' => '5240',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Umum dan Administrasi',
                                'account_number' => '5250',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Perawatan dan Perbaikan',
                                'account_number' => '5260',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Jasa Pihak Ketiga',
                                'account_number' => '5270',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Perjalanan Dinas',
                                'account_number' => '5280',
                                'account_type'   => 'indirect_expense',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Beban Lain-Lain',
                        'account_number' => '5300',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Rugi Pelepasan Aset',
                                'account_number' => '5310',
                                'account_type'   => 'expense_account',
                            ],
                            [
                                'account_name'   => 'Rugi Selisih Kurs',
                                'account_number' => '5320',
                                'account_type'   => 'expense_account',
                            ],
                            [
                                'account_name'   => 'Rugi Selisih Kurs Belum Terealisasi',
                                'account_number' => '5330',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Selisih Pembayaran',
                                'account_number' => '5340',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Bunga',
                                'account_number' => '5350',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Beban Administrasi Bank',
                                'account_number' => '5360',
                                'account_type'   => 'indirect_expense',
                            ],
                            [
                                'account_name'   => 'Pembulatan',
                                'account_number' => '5370',
                                'account_type'   => 'round_off',
                            ],
                        ],
                    ],
                    [
                        'account_name'   => 'Beban Pajak',
                        'account_number' => '5400',
                        'is_group'       => true,
                        'children'       => [
                            [
                                'account_name'   => 'Beban Pajak Penghasilan',
                                'account_number' => '5410',
                                'account_type'   => 'indirect_expense',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $this->createAccounts($accounts);
        $this->fillCashFlowCategories();
    }

    /** Hanya selama belum ada satu akun pun berkategori: sesudah itu pilihan pengguna tidak pernah diubah atau dilengkapi. */
    private function fillCashFlowCategories(): void {
        if (Account::withTrashed()->whereNotNull('cash_flow_category')->exists()) {
            return;
        }
        foreach (self::CASH_FLOW_CATEGORIES as $category => $numbers) {
            Account::query()
                ->whereIn('account_number', $numbers)
                ->where('report_type', 'balance_sheet')
                ->where('is_group', false)
                ->update(['cash_flow_category' => $category]);
        }
    }
}
