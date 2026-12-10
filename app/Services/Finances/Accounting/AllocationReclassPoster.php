<?php

namespace App\Services\Finances\Accounting;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Finances\Posting\Contexts\AllocationLine;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Finances\Posting\Rules\AllocationReclassRule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Memposting jurnal satu alokasi tanpa uang (Finance Fase 4, Requirement 5.8 dan 6.3): reklasifikasi uang muka
 * (sumber = Payment Entry, sehingga pembatalannya ikut meng-void jurnal, D-13) dan selisih kurs nota kredit (sumber =
 * dokumen retur, sehingga saldo faktur asal tidak tersentuh). `postingKey` = `{sumber}:{id}:{jenis}:{id alokasi}`.
 *
 * Hanya dipanggil `PaymentAllocationService`, di dalam transaksinya, sesudah baris alokasi disimpan.
 */
final class AllocationReclassPoster {
    /** Dokumen yang diselesaikan => [peran akun kontrol, kelas pihak, kolom pemilik]. */
    private const DOCUMENTS = [
        SalesInvoice::class    => [AccountRole::Receivable, Customer::class, 'customer_id'],
        PurchaseInvoice::class => [AccountRole::Payable, Supplier::class, 'supplier_id'],
    ];

    /**
     * Kunci jurnal sebuah alokasi; satu-satunya definisi, dipakai juga `MixedSettlementHistory`.
     */
    public static function postingKey(string $sourceType, mixed $sourceId, string $kind, mixed $allocationId): string {
        return "{$sourceType}:{$sourceId}:{$kind}:{$allocationId}";
    }

    /**
     * @return string id jurnal
     *
     * @throws ValidationException peran akun tidak ter-resolve atau periode tertutup
     */
    public function creditNote(Model $return, Model $target, PaymentAllocation $allocation, CarbonInterface $date): string {
        [$role, $partyClass, $owner] = self::DOCUMENTS[$target::class];

        return $this->post($this->creditNoteContext($return, $date, AllocationReclassRule::CREDIT_NOTE . ":{$allocation->getKey()}", [new AllocationLine(
            documentType: $target->getMorphClass(),
            documentId: (string) $target->getKey(),
            controlRole: $role,
            baseAtInvoice: (string) $allocation->base_at_invoice_rate,
            baseAtPayment: (string) $allocation->base_at_payment_rate,
            realizedFx: (string) $allocation->realized_fx,
            party: ['type' => $partyClass, 'id' => (string) $target->getAttribute($owner)],
            reference: $target->getAttribute('code'),
        )]));
    }

    /**
     * Memastikan akun selisih kurs untuk jurnal nota kredit dapat di-resolve, tanpa menulis apa pun (keputusan pemilik
     * produk 4 Desember 2026, D3). Konteksnya sama dengan `creditNote()`.
     *
     * @throws ValidationException
     */
    public function assertCreditNoteAccount(AccountRole $role, Model $return, CarbonInterface $date): void {
        try {
            app(AccountRoleResolver::class)->resolve($role, $this->creditNoteContext($return, $date, AllocationReclassRule::CREDIT_NOTE));
        } catch (UnresolvedAccountRoleException $e) {
            throw $e->toValidationException();
        }
    }

    /**
     * @param  list<AllocationLine>  $allocations
     */
    private function creditNoteContext(Model $return, CarbonInterface $date, string $purpose, array $allocations = []): PostingContext {
        return new PostingContext(
            documentType: PostingDocumentType::PaymentEntry,
            sourceType: $return->getMorphClass(),
            sourceId: (string) $return->getKey(),
            transactionDate: $date,
            // Selisih kurs nota kredit mengikuti cabang dokumen retur (U-G1b-3, U-G1b-4). Pemeriksaan akun (tanpa alokasi) tidak memposting.
            branchId: $allocations === [] ? null : app(SourceBranchRegistry::class)->branchIdFor($return, $date),
            amounts: [],
            flags: ['reclass' => AllocationReclassRule::CREDIT_NOTE, 'purpose' => $purpose],
            allocations: $allocations,
        );
    }

    /**
     * @param  array{account_id: string, role: AccountRole}  $advance  akun uang muka yang saldonya dipindahkan
     * @param  array{invoice: string, advance: string}  $rounding  bagian nilai dasar di luar `jumlah x kurs`
     * @param  array{invoice: ForeignAmount|null, advance: ForeignAmount|null}  $foreign
     * @return string id jurnal
     *
     * @throws ValidationException peran akun tidak ter-resolve atau periode tertutup
     */
    public function advanceApplication(PaymentEntry $payment, Model $target, PaymentAllocation $allocation, array $advance, array $rounding, array $foreign, CarbonInterface $date): string {
        [$role] = self::DOCUMENTS[$target::class];
        $party  = ['type' => (string) $payment->partyable_type, 'id' => (string) $payment->partyable_id];

        return $this->post(new PostingContext(
            documentType: PostingDocumentType::PaymentEntry,
            sourceType: $payment->getMorphClass(),
            sourceId: (string) $payment->getKey(),
            transactionDate: $date,
            // Reklasifikasi uang muka mengikuti cabang Payment Entry (U-G1b-3), bukan cabang faktur yang dilunasi.
            branchId: app(SourceBranchRegistry::class)->branchIdFor($payment, $date),
            amounts: ['advance_rounding' => $rounding['advance']],
            flags: ['reclass' => AllocationReclassRule::ADVANCE_APPLICATION, 'purpose' => AllocationReclassRule::ADVANCE_APPLICATION . ":{$allocation->getKey()}"],
            controlForeign: $foreign['advance'],
            allocations: [new AllocationLine(
                documentType: $target->getMorphClass(),
                documentId: (string) $target->getKey(),
                controlRole: $role,
                baseAtInvoice: (string) $allocation->base_at_invoice_rate,
                baseAtPayment: (string) $allocation->base_at_payment_rate,
                realizedFx: (string) $allocation->realized_fx,
                roundingAdjustment: $rounding['invoice'],
                foreign: $foreign['invoice'],
                party: $party,
                reference: $target->getAttribute('code'),
            )],
            pinnedAccounts: [$advance['role']->value => $advance['account_id']],
        ));
    }

    private function post(PostingContext $ctx): string {
        try {
            $outcome = app(PostingGateway::class)->post($ctx);
        } catch (UnresolvedAccountRoleException $e) {
            throw $e->toValidationException();
        }

        if ($outcome->isAlreadyPosted()) {
            $existing = $outcome->journals[0];

            throw new DuplicatePostingException((string) $existing->getKey(), (string) $existing->posting_key);
        }
        if ($outcome->journals === []) {
            throw new LogicException("Allocation journal was not written for {$ctx->sourceType} {$ctx->sourceId}.");
        }

        return (string) $outcome->journals[0]->getKey();
    }
}
