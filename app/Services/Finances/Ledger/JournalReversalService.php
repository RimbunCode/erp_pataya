<?php

namespace App\Services\Finances\Ledger;

use App\Enums\JournalStatus;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\InvalidJournalException;
use App\Exceptions\Finances\JournalAlreadyReversedException;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya cara koreksi jurnal (Finance Fase 1, Requirement 5, FR-L4): jurnal pembalik tertaut dua arah ke
 * jurnal asal, diposting lewat `JournalService::post()` sehingga tunduk pada semua validasi (keseimbangan, akun,
 * periode).
 *
 * Pembaruan status/tautan memakai query builder (bukan model) secara sengaja: guard immutability model menolak
 * `update`, dan ini adalah jalur terkontrol yang diuji (Requirement 4.3). `reverses_journal_id` diisi lewat update
 * kedua karena jurnal pembalik harus ada dulu sebelum dirujuk (FK sirkular).
 *
 * Izin `reverse` (Requirement 5.8) ditegakkan di controller (Task 10.1), bukan di service ini. Tanggal pembalik yang
 * jatuh pada periode tertutup ditolak oleh `JournalService::post()` menurut Requirement 6.5/6.6 (hanya bila
 * `finance_enforce_fiscal_period` aktif).
 */
final class JournalReversalService {
    public const REVERSAL_PURPOSE = 'reversal';

    public function __construct(private readonly JournalService $journals) {}

    /**
     * @throws JournalAlreadyReversedException bila jurnal sudah dibalik atau void
     * @throws InvalidJournalException bila jurnal pembalik, legacy tak seimbang, atau tanpa baris aktif
     * @throws ClosedPeriodException bila tanggal pembalik jatuh pada periode tertutup (enforce aktif)
     *
     * `$allowSoftClosed` hanya diisi layanan penutupan milik Fase 6 (pembalikan revaluasi unrealized FX; tidak pernah
     * dari input pengguna): izin memposting pembalik pada periode `soft_closed`. Periode `hard_closed` tetap menolak.
     * `$allowClosingJournal` hanya diisi `YearEndClosingService::reopen()`: jurnal penutup tahun tidak dapat dibalik
     * lewat jalur lain (`InvalidJournalException::closingJournal()`); penanda `is_closing` ikut disalin ke pembaliknya.
     * Penanda `is_revaluation` jurnal asal disalin ke pembaliknya, supaya jurnal revaluasi dan pembaliknya dikenali
     * bersama.
     */
    public function reverse(Journal $journal, ?CarbonInterface $date = null, ?string $reason = null, bool $allowSoftClosed = false, bool $allowClosingJournal = false): Journal {
        return DB::transaction(function () use ($journal, $date, $reason, $allowSoftClosed, $allowClosingJournal): Journal {
            $original = Journal::query()->withoutGlobalScopes()->whereKey($journal->getKey())->lockForUpdate()->firstOrFail();

            $this->assertReversible($original, $allowClosingJournal);

            $lines = GeneralLedger::query()->where('journal_id', $original->id)->orderBy('line_no')->get();
            if ($lines->isEmpty()) {
                throw InvalidJournalException::noActiveLines();
            }

            $reversal = $this->journals->post(new JournalDraft(
                transactionDate: $date ?? now(),
                lines: $this->reversedLines($lines->all(), $original->branch_id),
                postingKey: ($original->posting_key ?? "journal:{$original->id}") . ':' . self::REVERSAL_PURPOSE,
                branchId: $original->branch_id,
                description: $this->prefixed($original->description ?? $original->code),
                sourceType: $original->source_type,
                sourceId: $original->source_id,
                allowSoftClosed: $allowSoftClosed,
                isRevaluation: (bool) $original->is_revaluation,
                isClosing: (bool) $original->is_closing,
            ));

            Journal::query()->withoutGlobalScopes()->whereKey($original->id)->update([
                'status'                 => JournalStatus::Reversed->value,
                'reversed_by_journal_id' => $reversal->id,
            ]);
            Journal::query()->withoutGlobalScopes()->whereKey($reversal->id)->update([
                'reverses_journal_id' => $original->id,
                'reversal_reason'     => $reason,
            ]);

            event(new AuditableModelSaved(
                $original,
                'reversed',
                ['status' => JournalStatus::Posted->value],
                [
                    'status'                 => JournalStatus::Reversed->value,
                    'reversed_by_journal_id' => $reversal->id,
                    'reversal_code'          => $reversal->code,
                    'reason'                 => $reason,
                ],
            ));

            return $reversal->refresh();
        });
    }

    /**
     * Jurnal milik dokumen (faktur, pembayaran, dokumen stok, aset) tidak dibalik dari halaman Jurnal: dokumennya akan
     * tetap berlaku sementara buku besarnya nol (keputusan pemilik produk 26 Desember 2026, no. 7). Journal Voucher dan
     * revaluasi FX boleh, karena keduanya tidak punya dokumen lain yang ikut berubah. Layanan dokumen memakai `reverse()`.
     *
     * @throws InvalidJournalException
     */
    public function assertNotOwnedByDocument(Journal $journal): void {
        if ($journal->source_type !== null && ! \in_array($journal->source_type, [(new JournalVoucher)->getMorphClass(), (new FxRevaluation)->getMorphClass()], true)) {
            throw InvalidJournalException::ownedByDocument();
        }
    }

    /**
     * Apakah jurnal dapat dibalik dari halaman Jurnal menurut asal, status, dan tautannya (tanpa menyentuh periode atau
     * baris). Dipakai UI untuk menampilkan tombol Balik; `reverse()` tetap memvalidasi ulang dengan kunci baris.
     */
    public function canReverse(Journal $journal): bool {
        try {
            $this->assertReversible($journal);
            $this->assertNotOwnedByDocument($journal);
        } catch (InvalidJournalException|JournalAlreadyReversedException) {
            return false;
        }

        return true;
    }

    private function assertReversible(Journal $original, bool $allowClosingJournal = false): void {
        // Jurnal penutup tahun hanya dibalik oleh `YearEndClosingService::reopen()` (tahun, periode, dan jurnal berubah
        // bersama); pembalikan lewat halaman Jurnal akan meninggalkan tahun `closed` tanpa jurnal penutup yang berlaku.
        if ($original->is_closing && $original->reverses_journal_id === null && ! $allowClosingJournal) {
            throw InvalidJournalException::closingJournal();
        }

        if ($original->reverses_journal_id !== null) {
            throw InvalidJournalException::reversalOfReversal();
        }

        if (\in_array($original->status, [JournalStatus::Reversed->value, JournalStatus::Voided->value], true)) {
            throw JournalAlreadyReversedException::make($original->code);
        }

        if ($original->legacy_unbalanced) {
            throw InvalidJournalException::legacyUnbalanced();
        }

        if ($original->status !== JournalStatus::Posted->value) {
            throw InvalidJournalException::notReversible((string) $original->status);
        }
    }

    /**
     * Baris pembalik: sisi dibalik, jumlah asing dan kurs disalin (Requirement 3.3 Fase 1), dan cabang SETIAP baris asal
     * disalin ke baris pembaliknya (Finance G1b, Requirement 3.3), bukan hanya cabang header, supaya jurnal lintas cabang
     * (revaluasi) dibalik per cabang.
     *
     * Jurnal legacy hasil backfill Fase 1 dapat memuat baris bercabang campuran yang tidak seimbang per kelompok cabang
     * (backfill hanya mengisi header, baris legacy menyimpan cabangnya sendiri). Menyalin cabang per baris pada jurnal
     * semacam itu akan ditolak validator (Requirement 3.2) dan membuatnya tak dapat dibalik lagi. Untuk kasus itu dipakai
     * perilaku lama: seluruh baris pembalik memakai cabang header jurnal asal.
     *
     * @param  list<GeneralLedger>  $lines
     * @return list<JournalLineDraft>
     */
    private function reversedLines(array $lines, ?string $headerBranchId): array {
        $make = fn (GeneralLedger $line, ?string $branchId): JournalLineDraft => new JournalLineDraft(
            accountId: $line->account_id,
            debit: $line->credit,
            credit: $line->debit,
            description: $this->prefixed($line->description),
            againstAccountId: $line->against_account_id,
            partyType: $line->partyable_type,
            partyId: $line->partyable_id,
            taxRuleVersionId: $line->tax_rule_version_id,
            // Pembalikan menyalin jumlah asing dan kurs; sisi dibalik bersama debit/kredit dasar (Requirement 3.3).
            foreign: $line->foreign_currency_code === null ? null : new ForeignAmount(
                $line->foreign_currency_code,
                (string) ($line->foreign_debit ?? $line->foreign_credit),
                (string) $line->exchange_rate,
                $line->exchange_rate_id,
            ),
            branchId: $branchId,
        );

        $perLine = array_map(fn (GeneralLedger $line): JournalLineDraft => $make($line, $line->branch_id), $lines);
        if (JournalDraftValidator::branchGroupsBalanced($perLine, $headerBranchId, $this->journals->baseCurrency()[1])) {
            return $perLine;
        }

        return array_map(fn (GeneralLedger $line): JournalLineDraft => $make($line, null), $lines);
    }

    private function prefixed(?string $text): ?string {
        return $text === null ? null : __('finances/journal.reversal_prefix') . $text;
    }
}
