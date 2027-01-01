<?php

use App\Models\Sales\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void {
        // Cabang utama pelanggan dulu tersimpan tanpa provinsi (CRM-7); hanya yang masih kosong yang diisi.
        DB::table('branches')
            ->join('customers', 'customers.id', '=', 'branches.branchable_id')
            ->where('branches.branchable_type', Customer::class)
            ->where('branches.is_main_branch', true)
            ->where(fn ($query) => $query->whereNull('branches.shipping_state')->orWhere('branches.shipping_state', ''))
            ->whereNotNull('customers.province')
            ->get(['branches.id', 'customers.province'])
            ->each(fn (object $row) => DB::table('branches')->where('id', $row->id)->update(['shipping_state' => $row->province]));
    }

    public function down(): void {
        // Data hasil isian ulang dibiarkan.
    }
};
