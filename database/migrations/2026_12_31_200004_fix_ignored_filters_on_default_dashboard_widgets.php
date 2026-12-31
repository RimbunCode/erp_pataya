<?php

use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Helpdesk\Ticket;
use App\Models\Purchase\PurchaseRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kartu angka bawaan yang sudah tersimpan memakai operator status `like`, yang dibuang diam-diam oleh penyaring,
 * sehingga menghitung semua dokumen (daftar cepat punya penyaring sendiri yang mengenal `like`). Kartu total penyusutan bawaan juga menjumlah jadwal yang belum jatuh tempo.
 * Kartu yang filternya sudah diubah tidak disentuh. Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    /** @var array<class-string, array{0: string, 1: array{o: string, v: mixed}}> model => [nilai lama, kondisi baru] */
    private const array STATUS = [
        Asset::class           => ['active', ['o' => 'has', 'v' => ['active']]],
        PurchaseRequest::class => ['pending', ['o' => 'has', 'v' => ['need_approval']]],
        Ticket::class          => ['in_progress', ['o' => '=', 'v' => 'in_progress']],
    ];

    public function up(): void {
        foreach (DB::table('number_cards')->whereIn('model_class', array_keys(self::STATUS))->get(['id', 'model_class', 'filters']) as $card) {
            $filters = $this->fixStatus($card->model_class, json_decode((string) $card->filters, true));
            if ($filters !== null) {
                DB::table('number_cards')->where('id', $card->id)->update(['filters' => json_encode($filters), 'updated_at' => now()]);
            }
        }

        DB::table('number_cards')
            ->where('label', 'Total Depresiasi Terakumulasi')
            ->where('model_class', AssetDepreciationSchedule::class)
            ->where(fn ($q) => $q->whereNull('filters')->orWhereIn('filters', ['', 'null', '[]']))
            ->update(['filters' => json_encode(['root' => ['k' => 'and', 'c' => ['f0' => [
                'k' => 'schedule_date',
                'o' => 'in_period',
                'v' => ['period' => 'day', 'operator' => 'on-or-before', 'relative' => 'today', 'startDate' => now()->toDateString()],
            ]]]]), 'updated_at' => now()]);
    }

    /** Tidak dikembalikan: filter lama tidak pernah berlaku. */
    public function down(): void {}

    /** Null = tidak ada yang perlu diubah. */
    private function fixStatus(string $model, mixed $filters): ?array {
        if (! isset(self::STATUS[$model]) || ! is_array($filters)) {
            return null;
        }
        [$old, $condition] = self::STATUS[$model];
        $changed           = false;
        foreach ($filters['root']['c'] ?? [] as $key => $item) {
            if (($item['k'] ?? null) === 'status' && ($item['o'] ?? null) === 'like' && ($item['v'] ?? null) === $old) {
                $filters['root']['c'][$key] = ['k' => 'status'] + $condition;
                $changed                    = true;
            }
        }

        return $changed ? $filters : null;
    }
};
