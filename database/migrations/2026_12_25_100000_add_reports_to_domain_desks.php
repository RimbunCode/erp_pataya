<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menu laporan yang sudah tersimpan hanya terpasang di desk Core, dan DeskSeeder tidak mengubah menu yang sudah ada.
 * Setiap laporan dipasang juga ke desk sesuai ranahnya, dan desk pertama menjadi desk default. Desk default yang sudah
 * diganti (bukan Core lagi), menu yang dihapus atau dilepas admin dari Core, dan desk yang dihapus tidak disentuh.
 * Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> route => domain desk, yang pertama menjadi desk default */
    private const REPORTS = [
        'reports.stockBalance'      => ['inventory'],
        'reports.stockMutation'     => ['inventory'],
        'reports.sales'             => ['sales'],
        'reports.purchase'          => ['purchase'],
        'reports.salesInvoice'      => ['finances', 'sales'],
        'reports.purchaseInvoice'   => ['finances', 'purchase'],
        'reports.workOrder'         => ['service', 'asset'],
        'reports.sparepartUsage'    => ['service', 'asset'],
        'reports.teamActivity'      => ['service', 'asset'],
        'reports.trialBalance'      => ['finances'],
        'reports.generalLedger'     => ['finances'],
        'reports.incomeStatement'   => ['finances'],
        'reports.balanceSheet'      => ['finances'],
        'reports.cashFlow'          => ['finances'],
        'reports.receivableAging'   => ['finances', 'sales'],
        'reports.payableAging'      => ['finances', 'purchase'],
        'reports.customerStatement' => ['finances', 'sales'],
        'reports.supplierStatement' => ['finances', 'purchase'],
        'reports.taxSummary'        => ['finances'],
    ];

    public function up(): void {
        $desks = DB::table('desks')->where('type', 'system')->whereNull('deleted_at')->pluck('id', 'domain');
        $core  = DB::table('desks')->where('type', 'system')->where('domain', 'core')->value('id');
        $order = 10;

        foreach (self::REPORTS as $route => $domains) {
            $order++;
            $menu = DB::table('menu_items')->where('route_name', $route)->whereNull('deleted_at')->first(['id', 'primary_desk_id']);
            if ($menu === null || ! DB::table('desk_menu_item')->where('menu_item_id', $menu->id)->where('desk_id', $core)->exists()) {
                continue;
            }

            foreach ($domains as $domain) {
                $pivot = ['desk_id' => $desks[$domain] ?? null, 'menu_item_id' => $menu->id];
                if ($pivot['desk_id'] === null || DB::table('desk_menu_item')->where($pivot)->exists()) {
                    continue;
                }
                DB::table('desk_menu_item')->insert($pivot + ['id' => strtolower((string) Str::ulid()), 'order' => $order, 'created_at' => now(), 'updated_at' => now()]);
            }

            $default = $desks[$domains[0]] ?? null;
            if ($default !== null && $menu->primary_desk_id === $core) {
                DB::table('menu_items')->where('id', $menu->id)->update(['primary_desk_id' => $default]);
            }
        }
    }

    /** Tidak dikembalikan: keanggotaan desk yang dipasang admin sesudahnya tidak bisa dibedakan. */
    public function down(): void {}
};
