<?php

namespace App\Listeners\Core\Audit;

use App\Events\Core\AuditableModelSaved;
use App\Models\Core\Log;
use Illuminate\Support\Facades\Auth;

class RecordAuditLog {
    private const ACTIVITY = [
        'created'   => ['en' => ':user created this',        'id' => ':user telah membuat ini'],
        'updated'   => ['en' => ':user updated this',        'id' => ':user memperbarui ini'],
        'deleted'   => ['en' => ':user deleted this',        'id' => ':user menghapus ini'],
        'cancelled' => ['en' => ':user canceled this',       'id' => ':user telah membatalkan'],
        'submitted' => ['en' => ':user submitted this',      'id' => ':user telah mengajukan ini'],
        'amended'   => ['en' => ':user amended this',        'id' => ':user telah mengembalikan ini'],
        // Finance Fase 1: reversal jurnal dan penutupan/pembukaan periode fiskal (Requirement 14.2).
        'reversed' => ['en' => ':user reversed this',        'id' => ':user telah membalik ini'],
        'closed'   => ['en' => ':user closed this',          'id' => ':user telah menutup ini'],
        'reopened' => ['en' => ':user reopened this',        'id' => ':user telah membuka kembali ini'],
        // Finance Fase 6: siklus tiga status periode fiskal (Requirement 1, 8.4).
        'soft_closed' => ['en' => ':user soft-closed this',   'id' => ':user telah melakukan soft close pada ini'],
        'hard_closed' => ['en' => ':user hard-closed this',   'id' => ':user telah melakukan hard close pada ini'],
        // Finance Fase 6: pemeriksaan pra-penutupan dan override warning (Requirement 2.6, 8.4).
        'close_checks_run'         => ['en' => ':user ran the pre-close checks for this',          'id' => ':user telah menjalankan pemeriksaan pra-penutupan untuk ini'],
        'close_warning_overridden' => ['en' => ':user overrode a pre-close warning for this',      'id' => ':user telah meng-override peringatan pra-penutupan untuk ini'],
        // Finance Fase 6: revaluasi unrealized FX (Requirement 4, 8.4).
        'fx_revaluation_posted'   => ['en' => ':user posted this FX revaluation',   'id' => ':user telah memposting revaluasi kurs ini'],
        'fx_revaluation_reversed' => ['en' => ':user reversed this FX revaluation', 'id' => ':user telah membalik revaluasi kurs ini'],
        // Finance Fase 6: penutupan dan pembukaan kembali tahun buku (Requirement 6, 7.2, 8.4).
        'year_end_closed'   => ['en' => ':user closed this fiscal year',   'id' => ':user telah menutup tahun buku ini'],
        'year_end_reopened' => ['en' => ':user reopened this fiscal year', 'id' => ':user telah membuka kembali tahun buku ini'],
        // Finance Fase 2: aktivasi dan pensiun Posting Profile (Requirement 2.6).
        'activated' => ['en' => ':user activated this',       'id' => ':user telah mengaktifkan ini'],
        'retired'   => ['en' => ':user retired this',         'id' => ':user telah memensiunkan ini'],
    ];

    public function handle(AuditableModelSaved $event): void {
        // Model bisa opt-out dari audit log lewat $auditable = false (pola sama dgn
        // $skipAttachmentOnCreate di DataTable trait).
        if (property_exists($event->model, 'auditable') && ! $event->model->auditable) {
            return;
        }

        Log::create([
            'user_id'       => Auth::id(),
            'loggable_id'   => $event->model->getKey(),
            'loggable_type' => get_class($event->model),
            'action'        => $event->action,
            'activity'      => self::ACTIVITY[$event->action],
            'data_before'   => $event->dataBefore ?: null,
            'data_after'    => $event->dataAfter ?: null,
        ]);
    }
}
