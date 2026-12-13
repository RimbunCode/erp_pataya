<?php

namespace App\Services\Finances\Accounting;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Posting\AccountPanel\PanelPreviewUnavailableException;
use App\Services\Finances\Posting\AccountPanel\PanelSource;
use App\Services\Finances\Posting\AccountPanel\RecordedColumns;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\Rules\PaymentEntryRule;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Sisi baca panel "Akun pencatatan" Payment Entry (Finance Fase 2, Task 12.4; Requirement 13.4). Milik domain Finances
 * (P-8), pasangan `PaymentEntryPostedAccountRecorder`. Arah mengikuti `payment_type`: `receive` mendebit
 * `cash_or_bank` (`account_paid_to_id`) dan mengkredit lawan (`account_paid_from_id`); `pay` kebalikannya. Lawan
 * mengikuti jenis dokumen yang dibayar (`receivable` untuk Sales Invoice, `payable` untuk Purchase Invoice). Dengan
 * sakelar jurnal pelunasan nyala, pratinjau draft yang persetujuannya akan ditolak (Finance Fase 4, Task 7) menampilkan
 * pesan penolakannya. `internal_transfer` (T-4, keputusan pemilik produk 13 Desember 2026) mendebit `account_paid_to_id` dan
 * mengkredit `account_paid_from_id`, keduanya pilihan pengguna.
 */
final class PaymentEntryPanelSource implements PanelSource {
    public function __construct(private readonly PaymentEntryPostingContextFactory $factory) {}

    public function documentType(): PostingDocumentType {
        return PostingDocumentType::PaymentEntry;
    }

    public function previewContext(Model $document): ?PostingContext {
        /** @var PaymentEntry $document */
        // Transfer internal (T-4, 13 Desember 2026) tidak butuh dokumen yang dibayar; pratinjaunya memakai akun yang dipilih
        // pengguna. Pembayaran lain yang ditolak engine (dokumen yang dibayar bukan Sales/Purchase Invoice):
        // Itu penolakan yang dapat diduga, bukan galat: tampilkan pesannya tanpa `report()` pada tiap muat halaman.
        // Tanpa dokumen (uang muka dan/atau baris alokasi) hanya dapat dijurnal selagi sakelar pelunasan nyala (D2).
        $isUnlinked = $document->paymentable_type === null && app(PaymentSettlementSwitch::class)->isEnabled();
        if ($document->payment_type === 'internal_transfer') {
            $problem = app(InternalTransferAccounts::class)->problem($document->account_paid_from_id, $document->account_paid_to_id, $document->currency_code, $document->transfer_received_amount, $document->date);
            if ($problem !== null) {
                throw new PanelPreviewUnavailableException(__("finances/paymentEntry.errors.{$problem[1]}"));
            }
            try {
                return $this->factory->forApproval($document);
            } catch (ValidationException $e) {
                throw new PanelPreviewUnavailableException((string) collect($e->errors())->flatten()->first());
            }
        }
        if (! in_array($document->payment_type, ['receive', 'pay'], true) || (! $isUnlinked && ! in_array($document->paymentable_type, [SalesInvoice::class, PurchaseInvoice::class], true))) {
            throw new PanelPreviewUnavailableException(__('finances/postedAccounts.errors.payment_type_unsupported'));
        }

        try {
            return $this->factory->forApproval($document);
        } catch (ValidationException $e) {
            throw new PanelPreviewUnavailableException((string) collect($e->errors())->flatten()->first());
        }
    }

    public function previewIsEstimate(): bool {
        return false;
    }

    public function recorded(Model $document): array {
        /** @var PaymentEntry $document */
        $counterpart = match ($document->paymentable_type) {
            SalesInvoice::class    => AccountRole::Receivable->value,
            PurchaseInvoice::class => AccountRole::Payable->value,
            default                => null,
        };
        $cash = AccountRole::CashOrBank->value;

        return match ($document->payment_type) {
            'receive' => [
                ...RecordedColumns::single($cash, $document->account_paid_to_id),
                ...RecordedColumns::single($counterpart, $document->account_paid_from_id),
            ],
            'pay' => [
                ...RecordedColumns::single($cash, $document->account_paid_from_id),
                ...RecordedColumns::single($counterpart, $document->account_paid_to_id),
            ],
            'internal_transfer' => [
                ...RecordedColumns::single(PaymentEntryRule::TRANSFER_DESTINATION, $document->account_paid_to_id),
                ...RecordedColumns::single(PaymentEntryRule::TRANSFER_SOURCE, $document->account_paid_from_id),
            ],
            default => [],
        };
    }
}
