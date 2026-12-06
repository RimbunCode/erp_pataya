<?php

namespace App\Services\Finances\Closing;

/**
 * Bobot sebuah pemeriksaan pra-penutupan (Finance Fase 6, Requirement 2.2-2.3): `blocking` harus lulus dan tidak dapat
 * di-override; `warning` dapat di-override dengan alasan dan izin `override_close_warning`. Nilai string disimpan pada
 * `period_close_run_items.severity` dan sama dengan `PeriodCloseRunItem::SEVERITY_*`.
 */
enum CheckSeverity: string {
    case Blocking = 'blocking';
    case Warning  = 'warning';
}
