<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Halaman daftar Files tidak ada (dialihkan ke dashboard), jadi menunya dibuang. */
return new class extends Migration
{
    public function up(): void {
        $ids = DB::table('menu_items')->where('route_name', 'files.*')->whereNull('deleted_at')->pluck('id');
        DB::table('desk_menu_item')->whereIn('menu_item_id', $ids)->delete();
        DB::table('menu_items')->whereIn('id', $ids)->update(['deleted_at' => now()]);
    }

    /** Tidak dikembalikan: menunya tidak membuka apa pun. */
    public function down(): void {}
};
