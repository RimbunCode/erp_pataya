<?php

namespace App\Events\Asset;

use App\Models\Finances\SalesInvoiceItem;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Baris Sales Invoice berisi aset disetujui. `$invoiceDate` adalah tanggal pembukuan Sales Invoice (tanggal dokumen, D-21;
 * sama dengan tanggal jurnal Sales Invoice) yang dibawa agar jurnal pelepasan memakai tanggal yang sama, termasuk bentuk
 * diskon terpisah dan akumulasi penyusutan sampai tanggal itu, walau job berjalan di hari lain; null berarti memakai waktu
 * job.
 */
class AssetSoldViaInvoice {
    use Dispatchable;

    public function __construct(
        public readonly SalesInvoiceItem $line,
        public readonly ?CarbonInterface $invoiceDate = null,
        /** Pengguna yang meng-approve Sales Invoice; dipakai listener (juga pada mode antrean) untuk memeriksa izin periode soft close. */
        public readonly ?string $approvedById = null,
    ) {}
}
