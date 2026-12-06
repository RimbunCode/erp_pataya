<?php

namespace App\Services\Finances\Closing;

use App\Models\Finances\PeriodCloseRun;

/**
 * Hasil satu pemeriksaan (Finance Fase 6, Requirement 2.4): `status` `pass`/`warn`/`fail`, pesan ringkas, `details`
 * (hitungan dan contoh berupa id; tidak pernah kode dokumen, nama pihak, atau jumlah, supaya hasil tidak membocorkan data
 * lintas cabang atau izin) dan `links` (nama rute daftar penyebab; izin dan batas cabang ditegakkan oleh rute tujuan).
 *
 * Pemeriksaan blocking hanya menghasilkan `pass`/`fail` dan pemeriksaan warning hanya `pass`/`warn`; `PeriodCloseService`
 * menormalkan status yang menyimpang ke arah yang aman (blocking `warn` menjadi `fail`, warning `fail` menjadi `warn`).
 */
final class CheckResult {
    /**
     * @param  array<string, mixed>  $details
     * @param  list<array{route: string, query?: array<string, string>}>  $links
     */
    private function __construct(
        public readonly string $status,
        public readonly string $message,
        public readonly array $details = [],
        public readonly array $links = [],
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function pass(string $message, array $details = []): self {
        return new self(PeriodCloseRun::STATUS_PASS, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<array{route: string, query?: array<string, string>}>  $links
     */
    public static function warn(string $message, array $details = [], array $links = []): self {
        return new self(PeriodCloseRun::STATUS_WARN, $message, $details, $links);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<array{route: string, query?: array<string, string>}>  $links
     */
    public static function fail(string $message, array $details = [], array $links = []): self {
        return new self(PeriodCloseRun::STATUS_FAIL, $message, $details, $links);
    }

    public function isPass(): bool {
        return $this->status === PeriodCloseRun::STATUS_PASS;
    }

    /**
     * Salinan dengan status lain (normalisasi `PeriodCloseService`).
     */
    public function withStatus(string $status): self {
        return new self($status, $this->message, $this->details, $this->links);
    }
}
