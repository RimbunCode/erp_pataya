<?php

namespace App\Services\Finances\Settlement;

/**
 * Penilaian satu retur terposting tanpa nota kredit aktif terhadap faktur asalnya (Finance Fase 4, Requirement 9.1(e),
 * 10.5, 12.2(e)). Dibuat hanya oleh `PaymentAllocationService`, yang memegang aturan nota kreditnya; dipakai bersama
 * oleh backfill, rekonsiliasi, dan readiness sehingga ketiganya tidak pernah berbeda pendapat.
 */
final readonly class ReturnCreditAssessment {
    /** Nota kredit dapat dipindahkan sekarang (`amount`); menghalangi aktivasi sampai dipindahkan. */
    public const MOVABLE = 'movable';

    /** Nota kredit baru saja ditulis (`amount`). */
    public const MOVED = 'moved';

    /** Tidak dapat dipindahkan sekarang, tetapi menghalangi aktivasi (`reason`, `message`). */
    public const BLOCKED = 'blocked';

    /** Tidak mungkin mengurangi faktur asalnya: dilaporkan, tidak menghalangi (keputusan 4 Desember 2026, J2). */
    public const IMPOSSIBLE = 'impossible';

    /** Faktur asalnya tidak bersisa: tidak ada yang harus dikurangi. */
    public const NOTHING = 'nothing';

    /** Bukan retur terposting tanpa nota kredit (`reason`). */
    public const NOT_APPLICABLE = 'not_applicable';

    public function __construct(
        public string $status,
        public ?string $reason = null,
        public ?string $amount = null,
        public ?string $message = null,
    ) {}

    public function blocksActivation(): bool {
        return $this->status === self::MOVABLE || $this->status === self::BLOCKED;
    }
}
