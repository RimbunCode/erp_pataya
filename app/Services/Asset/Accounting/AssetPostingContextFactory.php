<?php

namespace App\Services\Asset\Accounting;

use App\Enums\PostingDocumentType;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use App\Services\Sales\Accounting\SalesInvoicePostingContextFactory;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Pabrik `PostingContext` untuk empat titik posting Asset (Finance Fase 2, Task 7.1). Milik domain Asset (engine tidak
 * mengenal model Asset, P-8). Akun yang dibawa hanya akun master `AssetCategoryAccount` (peran aset; Requirement
 * 3.1.1); akun pilihan pengguna pada dokumen tidak dibaca (Requirement 7.4). `AssetCategoryAccount` dioper pemanggil
 * (listener sudah memuatnya) sehingga pabrik tidak menambah query. `sourceType` FQCN, sama dengan jalur `postPair` lama.
 * `branchId` dari `SourceBranchRegistry` (Finance G1b, U-G1b-5 dan U-G1b-6): lokasi aset, atau cabang Sales Invoice untuk pelepasan.
 */
final class AssetPostingContextFactory {
    /** @var array<string, string> peran => kolom `AssetCategoryAccount` */
    private const MASTER_COLUMNS = [
        'fixed_asset'              => 'fixed_asset_account_id',
        'accumulated_depreciation' => 'accumulated_depreciation_account_id',
        'depreciation_expense'     => 'depreciation_expense_account_id',
        'capital_work_in_progress' => 'capital_work_in_progress_account_id',
        'gain_loss_disposal'       => 'gain_loss_disposal_account_id',
    ];

    public function __construct(
        private readonly ?SalesInvoicePostingContextFactory $salesInvoiceFactory = null,
        private readonly ?SourceBranchRegistry $branches = null,
    ) {}

    public function depreciation(AssetDepreciationSchedule $schedule, AssetCategoryAccount $accounts, CarbonInterface $transactionDate, ?string $description = null): PostingContext {
        return new PostingContext(
            documentType: PostingDocumentType::AssetDepreciation,
            sourceType: $schedule->getMorphClass(),
            sourceId: (string) $schedule->getKey(),
            transactionDate: $transactionDate,
            branchId: $this->branch($schedule, $transactionDate),
            amounts: ['depreciation_amount' => (float) $schedule->depreciation_amount],
            masterAccounts: $this->masters($accounts, ['depreciation_expense', 'accumulated_depreciation']),
            description: $description,
        );
    }

    /**
     * Penghapusan aset: `cost` = harga perolehan dan `accumulated_depreciation` = harga perolehan dikurangi nilai buku, keduanya
     * sebanding dengan qty yang belum terjual (bagian yang terjual dikeluarkan jurnal pelepasan Sales Invoice-nya sendiri).
     */
    public function scrap(Asset $asset, AssetCategoryAccount $accounts, float $writeOffAmount, CarbonInterface $transactionDate): PostingContext {
        $quantity = (float) $asset->asset_quantity;
        // Terjual = lewat Delivery Note (`sold_quantity`) atau jurnal pelepasan Sales Invoice tanpa Delivery Note.
        $sold        = max((float) $asset->sold_quantity, $asset->postedDisposalQuantity());
        $share       = $quantity > 0 ? max(0.0, 1 - $sold / $quantity) : 1.0;
        $cost        = round((float) $asset->total_asset_cost * $share, 2);
        $accumulated = round($cost - $writeOffAmount * $share, 2);

        return new PostingContext(
            documentType: PostingDocumentType::AssetScrap,
            sourceType: $asset->getMorphClass(),
            sourceId: (string) $asset->getKey(),
            transactionDate: $transactionDate,
            branchId: $this->branch($asset, $transactionDate),
            amounts: ['cost' => $cost, 'accumulated_depreciation' => $accumulated],
            flags: ['is_depreciable' => true], // event scrap hanya dipicu untuk aset yang dapat disusutkan
            masterAccounts: $this->masters($accounts, ['accumulated_depreciation', 'fixed_asset', 'gain_loss_disposal']),
        );
    }

    public function valueAdjustment(AssetValueAdjustment $adjustment, AssetCategoryAccount $accounts, CarbonInterface $transactionDate): PostingContext {
        return new PostingContext(
            documentType: PostingDocumentType::AssetValueAdjustment,
            sourceType: $adjustment->getMorphClass(),
            sourceId: (string) $adjustment->getKey(),
            transactionDate: $transactionDate,
            branchId: $this->branch($adjustment, $transactionDate),
            amounts: ['difference_amount' => (float) $adjustment->difference_amount],
            masterAccounts: $this->masters($accounts, ['fixed_asset']),
        );
    }

    /**
     * Disposal (bentuk baku, T-7): sumber jurnal adalah aset (kunci `disposal:{sales_invoice_item_id}`), tetapi status
     * pembatalan ada di Sales Invoice sumber baris penjualan sehingga ia menjadi dokumen penjaga guard cancel (Q-P2-13).
     *
     * Jumlah bernama (semuanya sudah proporsional terhadap qty baris / `asset_quantity`, dihitung pemanggil):
     * `proceeds` = hasil penjualan baris (`basic_amount - discount_amount`, tanpa pajak; selaras pendapatan baris Sales Invoice setelah pajak dipisah, Fase 3), `cost` = harga perolehan,
     * `accumulated_depreciation`, dan `gain_loss` = proceeds - (cost - accumulated_depreciation), bertanda (untung
     * positif). `discount_amount` (diskon baris) dan flag `discount_split` memberi rule bentuk pembalikan saat Sales Invoice
     * sumber memposting diskon terpisah. Flag diturunkan dari Sales Invoice sumber (`$invoiceDate` = waktu approve-nya,
     * bukan waktu job; syarat cutover dan konsistensi baris sama dengan jurnal Sales Invoice) sehingga pelepasan dan
     * Sales Invoice selalu searah. Retur tidak sampai ke sini (listener melewatinya). Baris penjualan dibawa sebagai
     * `lines[0]` beratribut barang persis seperti `InvoiceLineAttributesBuilder` agar peran `revenue` ter-resolve ke akun
     * yang sama dengan yang dikredit jurnal Sales Invoice untuk baris itu.
     */
    public function disposal(SalesInvoiceItem $line, Asset $asset, AssetCategoryAccount $accounts, float $proceeds, float $cost, float $accumulatedDepreciation, CarbonInterface $transactionDate, ?CarbonInterface $invoiceDate = null): PostingContext {
        $line->loadMissing(['item' => fn ($query) => $query->withTrashed()]);
        $variant  = $line->item;
        $discount = (float) $line->discount_amount;
        // Sales Invoice valas: hasil penjualan dan diskon baris (mata uang dokumen) dikonversi ke mata uang dasar dengan kurs
        // tersimpan Sales Invoice, sama dengan jurnal SI yang kini mengkredit pendapatan dalam nilai dasar (Finance Fase 4).
        $fx          = DocumentFxScaler::fromDocument($line->salesInvoice);
        $lineAmounts = ['amount' => $proceeds, 'gross_amount' => $proceeds + $discount, 'discount_amount' => $discount];
        if ($fx !== null) {
            $lineAmounts = $fx->rawAmounts($lineAmounts);
            $proceeds    = $fx->base($proceeds);
            $discount    = $fx->base($discount);
        }
        // Retur mengikuti bentuk diskon faktur ASAL, sama dengan jurnal Sales Invoice retur dan jurnal yang dibaliknya.
        $origin = $line->salesInvoice?->returnAgainst;
        $split  = $discount > 0
            && ($this->salesInvoiceFactory ?? app(SalesInvoicePostingContextFactory::class))
                ->postsDiscountSplit($origin ?? $line->salesInvoice, $origin ? app(FiscalPeriodService::class)->bookingDate($origin->date ?? now()) : ($invoiceDate ?? $transactionDate));

        return new PostingContext(
            documentType: PostingDocumentType::AssetDisposal,
            sourceType: $asset->getMorphClass(),
            sourceId: (string) $asset->getKey(),
            transactionDate: $transactionDate,
            // Pelepasan: cabang Sales Invoice sumber baris penjualan (U-G1b-6); catatan bila cabang lokasi aset berbeda ada di BranchResolution.
            branchId: $this->branch($asset, $transactionDate, (string) $asset->getMorphClass() . ':' . $asset->getKey() . ':' . AssetDisposalRule::purpose((string) $line->getKey())),
            amounts: [
                'proceeds'                 => $proceeds,
                'cost'                     => $cost,
                'accumulated_depreciation' => $accumulatedDepreciation,
                'gain_loss'                => $proceeds - ($cost - $accumulatedDepreciation),
                'discount_amount'          => $discount,
            ],
            flags: [
                'sales_invoice_item_id' => (string) $line->getKey(),
                'discount_split'        => $split,
                'is_return'             => $line->salesInvoice?->return_against_id !== null,
            ],
            masterAccounts: $this->masters($accounts, ['gain_loss_disposal', 'fixed_asset', 'accumulated_depreciation']),
            lines: [new LineAttributes(
                amounts: $lineAmounts,
                itemType: $variant?->type !== null ? (string) $variant->type : null,
                isStockItem: $variant?->is_stock_item !== null ? (bool) $variant->is_stock_item : null,
                itemCategoryId: $variant?->category_id !== null ? (string) $variant->category_id : null,
                lineId: (string) $line->getKey(),
            )],
            guardDocument: ['type' => (new SalesInvoice)->getMorphClass(), 'id' => (string) $line->sales_invoice_id],
            // F6: `revenue`/`discount` membalik kredit/debit jurnal Sales Invoice, jadi aturan akun bersyarat
            // `document_type = sales_invoice` ikut berlaku agar akunnya sama persis dengan jurnal SI untuk baris itu.
            ruleDocumentTypes: ['revenue' => PostingDocumentType::SalesInvoice, 'discount' => PostingDocumentType::SalesInvoice],
        );
    }

    /**
     * Cabang jurnal (Finance G1b, U-G1b-5 dan U-G1b-6): lokasi aset (penyusutan, scrap, penyesuaian nilai) atau cabang Sales Invoice
     * (pelepasan), lewat `AssetBranchSource` yang juga dipakai backfill. Null bila tak tentu.
     */
    private function branch(Model $subject, CarbonInterface $date, ?string $postingKey = null): ?string {
        return ($this->branches ?? app(SourceBranchRegistry::class))->branchIdFor($subject, $date, $postingKey);
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, string>
     */
    private function masters(AssetCategoryAccount $accounts, array $roles): array {
        $masters = [];
        foreach ($roles as $role) {
            $accountId = $accounts->getAttribute(self::MASTER_COLUMNS[$role]);
            if ($accountId !== null && $accountId !== '') {
                $masters[$role] = (string) $accountId;
            }
        }

        return $masters;
    }
}
