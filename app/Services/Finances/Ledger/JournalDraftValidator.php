<?php

namespace App\Services\Finances\Ledger;

use App\Exceptions\Finances\InvalidJournalException;
use App\Exceptions\Finances\UnbalancedJournalException;
use App\Services\Finances\Currency\Decimal;
use InvalidArgumentException;
use RangeException;

/**
 * Validasi struktur dan keseimbangan draft jurnal tanpa akses database (Requirement 2.3-2.5): minimal 2 baris,
 * tidak ada nilai negatif, satu sisi per baris, pembulatan HALF_UP ke minor unit, lalu Σdebit = Σkredit pada
 * bilangan bulat minor unit. Dipisah dari `JournalService` agar invarian P-1 dapat diuji massal tanpa database.
 */
final class JournalDraftValidator {
    /**
     * @throws InvalidJournalException bila struktur draft tidak valid
     * @throws UnbalancedJournalException bila Σdebit ≠ Σkredit dalam minor unit
     */
    public static function validate(JournalDraft $draft, int $minorUnit): NormalizedJournal {
        $count = \count($draft->lines);
        if ($count < 2) {
            throw InvalidJournalException::tooFewLines($count);
        }

        $lines       = [];
        $totalDebit  = 0;
        $totalCredit = 0;
        $lineNo      = 0;

        foreach ($draft->lines as $line) {
            $lineNo++;

            $debit  = self::amount($line->debit, $lineNo);
            $credit = self::amount($line->credit, $lineNo);

            if ($debit < 0 || $credit < 0) {
                throw InvalidJournalException::negativeAmount($lineNo);
            }
            if ($debit > 0 && $credit > 0) {
                throw InvalidJournalException::bothSides($lineNo);
            }

            $debitMinor  = self::minor($line->debit, $minorUnit, $lineNo);
            $creditMinor = self::minor($line->credit, $minorUnit, $lineNo);
            if ($debitMinor === 0 && $creditMinor === 0) {
                throw InvalidJournalException::noAmount($lineNo);
            }

            if ($line->foreign !== null) {
                self::assertForeign($line->foreign, $debitMinor + $creditMinor, $minorUnit, $lineNo);
            }

            $totalDebit += $debitMinor;
            $totalCredit += $creditMinor;
            if (! \is_int($totalDebit) || ! \is_int($totalCredit)) {
                throw InvalidJournalException::amountOutOfRange($lineNo);
            }

            $lines[] = new NormalizedLine($line, $lineNo, $debitMinor, $creditMinor);
        }

        if ($totalDebit !== $totalCredit) {
            throw UnbalancedJournalException::make($totalDebit - $totalCredit, $minorUnit);
        }

        self::assertBranchGroupsBalanced($draft->branchId, $lines, $minorUnit);

        return new NormalizedJournal($lines, $totalDebit, $minorUnit);
    }

    /**
     * Cabang efektif sebuah baris: cabang barisnya sendiri, atau cabang draft bila kosong (Finance G1b, Requirement 3).
     */
    public static function effectiveBranch(JournalLineDraft $line, ?string $draftBranchId): ?string {
        return $line->branchId ?? $draftBranchId;
    }

    /**
     * Requirement 3.2: bila ada baris yang memakai cabangnya sendiri, setiap kelompok cabang efektif (termasuk "tanpa
     * cabang" sebagai satu kelompok) harus seimbang sendiri dalam minor unit, supaya laporan per cabang tetap seimbang.
     * Jurnal yang tidak memakai cabang per baris (semua jalur dokumen) tidak diperiksa.
     *
     * @param  list<NormalizedLine>  $lines
     *
     * @throws InvalidJournalException bila suatu kelompok cabang tidak seimbang
     */
    private static function assertBranchGroupsBalanced(?string $draftBranchId, array $lines, int $minorUnit): void {
        $perLine = false;
        foreach ($lines as $line) {
            if ($line->draft->branchId !== null) {
                $perLine = true;

                break;
            }
        }
        if (! $perLine) {
            return;
        }

        $difference = [];
        foreach ($lines as $line) {
            $key              = self::effectiveBranch($line->draft, $draftBranchId) ?? '';
            $difference[$key] = ($difference[$key] ?? 0) + $line->debitMinor - $line->creditMinor;
        }
        foreach ($difference as $key => $minor) {
            if ($minor !== 0) {
                throw InvalidJournalException::branchGroupUnbalanced($key === '' ? null : (string) $key, $minor, $minorUnit);
            }
        }
    }

    /**
     * Apakah kelompok cabang efektif seimbang, untuk pemanggil yang memilih bentuk draft sebelum memposting (pembalikan
     * jurnal legacy). Memakai aturan yang sama dengan `validate()`; baris yang nilainya tidak dapat dibulatkan dianggap
     * seimbang di sini karena `validate()` menolaknya dengan pesan barisnya sendiri.
     *
     * @param  list<JournalLineDraft>  $drafts
     */
    public static function branchGroupsBalanced(array $drafts, ?string $draftBranchId, int $minorUnit): bool {
        $difference = [];
        foreach ($drafts as $index => $line) {
            try {
                $debit  = self::minor($line->debit, $minorUnit, $index + 1);
                $credit = self::minor($line->credit, $minorUnit, $index + 1);
            } catch (InvalidJournalException) {
                return true;
            }
            $key              = self::effectiveBranch($line, $draftBranchId) ?? '';
            $difference[$key] = ($difference[$key] ?? 0) + $debit - $credit;
        }

        return array_filter($difference, fn (int $minor): bool => $minor !== 0) === [];
    }

    /**
     * Requirement 3.4: nilai dasar baris = jumlah asing × kurs (HALF_UP ke minor unit) dalam toleransi satu minor unit.
     * Aritmetika `Decimal` (BigDecimal), tanpa float.
     */
    private static function assertForeign(ForeignAmount $foreign, int $baseMinor, int $minorUnit, int $lineNo): void {
        try {
            $amount = Decimal::normalize($foreign->amount);
            $rate   = Decimal::normalize($foreign->rate);
        } catch (InvalidArgumentException) {
            throw InvalidJournalException::foreignMismatch($lineNo);
        }

        if ($foreign->currencyCode === '' || Decimal::compare($amount, '0') <= 0 || Decimal::compare($rate, '0') <= 0) {
            throw InvalidJournalException::foreignMismatch($lineNo);
        }

        $expected      = Decimal::roundHalfUp(Decimal::multiply($amount, $rate), $minorUnit);
        $expectedMinor = MinorUnit::toMinor($expected, $minorUnit);
        if (abs($expectedMinor - $baseMinor) > 1) {
            throw InvalidJournalException::foreignMismatch($lineNo);
        }
    }

    private static function amount(float|int|string $value, int $lineNo): float {
        if (\is_string($value) && ! is_numeric($value)) {
            throw InvalidJournalException::nonNumericAmount($lineNo);
        }

        $number = (float) $value;
        if (! is_finite($number)) {
            throw InvalidJournalException::amountOutOfRange($lineNo);
        }

        return $number;
    }

    private static function minor(float|int|string $value, int $minorUnit, int $lineNo): int {
        try {
            return MinorUnit::toMinor($value, $minorUnit);
        } catch (RangeException) {
            throw InvalidJournalException::amountOutOfRange($lineNo);
        } catch (InvalidArgumentException) {
            throw InvalidJournalException::nonNumericAmount($lineNo);
        }
    }
}
