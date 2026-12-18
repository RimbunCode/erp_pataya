<?php

namespace App\Services\Finances\Closing;

use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Core\CommandBranchScope;

/**
 * Rincian pemeriksaan tutup periode yang ditampilkan mengikuti aturan akses cabang (tindak lanjut Minor audit
 * menyeluruh, 18 Desember 2026): id dokumen contoh milik cabang yang tidak boleh dilihat pengguna tidak ditampilkan.
 *
 * Hanya TAMPILAN yang disaring. Hitungan (`counts`, `count`) dan hasil pemeriksaan tetap mencakup semua cabang, jadi
 * syarat tutup periode tidak melemah; yang dibatasi hanya daftar id contohnya. Aturan yang dipakai sama dengan aturan
 * daftar (`CommandBranchScope`). Pemeriksaan yang contohnya bukan dokumen ber-cabang tidak diubah; jenis dokumen yang belum terdaftar di sini dikosongkan (bawaan menolak).
 */
class PeriodCloseDetailScope {
    /**
     * Pemeriksaan yang `sample_ids`-nya dikelompokkan per jenis dokumen (kunci = nilai `PostingDocumentType`).
     *
     * @var list<string>
     */
    private const TYPED_CHECKS = ['pending_documents', 'unclassified_tax'];

    /**
     * Pemeriksaan yang `sample_ids`-nya daftar id jurnal.
     *
     * @var list<string>
     */
    private const JOURNAL_CHECKS = ['legacy_unbalanced'];

    /** @var array<string, class-string> */
    private const DOCUMENT_CLASSES = [
        'sales_invoice'          => SalesInvoice::class,
        'purchase_invoice'       => PurchaseInvoice::class,
        'payment_entry'          => PaymentEntry::class,
        'delivery_note'          => DeliveryNote::class,
        'purchase_receipt'       => PurchaseReceipt::class,
        'stock_entry'            => StockEntry::class,
        'asset_value_adjustment' => AssetValueAdjustment::class,
    ];

    public function __construct(private readonly CommandBranchScope $scope) {}

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public function filter(string $checkKey, array $details): array {
        $samples = $details['sample_ids'] ?? null;
        if (! \is_array($samples)) {
            return $details;
        }

        if (\in_array($checkKey, self::TYPED_CHECKS, true)) {
            foreach ($samples as $type => $ids) {
                $class = self::DOCUMENT_CLASSES[(string) $type] ?? null;
                // Bawaan menolak: jenis yang belum terdaftar tidak menampilkan id apa pun (bukan lolos begitu saja).
                $samples[$type] = ($class !== null && \is_array($ids))
                    ? $this->scope->visibleDocumentIds($class, array_map('strval', $ids))
                    : [];
            }
        } elseif (\in_array($checkKey, self::JOURNAL_CHECKS, true)) {
            $samples = $this->scope->visibleDocumentIds(Journal::class, array_map('strval', $samples));
        } else {
            return $details;
        }

        return [...$details, 'sample_ids' => $samples];
    }
}
