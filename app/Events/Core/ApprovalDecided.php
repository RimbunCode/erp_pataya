<?php

namespace App\Events\Core;

use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;

class ApprovalDecided {
    use Dispatchable, SerializesModels;

    public ?string $actorId  = null;
    public ?string $branchId = null;

    // Bukan promoted: event yang sudah antre sebelum properti ini ada tetap bisa dibaca.
    // Keputusan akhir: `nextPendingStep` kosong saja tidak membuktikannya (tingkat bisa masih menunggu).
    public bool $isFinal = true;

    // Disetujui otomatis saat pengajuan (penyetujunya pengaju sendiri): PDF dilampirkan; pemberitahuan hanya untuk pembuat yang bukan pengaju.
    public bool $automatic = false;

    public function __construct(
        public readonly ApprovalInstance $approvalInstance,
        public readonly string $decision,
        public readonly ?ApprovalInstanceStep $nextPendingStep = null,
        public readonly ?string $notes = null,
        bool $isFinal = true,
        bool $automatic = false,
    ) {
        $this->isFinal   = $isFinal;
        $this->automatic = $automatic;
        // Listener berjalan di antrean: pemicu dan cabang aktifnya hanya diketahui saat event dibuat.
        $this->actorId  = Auth::id();
        $this->branchId = session('currentBranch');
    }

    /** Event yang antre sebelum `isFinal` ada membacanya `true`; `nextPendingStep` tetap menandai keputusan tingkat awal. */
    public function isFinalDecision(): bool {
        return $this->isFinal && $this->nextPendingStep === null;
    }
}
