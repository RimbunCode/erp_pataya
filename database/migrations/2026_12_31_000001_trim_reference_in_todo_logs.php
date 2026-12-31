<?php

use App\Models\Core\Todo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Log ToDo lama: dokumen rujukan di `data_before`/`data_after` diringkas menjadi identitasnya (keputusan pemilik produk
 * 31 Desember 2026). Isi log lain tidak diubah. Aman dijalankan berulang.
 * Back up tabel `logs` sebelum deploy: isi yang dibuang tidak bisa dikembalikan.
 */
return new class extends Migration
{
    public function up(): void {
        DB::table('logs')->where('loggable_type', Todo::class)->select(['id', 'data_before', 'data_after'])
            ->chunkById(200, function ($logs): void {
                foreach ($logs as $log) {
                    $changes = [];
                    foreach (['data_before', 'data_after'] as $column) {
                        // Didekode sebagai objek, supaya `{}` di kunci lain tidak berubah menjadi `[]`.
                        $data = json_decode((string) $log->{$column});
                        if (! $data instanceof stdClass || ! ($data->reference ?? null) instanceof stdClass) {
                            continue;
                        }
                        $reference = json_decode(json_encode($data->reference, JSON_THROW_ON_ERROR), true);
                        $identity  = $this->identity($reference, $this->keyName((string) ($reference['thisModel'] ?? $data->reference_type ?? '')));
                        if ($identity === $reference) {
                            continue;
                        }
                        $data->reference  = (object) $identity;
                        $changes[$column] = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                    if ($changes !== []) {
                        DB::table('logs')->where('id', $log->id)->update($changes);
                    }
                }
            });
    }

    /** Tidak dikembalikan: isi yang dibuang tidak disimpan. */
    public function down(): void {}

    private function keyName(string $class): string {
        return is_subclass_of($class, Model::class) && (new ReflectionClass($class))->isInstantiable()
            ? (new $class)->getKeyName() : 'id';
    }

    /**
     * Salinan logika identitas rujukan saat migrasi ditulis, supaya migrasi tidak ikut berubah bila model berubah.
     *
     * @param  array<string, mixed>  $full
     * @return array<string, mixed>
     */
    private function identity(array $full, string $keyName): array {
        $identity = Arr::only($full, [$keyName, 'route', 'thisModel', 'created_by_id', 'templateLink']);
        preg_match_all('/:(\w+(?:\.\w+)*)/', (string) ($full['templateLink'] ?? ''), $tokens);

        foreach ($tokens[1] as $token) {
            $value = $full;
            $path  = [];
            foreach (explode('.', $token) as $segment) {
                $path[] = $key = isset($value[$segment]) ? $segment : Str::snake($segment);
                $value  = $value[$key] ?? null;
            }
            if (is_scalar($value)) {
                data_set($identity, implode('.', $path), $value);
            }
        }

        return $identity;
    }
};
