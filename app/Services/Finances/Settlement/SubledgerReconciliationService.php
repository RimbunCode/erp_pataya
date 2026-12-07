<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi sub-ledger piutang/utang (Finance Fase 4, Task 9.2; Requirement 9). Read-only.
 *
 * - `ledger` (a): per akun kontrol, saldo seluruh pihak + "tanpa pihak" (definisi K7) = saldo baris aktif buku besar;
 *   himpunan akun kontrol yang kosong padahal ada invoice terposting juga pelanggaran, karena tidak ada yang diperiksa;
 * - `open_items` (a): per pihak, Σ open items = saldo pihak dikurangi bagian dari jurnal di luar sub-ledger
 *   (`PartyLedgerService::balancesOutsideSubledger()`); bagian itu dilaporkan terpisah pada `outside` dan tidak
 *   menggagalkan apa pun (keputusan 4 Desember 2026, U-9-2);
 * - `totals` (b): `paid_amount` = Σ alokasi aktif `invoice` + `advance_application`, `credited_amount` = Σ alokasi aktif
 *   `credit_note` pada faktur tujuan dan retur sumbernya; juga alokasi aktif atas dokumen yang tidak ada;
 * - `journals` (c): setiap alokasi aktif punya jurnal `posted` milik sumbernya, kecuali nota kredit tanpa selisih kurs;
 * - `over_document` (d): `paid_amount + credited_amount` tidak melebihi `amount`;
 * - retur (e): retur terposting tanpa nota kredit aktif yang faktur asalnya masih bersisa; yang tidak mungkin
 *   mengurangi faktur asalnya dilaporkan terpisah (keputusan 4 Desember 2026, J2). Melanggar hanya selagi sakelar nyala.
 *
 * `$asOf` hanya berlaku untuk (a): total dokumen, alokasi, dan retur tidak punya riwayat per tanggal, jadi (b)-(e)
 * selalu keadaan sekarang.
 *
 * Toleransi: dua angka dianggap berbeda bila selisih mutlaknya SATU minor unit atau lebih, paling halus 4 desimal
 * (skala kolom). (a) memakai minor unit mata uang dasar; (b) dan (d) memakai minor unit mata uang dokumen (kosong =
 * mata uang dasar). Dibandingkan dengan `BigDecimal`, bukan float.
 */
final class SubledgerReconciliationService {
    public const CHECKS = ['ledger', 'open_items', 'totals', 'journals', 'over_document'];
    private const SCALE = 4;
    private const BATCH = 500;

    /** Jenis pihak yang namanya boleh dibaca untuk laporan; nilai lain di buku besar hanya ditampilkan dengan id-nya. */
    private const PARTY_TYPES = [Customer::class, Supplier::class];

    /** @var array<string, int> */
    private array $minorUnits = [];

    public function __construct(
        private readonly FxEngine $fx,
        private readonly FiscalPeriodService $periods,
        private readonly PaymentAllocationService $allocations,
        private readonly ReturnCreditAudit $returns,
        private readonly PaymentSettlementSwitch $switch,
    ) {}

    /**
     * @param  string|null  $asOf  hari perusahaan `Y-m-d` untuk (a); null = hari ini
     * @param  bool  $includeReturns  false: lewati (e), mis. bila pemanggil menilai retur sendiri
     * @param  int  $limit  jumlah contoh yang disimpan per pemeriksaan; jumlah pelanggarannya selalu penuh
     * @return array{
     *     as_of: string,
     *     switch_on: bool,
     *     checks: array<string, array{count: int, samples: list<string>}>,
     *     outside: array{count: int, samples: list<string>},
     *     returns: array<string, array{count: int, samples: list<string>}>|null,
     *     failed: bool
     * }
     */
    public function run(?string $asOf = null, bool $includeReturns = true, int $limit = 100): array {
        $asOf ??= $this->periods->businessDay(CarbonImmutable::now());
        $checks = array_fill_keys(self::CHECKS, ['count' => 0, 'samples' => []]);
        // Teks pelanggaran baru dibentuk (beserta query-nya) bila contohnya masih disimpan.
        $add = function (string $check, Closure $line) use (&$checks, $limit): void {
            $checks[$check]['count']++;
            if (\count($checks[$check]['samples']) < $limit) {
                $checks[$check]['samples'][] = $line();
            }
        };

        $this->checkControlAccounts($add);
        $outside = ['count' => 0, 'samples' => []];
        $this->checkSubledger($asOf, $add, function (Closure $line) use (&$outside, $limit): void {
            $outside['count']++;
            if (\count($outside['samples']) < $limit) {
                $outside['samples'][] = $line();
            }
        });
        $this->checkDocumentTotals($add);
        $this->checkAllocations($add);

        $switchOn = $this->switch->isEnabled();
        $returns  = $includeReturns ? $this->checkReturns($limit) : null;

        $failed = collect($checks)->contains(fn (array $check): bool => $check['count'] > 0)
            || ($switchOn && $returns !== null && $returns['blocking']['count'] > 0);

        return ['as_of' => $asOf, 'switch_on' => $switchOn, 'checks' => $checks, 'outside' => $outside, 'returns' => $returns, 'failed' => $failed];
    }

    /**
     * Tanggal terjauh yang sudah dipakai jurnal atau alokasi, paling awal hari ini: dipakai aktivasi sakelar agar
     * transaksi bertanggal maju ikut diperiksa.
     */
    public function latestActivityDay(): string {
        $days     = [$this->periods->businessDay(CarbonImmutable::now())];
        $journals = DB::table('journals')->max('transaction_date');
        if ($journals !== null) {
            $days[] = $this->periods->businessDay(CarbonImmutable::parse($journals, (string) config('app.timezone')));
        }
        $allocated = DB::table('payment_allocations')->max('allocated_at');
        if ($allocated !== null) {
            $days[] = substr((string) $allocated, 0, 10);
        }

        return max($days);
    }

    private function checkControlAccounts(Closure $add): void {
        if (app(ControlAccountSet::class)->ids() !== []) {
            return;
        }

        $posted = DB::table('journals')
            ->whereIn('source_type', [(new SalesInvoice)->getMorphClass(), (new PurchaseInvoice)->getMorphClass()])
            ->where('status', JournalStatus::Posted->value)
            ->distinct()
            ->count('source_id');
        if ($posted > 0) {
            $add('ledger', fn (): string => __('finances/paymentAllocation.reconciliation.no_control_accounts', ['count' => $posted]));
        }
    }

    private function checkSubledger(string $asOf, Closure $add, Closure $note): void {
        $minorUnit = $this->minorUnit(null);
        $ledger    = app(PartyLedgerService::class);

        $booked    = $ledger->ledgerTotalsByAccount($asOf);
        $subledger = $ledger->subledgerTotalsByAccount($asOf);
        $accounts  = array_values(array_unique([...array_keys($booked), ...array_keys($subledger)]));
        sort($accounts);
        foreach ($accounts as $accountId) {
            $left  = $this->amount($subledger[$accountId] ?? 0);
            $right = $this->amount($booked[$accountId] ?? 0);
            if ($this->differs($left, $right, $minorUnit)) {
                $add('ledger', function () use ($accountId, $left, $right): string {
                    $account = DB::table('accounts')->where('id', $accountId)->first(['account_number', 'account_name']);

                    return __('finances/paymentAllocation.reconciliation.ledger_line', [
                        'account'    => $account === null ? $accountId : "{$account->account_number} {$account->account_name}",
                        'subledger'  => (string) $left,
                        'ledger'     => (string) $right,
                        'difference' => (string) $left->minus($right),
                    ]);
                });
            }
        }

        $outside = $ledger->balancesOutsideSubledger($asOf);
        // Penyesuaian revaluasi unrealized FX (Fase 6) adalah penyesuaian nilai dasar atas open item, bukan jurnal di luar
        // sub-ledger; saldo pihak dikurangi keduanya sebelum dibandingkan dengan open item (jumlah asing tidak berubah).
        $revaluation = $ledger->revaluationAdjustments($asOf);
        foreach ($ledger->partiesWithEntries($asOf) as $party) {
            $revalued = $this->amount($revaluation[$party['type']][$party['id']] ?? 0);
            $balance  = $this->amount($ledger->balance($party, $asOf))->minus($revalued);
            $other    = $this->amount($outside[$party['type']][$party['id']] ?? 0);
            $open     = collect($ledger->openItems($party, $asOf))
                ->reduce(fn (BigDecimal $sum, array $item): BigDecimal => $sum->plus($item['outstanding_base']), BigDecimal::zero()->toScale(self::SCALE));
            if (! $other->isZero()) {
                $note(fn (): string => __('finances/paymentAllocation.reconciliation.outside_line', [
                    'party'  => $this->partyLabel($party),
                    'amount' => (string) $other,
                ]));
            }
            if ($this->differs($balance->minus($other), $open, $minorUnit)) {
                $add('open_items', fn (): string => __('finances/paymentAllocation.reconciliation.party_line', [
                    'party'      => $this->partyLabel($party),
                    'balance'    => (string) $balance,
                    'other'      => (string) $other,
                    'open'       => (string) $open,
                    'difference' => (string) $balance->minus($other)->minus($open),
                ]));
            }
        }
    }

    private function checkDocumentTotals(Closure $add): void {
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $type) {
            $model = new $type;
            $morph = $model->getMorphClass();
            DB::table($model->getTable())
                ->select(['id', 'code', 'currency_code', 'amount', 'paid_amount', 'credited_amount', 'status', 'deleted_at'])
                ->chunkById(self::BATCH, function (Collection $documents) use ($morph, $type, $add): void {
                    $ids      = $documents->pluck('id')->all();
                    $received = $this->allocationSums('allocatable', $morph, $ids);
                    $given    = $this->allocationSums('source', $morph, $ids);

                    foreach ($documents as $document) {
                        $zero     = BigDecimal::zero()->toScale(self::SCALE);
                        $paid     = $received[$document->id]['paid'] ?? $zero;
                        $credited = ($received[$document->id]['credit'] ?? $zero)->plus($given[$document->id]['credit'] ?? $zero);
                        $minor    = $this->minorUnit($document->currency_code);
                        $label    = class_basename($type) . ' ' . ($document->code ?? $document->id);

                        foreach (['paid_amount' => $paid, 'credited_amount' => $credited] as $column => $expected) {
                            $stored = $this->amount($document->{$column});
                            if ($this->differs($stored, $expected, $minor)) {
                                $add('totals', fn (): string => __('finances/paymentAllocation.reconciliation.totals_line', [
                                    'document'    => $label,
                                    'column'      => $column,
                                    'stored'      => (string) $stored,
                                    'allocations' => (string) $expected,
                                    'difference'  => (string) $stored->minus($expected),
                                ]) . $this->totalsHint($morph, $document, $column === 'paid_amount' && $stored->isGreaterThan($expected)));
                            }
                        }

                        $over = $this->amount($document->paid_amount)->plus($this->amount($document->credited_amount))->minus($this->amount($document->amount));
                        if ($over->isPositive() && $this->differs($over, $zero, $minor)) {
                            $add('over_document', fn (): string => __('finances/paymentAllocation.reconciliation.over_line', [
                                'document' => $label,
                                'amount'   => (string) $this->amount($document->amount),
                                'excess'   => (string) $over,
                            ]));
                        }
                    }
                });
        }
    }

    /**
     * Keterangan tindak lanjut sebuah selisih total: keadaan dokumen, dan untuk total terbayar yang lebih besar dari
     * alokasinya, apakah masih ada pembayaran lama yang dapat menjelaskannya.
     */
    private function totalsHint(string $morph, object $document, bool $paidUnallocated): string {
        $hint = match (true) {
            $document->deleted_at !== null                                                                      => __('finances/paymentAllocation.reconciliation.totals_hint.deleted'),
            \in_array(FormStatus::CANCELED->value, (array) json_decode((string) $document->status, true), true) => __('finances/paymentAllocation.reconciliation.totals_hint.canceled'),
            default                                                                                             => '',
        };
        if (! $paidUnallocated) {
            return $hint;
        }
        $pending = $this->allocations->legacyPaymentsQuery()->where('p.paymentable_type', $morph)->where('p.paymentable_id', $document->id)->exists();

        return $hint . __('finances/paymentAllocation.reconciliation.totals_hint.' . ($pending ? 'pending' : 'unexplained'));
    }

    /**
     * Jumlah alokasi aktif per dokumen pada satu ujung (`allocatable` atau `source`).
     *
     * @param  list<int|string>  $ids
     * @return array<string, array<string, BigDecimal>> id => `paid` | `credit` => jumlah
     */
    private function allocationSums(string $end, string $morph, array $ids): array {
        $rows = DB::table('payment_allocations')
            ->where("{$end}_type", $morph)
            ->whereIn("{$end}_id", $ids)
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->groupBy("{$end}_id", 'kind')
            ->selectRaw("{$end}_id as document_id, kind, SUM(allocated_amount) as total")
            ->get();

        $sums = [];
        foreach ($rows as $row) {
            $bucket                           = $row->kind === PaymentAllocation::KIND_CREDIT_NOTE ? 'credit' : 'paid';
            $sums[$row->document_id][$bucket] = ($sums[$row->document_id][$bucket] ?? BigDecimal::zero()->toScale(self::SCALE))->plus($this->amount($row->total));
        }

        return $sums;
    }

    /** (c), dan bagian (b) untuk alokasi aktif yang dokumen tujuannya tidak ada. */
    private function checkAllocations(Closure $add): void {
        $payment = (new PaymentEntry)->getMorphClass();
        $tables  = [];
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $type) {
            $model                           = new $type;
            $tables[$model->getMorphClass()] = $model->getTable();
        }

        DB::table('payment_allocations')
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->select(['id', 'payment_entry_id', 'source_type', 'source_id', 'allocatable_type', 'allocatable_id', 'kind', 'realized_fx', 'journal_id'])
            ->chunkById(self::BATCH, function (Collection $rows) use ($add, $payment, $tables): void {
                $journals = DB::table('journals')->whereIn('id', $rows->pluck('journal_id')->filter()->values()->all())->get(['id', 'status', 'source_type', 'source_id'])->keyBy('id');
                $existing = [];
                foreach ($rows->groupBy('allocatable_type') as $type => $group) {
                    $existing[$type] = isset($tables[$type]) ? DB::table($tables[$type])->whereIn('id', $group->pluck('allocatable_id')->all())->pluck('id')->flip() : collect();
                }

                foreach ($rows as $row) {
                    $origin = $row->payment_entry_id !== null ? [$payment, $row->payment_entry_id] : [$row->source_type, $row->source_id];
                    $label  = fn (): string => $this->allocationLabel($row, $origin, $tables);
                    if (! $existing[$row->allocatable_type]->has($row->allocatable_id)) {
                        $add('totals', fn (): string => __('finances/paymentAllocation.reconciliation.orphan_line', ['allocation' => $label()]));
                    }

                    $journal = $row->journal_id === null ? null : $journals->get($row->journal_id);
                    $problem = match (true) {
                        $row->journal_id === null                                                                    => $row->kind === PaymentAllocation::KIND_CREDIT_NOTE && $this->amount($row->realized_fx)->isZero() ? null : 'missing',
                        $journal === null                                                                            => 'missing',
                        $journal->status !== JournalStatus::Posted->value                                            => 'not_posted',
                        $journal->source_type !== $origin[0] || (string) $journal->source_id !== (string) $origin[1] => 'foreign',
                        default                                                                                      => null,
                    };
                    if ($problem !== null) {
                        $wayOut = $row->kind === PaymentAllocation::KIND_CREDIT_NOTE ? 'credit_note' : 'payment';
                        $add('journals', fn (): string => __("finances/paymentAllocation.reconciliation.journal_{$problem}", ['allocation' => $label()])
                            . __("finances/paymentAllocation.reconciliation.journal_way_out.{$wayOut}"));
                    }
                }
            });
    }

    /**
     * @param  array{0: string|null, 1: string|null}  $origin
     * @param  array<string, string>  $tables  jenis dokumen => tabel
     */
    private function allocationLabel(object $row, array $origin, array $tables): string {
        $code = function (?string $type, mixed $id) use ($tables): string {
            $table = $type === (new PaymentEntry)->getMorphClass() ? 'payment_entries' : ($tables[$type] ?? null);

            return (string) (($table === null ? null : DB::table($table)->where('id', $id)->value('code')) ?? $id);
        };

        return __('finances/paymentAllocation.reconciliation.allocation', [
            'kind'     => $row->kind,
            'origin'   => $code($origin[0], $origin[1]),
            'document' => $code($row->allocatable_type, $row->allocatable_id),
        ]);
    }

    /**
     * @return array<string, array{count: int, samples: list<string>}> `blocking`, `impossible`, `not_posted`
     */
    private function checkReturns(int $limit): array {
        $result = array_fill_keys(['blocking', 'impossible', 'not_posted'], ['count' => 0, 'samples' => []]);
        foreach ($this->returns->candidates(self::BATCH) as $return) {
            $assessment = $this->allocations->assessReturnCredit($return);
            $bucket     = match (true) {
                $assessment->blocksActivation()                            => 'blocking',
                $assessment->status === ReturnCreditAssessment::IMPOSSIBLE => 'impossible',
                $assessment->reason === 'not_posted'                       => 'not_posted',
                default                                                    => null,
            };
            if ($bucket === null) {
                continue;
            }
            $result[$bucket]['count']++;
            if (\count($result[$bucket]['samples']) < $limit) {
                $result[$bucket]['samples'][] = $this->returns->describe($return, $assessment);
            }
        }

        return $result;
    }

    /**
     * @param  array{type: string, id: string}  $party
     */
    private function partyLabel(array $party): string {
        $class = collect(self::PARTY_TYPES)->first(fn (string $type): bool => (new $type)->getMorphClass() === $party['type']);
        $row   = $class === null ? null : DB::table((new $class)->getTable())->where('id', $party['id'])->first();
        $name  = $row->name ?? $row->code ?? null;

        return class_basename($party['type']) . ' ' . ($name === null ? $party['id'] : "{$name} ({$party['id']})");
    }

    private function differs(BigDecimal $left, BigDecimal $right, int $minorUnit): bool {
        return $left->minus($right)->abs()->isGreaterThanOrEqualTo(BigDecimal::ofUnscaledValue(1, $minorUnit));
    }

    private function minorUnit(?string $currency): int {
        $currency = (string) $currency ?: (string) $this->fx->baseCurrency();

        return $this->minorUnits[$currency] ??= min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($currency === '' ? null : $currency));
    }

    private function amount(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value ?? 0), self::SCALE))->toScale(self::SCALE);
    }
}
