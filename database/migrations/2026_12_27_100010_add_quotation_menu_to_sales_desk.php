<?php

use App\Models\CRM\Quotation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menu Quotation di desk Sales untuk database yang sudah di-seed (keputusan 40, 26 Desember 2026). Menu yang sudah ada atau
 * dihapus admin, serta desk/folder yang dihapus, tidak disentuh. Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    public function up(): void {
        $desk  = DB::table('desks')->where('type', 'system')->where('domain', 'sales')->whereNull('deleted_at')->value('id');
        $group = DB::table('menu_items')->where('route_name', '_group.sales')->first(['id', 'deleted_at']);
        if ($desk === null || $group === null || $group->deleted_at !== null || DB::table('menu_items')->where('route_name', 'quotations.*')->exists()) {
            return;
        }

        $menu  = strtolower((string) Str::ulid());
        $times = ['created_at' => now(), 'updated_at' => now()];
        DB::table('menu_items')->insert($times + [
            'id'    => $menu, 'label' => 'Quotations', 'icon' => 'FileText', 'route_name' => 'quotations.*',
            'model' => Quotation::class, 'parent_id' => $group?->id, 'order' => 1, 'primary_desk_id' => $desk,
        ]);
        DB::table('desk_menu_item')->insert($times + ['id' => strtolower((string) Str::ulid()), 'desk_id' => $desk, 'menu_item_id' => $menu, 'order' => 1]);
    }

    /** Tidak dikembalikan: menu yang diubah admin sesudahnya tidak bisa dibedakan. */
    public function down(): void {}
};
