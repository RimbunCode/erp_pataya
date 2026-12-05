<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\PartyLedgerService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Umur piutang/utang per pihak (Finance Fase 5, Task 7.1, Requirement 7.1-7.3) di atas
 * `PartyLedgerService::openItems`. Dihitung satu pihak pada satu waktu.
 *
 * - Jatuh tempo dari `payment_schedules.due_date` (hari kalender zona perusahaan). Sisa per termin TIDAK dibaca dari
 *   kolom termin (itu keadaan hari ini), melainkan dibagikan ulang dari total terselesaikan open item pada tanggal
 *   laporan, dengan urutan yang sama seperti `PaymentAllocationService` (termin tertua lebih dulu), sehingga tanggal
 *   lampau benar dan hari ini sama dengan termin tersimpan.
 * - Invoice tanpa termin: jatuh tempo pada tanggal faktur (Q-P5-1). Bagian invoice yang tidak tercakup jumlah termin
 *   masuk termin terakhir.
 * - Uang muka dan kredit retur terbuka tidak berumur: kolom tersendiri.
 * - Cabang adalah cabang DOKUMEN (invoice, retur, pembayaran), karena jurnal otomatis tidak membawa cabang. Saringan
 *   dilakukan sesudah open item dihitung, agar alokasi dari cabang lain tetap mengurangi tagihannya.
 *
 * Nilai dasar disajikan positif = masih terutang pada kedua sisi.
 */
final class AgingBuilder {
    private const SCALE = 4;
    private const BATCH = 500;

    public function __construct(private readonly FiscalPeriodService $periods) {}

    /**
     * @param  PartyLedgerService  $ledger  instance baru per operasi (himpunan akun kontrol di-memo)
     * @param  iterable<string>  $partyIds  pihak yang dihitung, dalam urutan tampil
     * @param  string  $asOf  `Y-m-d` zona perusahaan
     * @param  string|null  $branchId  cabang dokumen; null = semua, termasuk dokumen tanpa cabang
     * @return Generator<int, array{partyId: string, base: AgingAmounts, currencies: array<string, array{original: AgingAmounts, base: AgingAmounts}>}>
     *                                                                                                                                                  hanya pihak yang punya open item
     */
    public function parties(PartyLedgerService $ledger, PartySide $side, iterable $partyIds, string $asOf, ?string $branchId, AgingBuckets $buckets, ?string $baseCurrency): Generator {
        $morph = $side->morphClass();
        $day   = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, 'UTC');

        foreach ($partyIds as $partyId) {
            $items = $ledger->openItems(['type' => $morph, 'id' => $partyId], $asOf);
            if ($branchId !== null) {
                $items = $this->inBranch($items, $branchId);
            }
            if ($items === []) {
                continue;
            }

            $schedules  = $this->schedules($items);
            $total      = new AgingAmounts;
            $currencies = [];
            foreach ($items as $item) {
                $currency = (string) $item['currency_code'];
                $foreign  = $currency !== '' && $currency !== $baseCurrency;
                if ($foreign) {
                    $currencies[$currency] ??= ['original' => new AgingAmounts, 'base' => new AgingAmounts];
                }

                $base        = $side->present(BigDecimal::of($item['outstanding_base']));
                $outstanding = BigDecimal::of($item['outstanding']);

                if ($item['kind'] !== 'invoice') {
                    // Uang muka dan kredit bertanda berlawanan dengan tagihan; disimpan positif sebagai pengurang.
                    $column = $item['kind'] === 'advance' ? AgingAmounts::ADVANCE : AgingAmounts::CREDIT;
                    $total->addDeduction($column, $base->negated());
                    if ($foreign) {
                        $currencies[$currency]['base']->addDeduction($column, $base->negated());
                        $currencies[$currency]['original']->addDeduction($column, $outstanding);
                    }

                    continue;
                }

                $parts     = $this->terms($item, $schedules[$item['document_type']][$item['document_id']] ?? []);
                $remaining = $base;
                $last      = array_key_last($parts);
                foreach ($parts as $index => $part) {
                    // Nilai dasar dibagi sebanding; termin terakhir menerima sisa agar jumlahnya persis.
                    $share     = $index === $last ? $remaining : $base->multipliedBy($part['amount'])->dividedBy($outstanding, self::SCALE, RoundingMode::HalfUp);
                    $remaining = $remaining->minus($share);
                    $bucket    = $buckets->column($this->daysOverdue($day, $part['due']));

                    $total->addDue($bucket, $share);
                    if ($foreign) {
                        $currencies[$currency]['base']->addDue($bucket, $share);
                        $currencies[$currency]['original']->addDue($bucket, $part['amount']);
                    }
                }
            }
            ksort($currencies);

            yield ['partyId' => (string) $partyId, 'base' => $total, 'currencies' => $currencies];
        }
    }

    /**
     * Pecahan sisa sebuah invoice per jatuh tempo.
     *
     * @param  array{date: string, amount: string, allocated: string, outstanding: string}  $item
     * @param  list<array{due: string, amount: BigDecimal}>  $schedules  urut jatuh tempo, lalu id
     * @return list<array{due: string, amount: BigDecimal}> jumlahnya persis sama dengan `outstanding`
     */
    private function terms(array $item, array $schedules): array {
        $outstanding = BigDecimal::of($item['outstanding']);
        if ($schedules === []) {
            return [['due' => $item['date'], 'amount' => $outstanding]];
        }

        $settled = BigDecimal::of($item['allocated']);
        $parts   = [];
        $open    = BigDecimal::zero()->toScale(self::SCALE);
        foreach ($schedules as $schedule) {
            $used    = $settled->isLessThan($schedule['amount']) ? $settled : $schedule['amount'];
            $settled = $settled->minus($used);
            $rest    = $schedule['amount']->minus($used);
            $open    = $open->plus($rest);
            $parts[] = ['due' => $schedule['due'], 'amount' => $rest];
        }

        $difference = $outstanding->minus($open);
        if ($difference->isPositive()) {
            // Jumlah termin kurang dari nilai invoice (mis. pembulatan): sisanya pada termin terakhir.
            $last                   = array_key_last($parts);
            $parts[$last]['amount'] = $parts[$last]['amount']->plus($difference);
        }
        // Jumlah termin lebih dari nilai invoice: kelebihannya dipangkas dari termin tertua.
        $excess = $difference->isNegative() ? $difference->negated() : BigDecimal::zero();
        foreach ($parts as $index => $part) {
            if (! $excess->isPositive()) {
                break;
            }
            $cut                     = $excess->isLessThan($part['amount']) ? $excess : $part['amount'];
            $parts[$index]['amount'] = $part['amount']->minus($cut);
            $excess                  = $excess->minus($cut);
        }

        return array_values(array_filter($parts, fn (array $part): bool => $part['amount']->isPositive()));
    }

    private function daysOverdue(CarbonImmutable $asOf, string $due): int {
        return (int) CarbonImmutable::createFromFormat('!Y-m-d', $due, 'UTC')->diffInDays($asOf, false);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>> hanya item yang dokumennya milik cabang itu
     */
    private function inBranch(array $items, string $branchId): array {
        $owned = [];
        foreach ($this->idsByType($items) as $type => $ids) {
            $table = match ($type) {
                (new SalesInvoice)->getMorphClass()    => (new SalesInvoice)->getTable(),
                (new PurchaseInvoice)->getMorphClass() => (new PurchaseInvoice)->getTable(),
                (new PaymentEntry)->getMorphClass()    => (new PaymentEntry)->getTable(),
                default                                => null,
            };
            if ($table === null) {
                continue;
            }
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                foreach (DB::table($table)->whereIn('id', $batch)->where('branch_id', $branchId)->pluck('id') as $id) {
                    $owned[$type][(string) $id] = true;
                }
            }
        }

        return array_values(array_filter($items, fn (array $item): bool => isset($owned[$item['document_type']][$item['document_id']])));
    }

    /**
     * Termin aktif invoice yang masih terbuka.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, list<array{due: string, amount: BigDecimal}>>> jenis => id dokumen => termin
     */
    private function schedules(array $items): array {
        $schedules = [];
        foreach ($this->idsByType(array_filter($items, fn (array $item): bool => $item['kind'] === 'invoice')) as $type => $ids) {
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                $rows = DB::table('payment_schedules')
                    ->where('payment_scheduleable_type', $type)
                    ->whereIn('payment_scheduleable_id', $batch)
                    ->whereNull('deleted_at')
                    ->orderBy('due_date')
                    ->orderBy('id')
                    ->get(['payment_scheduleable_id', 'due_date', 'payment_amount']);
                foreach ($rows as $row) {
                    $schedules[$type][(string) $row->payment_scheduleable_id][] = [
                        'due'    => $this->periods->businessDay(CarbonImmutable::parse((string) $row->due_date, (string) config('app.timezone'))),
                        'amount' => BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($row->payment_amount ?? 0), self::SCALE)),
                    ];
                }
            }
        }

        return $schedules;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, list<string>>
     */
    private function idsByType(array $items): array {
        $ids = [];
        foreach ($items as $item) {
            $ids[$item['document_type']][] = $item['document_id'];
        }

        return $ids;
    }
}
