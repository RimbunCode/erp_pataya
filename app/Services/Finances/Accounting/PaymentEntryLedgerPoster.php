<?php

namespace App\Services\Finances\Accounting;

use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Finances\Posting\Rules\PaymentSettlementRule;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Illuminate\Validation\ValidationException;

/**
 * Memposting jurnal Payment Entry sebagai bagian persetujuan (Finance Fase 2, Task 7.2; Fase 4, Task 7). Dipanggil di
 * dalam langkah persetujuan `PaymentAllocationService` (alur satu-`paymentable` dan, kelak, form alokasi Task 10),
 * sesudah alokasi disimpan dan Payment Entry menjadi `paid`.
 *
 * `$settlement` adalah nilai sakelar yang dibaca `PaymentAllocationService` untuk persetujuan ini, sehingga alokasi dan
 * jurnal tidak pernah memakai nilai yang berbeda.
 */
final class PaymentEntryLedgerPoster {
    /**
     * @throws ValidationException peran akun tidak ter-resolve atau syarat pelunasan tidak terpenuhi; menggulung seluruh
     *                             persetujuan
     * @throws DuplicatePostingException bila pembayaran ini sudah punya jurnal
     */
    public function post(PaymentEntry $paymentEntry, bool $settlement): void {
        // `postingKey` kedua rule berbeda `purpose`, jadi idempotensi lintas posisi sakelar diperiksa di sini (P-6).
        $otherPurpose = $settlement ? 'default' : PaymentSettlementRule::PURPOSE;
        $other        = Journal::query()->withoutGlobalScopes()
            ->where('posting_key', "{$paymentEntry->getMorphClass()}:{$paymentEntry->getKey()}:{$otherPurpose}")
            ->first();
        if ($other !== null) {
            throw new DuplicatePostingException((string) $other->getKey(), (string) $other->posting_key);
        }

        // Gateway Posting Engine (Finance Fase 2, Task 7.2; closure legacy dihapus Task 14.1).
        try {
            $outcome = app(PostingGateway::class)->postDeferred(
                app(PaymentEntryPostingContextFactory::class)->forGuard($paymentEntry),
                fn () => app(PaymentEntryPostingContextFactory::class)->forApproval($paymentEntry, $settlement),
            );
        } catch (UnresolvedAccountRoleException $e) {
            // Requirement 13.7: galat validasi (bukan 500) yang menggulung transaksi approve.
            throw $e->toValidationException();
        }

        // Penerapan pembayaran (jadwal, `PaymentApplied`) sudah berjalan dalam transaksi yang sama sebelum posting,
        // jadi jurnal yang ternyata sudah ada adalah inkonsistensi yang menggulung seluruh approve, bukan keadaan yang
        // dilewati; guard status pemanggil mencegah approve ganda (Q-P2-12b).
        if ($outcome->isAlreadyPosted()) {
            $existing = $outcome->journals[0];

            throw new DuplicatePostingException((string) $existing->getKey(), (string) $existing->posting_key);
        }

        if ($outcome->journals !== []) {
            app(PaymentAllocationService::class)->attachJournal($paymentEntry, (string) $outcome->journals[0]->getKey());
        }
    }
}
