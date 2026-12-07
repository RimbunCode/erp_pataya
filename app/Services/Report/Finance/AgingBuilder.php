<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\PartyLedgerService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Umur piutang/utang per pihak (Finance Fase 5, Task 7.1, Requirement 7.1-7.3) di atas
 * `PartyLedgerService::openItemsByParty`. Dihitung per kelompok `GROUP` pihak: jumlah query tetap per kelompok dan hanya
 * dokumen satu kelompok yang ditahan di memori.
 *
 * - Jatuh tempo dari `payment_schedules.due_date` (hari kalender zona perusahaan). Sisa per termin TIDAK dibaca dari
 *   kolom termin (itu keadaan hari ini), melainkan dibagikan ulang dari total terselesaikan open item pada tanggal
 *   laporan, dengan urutan yang sama seperti `PaymentAllocationService` (termin tertua lebih dulu), sehingga tanggal
 *   lampau benar dan hari ini sama dengan termin tersimpan. Baris termin (jatuh tempo dan jumlah) sendiri dibaca menurut
 *   keadaan sekarang, juga untuk tanggal lampau.
 * - Invoice tanpa termin: jatuh tempo pada tanggal faktur (Q-P5-1), begitu pula bagian invoice yang tidak tercakup
 *   jumlah termin (kecuali sisa pembulatan di bawah 0,01, yang masuk termin terakhir, U-5-36); kelebihan jumlah termin
 *   dipangkas dari termin terakhir (U-5-28).
 * - Uang muka dan kredit retur terbuka tidak berumur: kolom tersendiri.
 * - Cabang adalah cabang DOKUMEN (invoice, retur, pembayaran), karena jurnal otomatis tidak membawa cabang. Saringan
 *   dilakukan sesudah open item dihitung, agar alokasi dari cabang lain tetap mengurangi tagihannya.
 *
 * Nilai dasar disajikan positif = masih terutang pada kedua sisi.
 */
final class AgingBuilder {
    /** Jumlah pihak yang open item, cabang dokumen, dan terminnya dibaca sekaligus. */
    public const GROUP = 100;

    private const SCALE = 4;

    /**
     * Kekurangan jumlah termin di bawah ini (nilai mutlak, satu satuan terkecil dua desimal) dianggap sisa pembulatan dan
     * digabung ke termin terakhir (U-5-36). Konstanta yang sudah ada tidak cocok: `PaymentAllocationService::ROUNDING_TOLERANCE`
     * bernilai 0,005 (bukan 0,01), dan toleransi 0,01 lain bersifat privat bertipe float.
     */
    private const TERM_ROUNDING_LIMIT = '0.01';

    public function __construct(private readonly FiscalPeriodService $periods) {}

    /**
     * @param  PartyLedgerService  $ledger  instance baru per operasi (himpunan akun kontrol di-memo)
     * @param  list<string>  $partyIds  pihak yang dihitung, dalam urutan tampil
     * @param  string  $asOf  `Y-m-d` zona perusahaan
     * @param  string|null  $branchId  cabang dokumen; null = semua, termasuk dokumen tanpa cabang
     * @return Generator<int, array{partyId: string, base: AgingAmounts, currencies: array<string, array{original: AgingAmounts, base: AgingAmounts}>}>
     *                                                                                                                                                  hanya pihak yang punya open item
     */
    public function parties(PartyLedgerService $ledger, PartySide $side, array $partyIds, string $asOf, ?string $branchId, AgingBuckets $buckets, ?string $baseCurrency): Generator {
        $morph = $side->morphClass();
        $day   = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, 'UTC');

        foreach (array_chunk($partyIds, self::GROUP) as $group) {
            $open      = $ledger->openItemsByParty($morph, $group, $asOf);
            $documents = array_merge([], ...array_values($open));
            if ($branchId !== null) {
                $owned = $this->branchDocuments($documents, $branchId);
                $mine  = fn (array $item): bool => isset($owned[$item['document_type']][$item['document_id']]);
                $open  = array_map(fn (array $items): array => array_values(array_filter($items, $mine)), $open);
                // Termin hanya dibaca untuk dokumen cabang laporan.
                $documents = array_filter($documents, $mine);
            }
            $schedules = $this->schedules($documents);
            // Penyesuaian revaluasi unrealized FX per pihak (Fase 6): bukan open item, tetapi bagian saldo pihak. Tanpa
            // saringan cabang (jurnal revaluasi tidak membawa cabang dokumen), jadi hanya pada laporan semua cabang.
            $revaluation = $branchId === null ? ($ledger->revaluationAdjustments($asOf, null, $morph, $group)[$morph] ?? []) : [];

            foreach ($group as $partyId) {
                $items    = $open[$partyId] ?? [];
                $adjusted = $side->present(BigDecimal::of($revaluation[$partyId] ?? '0'));
                if ($items === [] && $adjusted->isZero()) {
                    continue;
                }

                $total = new AgingAmounts;
                $total->addRevaluation($adjusted);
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
        if ($difference->isNegative()) {
            // Jumlah termin lebih dari nilai invoice: kelebihannya dipangkas dari termin terakhir, mundur bila perlu.
            $excess = $difference->negated();
            for ($index = \count($parts) - 1; $index >= 0 && $excess->isPositive(); $index--) {
                $cut                     = $excess->isLessThan($parts[$index]['amount']) ? $excess : $parts[$index]['amount'];
                $parts[$index]['amount'] = $parts[$index]['amount']->minus($cut);
                $excess                  = $excess->minus($cut);
            }
        } elseif ($difference->isPositive() && $difference->isLessThan(self::TERM_ROUNDING_LIMIT)) {
            // Sisa pembulatan (kurang dari 0,01): digabung ke termin terakhir, bukan baris tunggakan tanggal faktur (U-5-36).
            $last                   = array_key_last($parts);
            $parts[$last]['amount'] = $parts[$last]['amount']->plus($difference);
        } elseif ($difference->isPositive()) {
            // Bagian invoice yang tidak tercakup jumlah termin jatuh tempo pada tanggal faktur. Pelunasan mengisi termin
            // tersimpan lebih dulu (seperti pembayaran, U-5-35), jadi bagian ini baru berkurang sesudah semua termin penuh.
            // Di depan, agar sisa pembagian nilai dasar tetap jatuh pada termin terakhir.
            array_unshift($parts, ['due' => $item['date'], 'amount' => $difference]);
        }

        return array_values(array_filter($parts, fn (array $part): bool => $part['amount']->isPositive()));
    }

    private function daysOverdue(CarbonImmutable $asOf, string $due): int {
        return (int) CarbonImmutable::createFromFormat('!Y-m-d', $due, 'UTC')->diffInDays($asOf, false);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, array<string, true>> jenis => id dokumen yang milik cabang itu
     */
    private function branchDocuments(array $items, string $branchId): array {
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
            foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
                foreach (DB::table($table)->whereIn('id', $batch)->where('branch_id', $branchId)->pluck('id') as $id) {
                    $owned[$type][(string) $id] = true;
                }
            }
        }

        return $owned;
    }

    /**
     * Termin aktif invoice yang masih terbuka.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, list<array{due: string, amount: BigDecimal}>>> jenis => id dokumen => termin
     */
    private function schedules(array $items): array {
        $schedules = [];
        // Sekali per kelompok: setiap panggilan membaca setting, jadi tidak boleh diulang per baris termin.
        $timezone = $this->periods->companyTimezone();
        foreach ($this->idsByType(array_filter($items, fn (array $item): bool => $item['kind'] === 'invoice')) as $type => $ids) {
            foreach (array_chunk($ids, InListLimit::OTHER) as $batch) {
                $rows = DB::table('payment_schedules')
                    ->where('payment_scheduleable_type', $type)
                    ->whereIn('payment_scheduleable_id', $batch)
                    ->whereNull('deleted_at')
                    ->orderBy('due_date')
                    ->orderBy('id')
                    ->get(['payment_scheduleable_id', 'due_date', 'payment_amount']);
                foreach ($rows as $row) {
                    $schedules[$type][(string) $row->payment_scheduleable_id][] = [
                        'due'    => CarbonImmutable::parse((string) $row->due_date, (string) config('app.timezone'))->setTimezone($timezone)->toDateString(),
                        'amount' => BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($row->payment_amount ?? 0), self::SCALE)),
                    ];
                }
            }
        }

        return $schedules;
    }

    /**
     * Tanpa ulangan: dokumen yang tampil pada dua pihak tidak boleh membuat terminnya terbaca dua kali.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, list<string>>
     */
    private function idsByType(array $items): array {
        $ids = [];
        foreach ($items as $item) {
            $ids[$item['document_type']][$item['document_id']] = $item['document_id'];
        }

        return array_map('array_values', $ids);
    }
}
