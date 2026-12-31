<?php

use App\Models\Core\Todo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Log ToDo lama: dokumen rujukan di `data_before`/`data_after` diringkas menjadi identitasnya (keputusan pemilik produk
 * 31 Desember 2026). Isi log lain tidak diubah. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        DB::table('logs')->where('loggable_type', Todo::class)->select(['id', 'data_before', 'data_after'])
            ->chunkById(200, function ($logs): void {
                foreach ($logs as $log) {
                    $changes = [];
                    foreach (['data_before', 'data_after'] as $column) {
                        $data = json_decode((string) $log->{$column}, true);
                        if (! is_array($data) || ! is_array($data['reference'] ?? null)) {
                            continue;
                        }
                        $type              = (string) ($data['reference']['thisModel'] ?? $data['reference_type'] ?? '');
                        $keyName           = is_subclass_of($type, Model::class) ? (new $type)->getKeyName() : 'id';
                        $data['reference'] = Todo::referenceIdentity($data['reference'], $keyName);
                        $changes[$column]  = json_encode($data);
                    }
                    if ($changes !== []) {
                        DB::table('logs')->where('id', $log->id)->update($changes);
                    }
                }
            });
    }

    /** Tidak dikembalikan: isi yang dibuang tidak disimpan. */
    public function down(): void {}
};
