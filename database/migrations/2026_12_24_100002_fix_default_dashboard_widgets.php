<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Memperbaiki widget dashboard bawaan yang sudah tersimpan:
 *  - kartu "... Bulan Ini" dan "Aktivitas Hari Ini" menyimpan tanggal saat seeding, sehingga angkanya berhenti di
 *    bulan/hari instalasi; kini tanggalnya relatif;
 *  - "PO Sudah Lewat Tanggal Dibutuhkan" membandingkan dengan tanggal instalasi;
 *  - "Log Terbaru" memakai kolom `event` yang tidak ada di model Log.
 *  - statistik persentase menyala tanpa interval, sehingga kartu tidak bisa disimpan dari formnya; intervalnya diisi
 *    `daily`, yaitu pembanding yang selama ini dipakai saat interval kosong, jadi angka yang tampil tidak berubah.
 * Widget yang filternya sudah diubah pengguna tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void {
        DB::table('number_cards')->where('show_percentage_stats', true)->whereNull('stats_time_interval')->update(['stats_time_interval' => 'daily']);

        foreach (DB::table('number_cards')->where('label', 'like', '% Bulan Ini')->orWhere('label', 'Aktivitas Hari Ini')->get(['id', 'label', 'filters']) as $card) {
            $filters  = json_decode((string) $card->filters, true);
            $relative = $card->label === 'Aktivitas Hari Ini' ? 'today' : 'this_month';
            $period   = $filters['root']['c']['f0']['v'] ?? null;
            if (count($filters['root']['c'] ?? []) !== 1 || ! $this->isSeededPeriod($period, $relative)) {
                continue;
            }
            $filters['root']['c']['f0']['v']['relative'] = $relative;
            DB::table('number_cards')->where('id', $card->id)->update(['filters' => json_encode($filters)]);
        }

        foreach (DB::table('dashboard_widgets')->where('type', 'quick_list')->get(['id', 'config', 'created_at']) as $widget) {
            $config = json_decode((string) $widget->config, true);
            $filter = $config['filters']['root']['c']['f0'] ?? null;
            if (($config['model_class'] ?? null) === 'App\Models\Core\Log' && ($config['columns'] ?? null) === ['event', 'created_at']) {
                $config['columns'] = ['action', 'user', 'created_at'];
            } elseif (($config['label'] ?? null) === 'PO Sudah Lewat Tanggal Dibutuhkan' && ($filter['k'] ?? null) === 'required_date' && ($filter['o'] ?? null) === '<'
                && ($filter['v'] ?? null) === substr((string) $widget->created_at, 0, 10)) {
                $config['filters']['root']['c']['f0'] = ['k' => 'required_date', 'o' => 'in_period', 'v' => ['period' => 'day', 'operator' => 'before', 'relative' => 'today', 'startDate' => now()->toDateString()]];
            } else {
                continue;
            }
            DB::table('dashboard_widgets')->where('id', $widget->id)->update(['config' => json_encode($config)]);
        }
    }

    /** Tanggal beku dan kolom yang tidak ada tidak perlu dikembalikan. */
    public function down(): void {}

    private function isSeededPeriod(mixed $period, string $relative): bool {
        if (! is_array($period) || ($period['period'] ?? null) !== 'day' || isset($period['relative'])) {
            return false;
        }
        if ($relative === 'today') {
            return ($period['operator'] ?? null) === 'is';
        }
        $start = (string) ($period['startDate'] ?? '');

        return ($period['operator'] ?? null) === 'between' && str_ends_with($start, '-01')
            && ($period['endDate'] ?? null) === date('Y-m-t', (int) strtotime($start));
    }
};
