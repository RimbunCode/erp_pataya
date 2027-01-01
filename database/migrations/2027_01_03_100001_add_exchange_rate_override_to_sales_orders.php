<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jejak dan persetujuan kurs ketikan Sales Order (SAL-19), sama dengan kolom milik faktur. Tanpa foreign key:
     * menambah kolom ber-FK membangun ulang tabel di SQLite.
     *
     * @var array<string, string>
     */
    private const COLUMNS = [
        'exchange_rate_source'          => 'string:16',
        'exchange_rate_date'            => 'date',
        'exchange_rate_override_reason' => 'string:500',
        'exchange_rate_override_by_id'  => 'ulid',
    ];

    public function up(): void {
        foreach (self::COLUMNS as $name => $type) {
            if (Schema::hasColumn('sales_orders', $name)) {
                continue;
            }
            Schema::table('sales_orders', function (Blueprint $table) use ($name, $type) {
                [$method, $length] = [...explode(':', $type), null];
                ($length === null ? $table->{$method}($name) : $table->{$method}($name, (int) $length))->nullable();
            });
        }
    }

    public function down(): void {
        foreach (array_keys(self::COLUMNS) as $name) {
            if (Schema::hasColumn('sales_orders', $name)) {
                Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn($name));
            }
        }
    }
};
