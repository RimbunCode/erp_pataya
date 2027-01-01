<?php

namespace App\Listeners\Core\Desk;

use App\Events\Core\DeskDeleted;
use App\Models\Core\Dashboard;
use App\Models\Core\Desk;
use App\Models\DashboardWidget;
use App\Services\Core\HaveTransactionsSyncService;

/** Widget yang tertinggal membuat Number Card dan Chart-nya terus dianggap dipakai. */
class DeleteDeskDashboard {
    public function handle(DeskDeleted $event): void {
        $id = $event->desk->dashboard_id;
        if ($id === null || Desk::query()->where('dashboard_id', $id)->whereKeyNot($event->desk->getKey())->exists()) {
            return;
        }

        $widgets = DashboardWidget::query()->where('dashboard_id', $id);
        $sources = (clone $widgets)->get(['number_card_id', 'chart_id']);
        $widgets->delete();
        Dashboard::query()->whereKey($id)->delete();

        $flags = app(HaveTransactionsSyncService::class);
        $flags->releaseIds('number_cards', $sources->pluck('number_card_id'));
        $flags->releaseIds('charts', $sources->pluck('chart_id'));
    }
}
