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

    public function __construct(
        public readonly ApprovalInstance $approvalInstance,
        public readonly string $decision,
        public readonly ?ApprovalInstanceStep $nextPendingStep = null,
        public readonly ?string $notes = null,
        // Keputusan akhir: `nextPendingStep` kosong saja tidak membuktikannya (tingkat bisa masih menunggu).
        public readonly bool $isFinal = true,
    ) {
        // Listener berjalan di antrean: pemicu dan cabang aktifnya hanya diketahui saat event dibuat.
        $this->actorId  = Auth::id();
        $this->branchId = session('currentBranch');
    }
}
