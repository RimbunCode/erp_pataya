<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Report\Finance\AgingBuilder;
use App\Services\Report\Finance\AgingReport;
use App\Services\Report\Finance\PartySide;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 7 (putaran perbaikan 5): umur dihitung per kelompok pihak. Hasilnya sama dengan hitungan per pihak
 * dan jumlah query tidak tumbuh bersama jumlah pihak.
 */
class AgingGroupingTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [GeneralLedger::class, SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class];
    private const DATES  = ['2026-12-01', '2026-11-24', '2026-11-09', '2026-10-01'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();
    }

    public function test_open_items_of_a_group_equal_the_open_items_of_each_party(): void {
        $this->mixedData();
        $ledger = app(PartyLedgerService::class);
        $seen   = 0;

        foreach (PartySide::cases() as $side) {
            $morph = $side->morphClass();
            $ids   = $this->partyIds($side);

            foreach (self::DATES as $asOf) {
                $group = $ledger->openItemsByParty($morph, $ids, $asOf);

                foreach ($ids as $id) {
                    $single = $ledger->openItems(['type' => $morph, 'id' => $id], $asOf);
                    $this->assertSame($single, $group[$id] ?? [], "{$side->value} {$asOf} {$id}");
                    $seen += \count($single);
                }
                $this->assertSame([], array_diff(array_keys($group), $ids));
            }
        }
        $this->assertGreaterThan(20, $seen);
        $this->assertSame([], $ledger->openItemsByParty(Customer::class, [], '2026-12-01'));
    }

    public function test_a_shared_document_keeps_the_balance_and_allocations_of_each_party(): void {
        $other   = $this->namedCustomer('Bintang');
        $invoice = $this->invoice(300, '2026-10-05');
        $this->book($invoice, $this->receivable, 55, [Customer::class, $other], '2026-10-06');
        $this->receive($invoice, 100, '2026-11-10');

        $group = app(PartyLedgerService::class)->openItemsByParty(Customer::class, [$this->customerId, $other], '2026-12-01');

        // Pembayaran hanya tercatat pada sub-ledger pemilik faktur (K-3).
        $this->assertSame(['100.0000', '200.0000'], [$group[$this->customerId][0]['allocated'], $group[$this->customerId][0]['outstanding_base']]);
        $this->assertSame(['0.0000', '55.0000'], [$group[$other][0]['allocated'], $group[$other][0]['outstanding_base']]);
        // Termin dokumen yang tampil pada dua pihak tidak terbaca dua kali.
        $this->assertSame('255.0000', $this->aging()['totals']['total']);
    }

    public function test_the_aging_of_a_group_equals_the_aging_of_each_party_for_every_date_and_branch(): void {
        $this->mixedData();
        $builder = app(AgingBuilder::class);
        $buckets = app(AgingReport::class)->buckets();
        $present = fn (array $party): array => [
            $party['partyId'],
            $party['base']->toArray(),
            array_map(fn (array $amounts): array => [$amounts['original']->toArray(), $amounts['base']->toArray()], $party['currencies']),
        ];
        $seen = 0;

        foreach (PartySide::cases() as $side) {
            $ids = $this->partyIds($side);
            foreach (self::DATES as $asOf) {
                foreach ([null, $this->branch->id, $this->north->id, $this->south->id] as $branch) {
                    $run      = fn (array $parties): array => array_map($present, iterator_to_array($builder->parties(app(PartyLedgerService::class), $side, $parties, $asOf, $branch, $buckets, 'IDR'), false));
                    $expected = array_merge([], ...array_map(fn (string $id): array => $run([$id]), $ids));

                    $this->assertSame($expected, $run($ids), "{$side->value} {$asOf} {$branch}");
                    $seen += \count($expected);
                }
            }
        }
        $this->assertGreaterThan(20, $seen);
    }

    /**
     * Task 9.1: laporan umur membaca seluruh daftar pihak dalam satu potongan besar (bukan 500 per query). Acuannya mandiri:
     * query `DISTINCT` langsung atas tabel (baris `general_ledgers` aktif pada akun kontrol sampai akhir 1 Desember), bukan
     * keluaran `partiesWithEntries` pada ukuran potongan lain. Setiap ukuran potongan harus menghasilkan himpunan itu, urut
     * dan tanpa pihak ganda (batas potongan jatuh di tengah daftar pada ukuran 1, 2, dan 3).
     */
    public function test_the_party_list_equals_an_independent_distinct_query_for_any_chunk_size(): void {
        $this->mixedData();
        $ledger  = app(PartyLedgerService::class);
        $control = app(ControlAccountSet::class)->ids();
        $total   = 0;

        foreach (PartySide::cases() as $side) {
            $expected = DB::table('general_ledgers as gl')
                ->join('journals as j', 'j.id', '=', 'gl.journal_id')
                ->whereNull('gl.deleted_at')
                ->whereIn('j.status', ['posted', 'reversed'])
                ->whereIn('gl.account_id', $control)
                ->where('gl.partyable_type', $side->morphClass())
                ->whereNotNull('gl.partyable_id')
                ->where('gl.transaction_date', '<', '2026-12-02')
                ->distinct()
                ->pluck('gl.partyable_id')
                ->map(fn ($id): string => (string) $id)
                ->all();
            sort($expected, SORT_STRING);

            $this->assertNotEmpty($expected, $side->value);
            $total += \count($expected);
            foreach ([1, 2, 3, 500, 5000] as $chunk) {
                $found = [];
                foreach ($ledger->partiesWithEntries('2026-12-01', $chunk, $side->morphClass()) as $party) {
                    $found[] = $party['id'];
                }
                $this->assertSame($expected, $found, "{$side->value} potongan {$chunk}");
            }
        }
        $this->assertGreaterThan(2, $total, 'Data uji memuat lebih dari dua pihak, sehingga batas potongan 1 dan 2 jatuh di tengah daftar.');
    }

    /**
     * Angka tetap, dihitung tangan dari data `mixedData()` (bukan dari keluaran kode): sisi piutang dan utang, tanggal
     * lampau, valas, uang muka, retur, dokumen yang dibayar lintas cabang, dan dokumen yang tampil pada dua pihak.
     */
    public function test_open_items_have_hand_computed_amounts(): void {
        $this->mixedData();
        $ledger = app(PartyLedgerService::class);
        $items  = function (string $side, string $name, string $asOf) use ($ledger): array {
            $party = PartySide::from($side);
            $id    = DB::table($party === PartySide::Receivable ? 'customers' : 'suppliers')->where('name', $name)->value('id');

            return array_map(
                fn (array $item): array => [$item['kind'], $item['date'], $item['amount'], $item['allocated'], $item['outstanding'], $item['outstanding_base']],
                $ledger->openItems(['type' => $party->morphClass(), 'id' => $id], $asOf),
            );
        };

        // Andalas pada 1 Desember: faktur 900 yang dibayar 400, faktur valas 100 (kurs 15.000), faktur yang dipakai bersama,
        // retur 80 sebagai kredit (basis bertanda negatif), dan uang muka 150.
        $this->assertSame([
            ['invoice', '2026-08-01', '900.0000', '400.0000', '500.0000', '500.0000'],
            ['invoice', '2026-09-01', '100.0000', '0.0000', '100.0000', '1500000.0000'],
            ['invoice', '2026-10-05', '300.0000', '0.0000', '300.0000', '300.0000'],
            ['credit', '2026-11-12', '80.0000', '0.0000', '80.0000', '-80.0000'],
            ['advance', '2026-11-20', '150.0000', '0.0000', '150.0000', '-150.0000'],
        ], $items('receivable', 'Andalas', '2026-12-01'));
        // Sebelum pembayaran 10 November, retur, dan uang muka: faktur pertama masih utuh.
        $this->assertSame([
            ['invoice', '2026-08-01', '900.0000', '0.0000', '900.0000', '900.0000'],
            ['invoice', '2026-09-01', '100.0000', '0.0000', '100.0000', '1500000.0000'],
            ['invoice', '2026-10-05', '300.0000', '0.0000', '300.0000', '300.0000'],
        ], $items('receivable', 'Andalas', '2026-11-09'));
        // Bintang: pembayaran 250 pada 5 November, dibatalkan 25 November; sisa faktur bersama hanya 55 di sub-ledgernya.
        $this->assertSame([
            ['invoice', '2026-09-01', '2000.0000', '0.0000', '2000.0000', '2000.0000'],
            ['invoice', '2026-09-11', '600.0000', '250.0000', '350.0000', '350.0000'],
            ['invoice', '2026-10-05', '300.0000', '0.0000', '300.0000', '55.0000'],
        ], $items('receivable', 'Bintang', '2026-11-09'));
        $this->assertSame([
            ['invoice', '2026-09-01', '2000.0000', '0.0000', '2000.0000', '2000.0000'],
            ['invoice', '2026-09-11', '600.0000', '0.0000', '600.0000', '600.0000'],
        ], $items('receivable', 'Bintang', '2026-10-01'));
        // Cakra: pembayaran 30 dari cabang lain tetap mengurangi faktur Utara.
        $this->assertSame([
            ['invoice', '2026-09-01', '100.0000', '30.0000', '70.0000', '70.0000'],
            ['invoice', '2026-09-02', '200.0000', '0.0000', '200.0000', '200.0000'],
            ['invoice', '2026-09-03', '400.0000', '0.0000', '400.0000', '400.0000'],
        ], $items('receivable', 'Cakra', '2026-12-01'));
        // Delta hanya punya jurnal manual berpihak, bukan open item.
        $this->assertSame([], $items('receivable', 'Delta', '2026-12-01'));
        // Utang bertanda negatif seperti saldo buku besar: tagihan 700 dibayar 350, dan tagihan 90 tanpa pembayaran.
        $this->assertSame([
            ['invoice', '2026-09-01', '700.0000', '350.0000', '350.0000', '-350.0000'],
            ['invoice', '2026-09-02', '90.0000', '0.0000', '90.0000', '-90.0000'],
        ], $items('payable', 'Bahari', '2026-12-01'));
    }

    public function test_the_aging_has_hand_computed_amounts(): void {
        $this->mixedData();
        $builder = app(AgingBuilder::class);
        $buckets = app(AgingReport::class)->buckets();
        $aging   = function (PartySide $side, string $name, string $asOf, ?string $branch = null) use ($builder, $buckets): ?array {
            $id = DB::table($side === PartySide::Receivable ? 'customers' : 'suppliers')->where('name', $name)->value('id');
            foreach ($builder->parties(app(PartyLedgerService::class), $side, [$id], $asOf, $branch, $buckets, 'IDR') as $party) {
                return [
                    $party['base']->toArray(),
                    array_map(fn (array $amounts): array => [$amounts['original']->toArray(), $amounts['base']->toArray()], $party['currencies']),
                ];
            }

            return null;
        };
        $row = fn (string $notDue, string $one, string $two, string $three, string $over, string $advance, string $credit, string $total): array => [
            'not_due' => $notDue, 'bucket_1' => $one, 'bucket_2' => $two, 'bucket_3' => $three, 'bucket_over' => $over, 'advance' => $advance, 'credit' => $credit, 'revaluation' => '0.0000', 'total' => $total,
        ];

        // Andalas, 1 Desember: faktur 900 (sisa 200 jatuh tempo 20 Oktober, 300 jatuh tempo 15 Desember), faktur valas
        // (40 USD jatuh tempo 1 Oktober dan 60 USD 20 Desember, kurs 15.000), faktur bersama 300 (jatuh tempo 30 Oktober),
        // uang muka 150, kredit retur 80.
        $this->assertSame([
            $row('900300.0000', '0.0000', '500.0000', '600000.0000', '0.0000', '150.0000', '80.0000', '1500570.0000'),
            ['USD' => [
                $row('60.0000', '0.0000', '0.0000', '40.0000', '0.0000', '0.0000', '0.0000', '100.0000'),
                $row('900000.0000', '0.0000', '0.0000', '600000.0000', '0.0000', '0.0000', '0.0000', '1500000.0000'),
            ]],
        ], $aging(PartySide::Receivable, 'Andalas', '2026-12-01'));
        // 9 November: belum ada pembayaran; ketiga termin faktur pertama utuh (91, 20, dan belum hari jatuh tempo).
        $this->assertSame([
            $row('900300.0000', '600.0000', '600000.0000', '0.0000', '300.0000', '0.0000', '0.0000', '1501200.0000'),
            ['USD' => [
                $row('60.0000', '0.0000', '40.0000', '0.0000', '0.0000', '0.0000', '0.0000', '100.0000'),
                $row('900000.0000', '0.0000', '600000.0000', '0.0000', '0.0000', '0.0000', '0.0000', '1500000.0000'),
            ]],
        ], $aging(PartySide::Receivable, 'Andalas', '2026-11-09'));
        // Cabang: faktur Utara 100 dikurangi pembayaran 30 dari Selatan (jatuh tempo pada tanggal faktur, 91 hari); faktur
        // Selatan 200 (90 hari) tidak ikut Utara; faktur tanpa cabang 400 (89 hari) hanya ikut laporan semua cabang.
        $this->assertSame([$row('0.0000', '0.0000', '0.0000', '0.0000', '70.0000', '0.0000', '0.0000', '70.0000'), []], $aging(PartySide::Receivable, 'Cakra', '2026-12-01', $this->north->id));
        $this->assertSame([$row('0.0000', '0.0000', '0.0000', '200.0000', '0.0000', '0.0000', '0.0000', '200.0000'), []], $aging(PartySide::Receivable, 'Cakra', '2026-12-01', $this->south->id));
        $this->assertSame([$row('0.0000', '0.0000', '0.0000', '600.0000', '70.0000', '0.0000', '0.0000', '670.0000'), []], $aging(PartySide::Receivable, 'Cakra', '2026-12-01'));
        // Utang: tagihan 700 dibayar 350 (sisa pada termin 30 Desember), tagihan 90 tanpa termin (90 hari) di Utara.
        $this->assertSame([$row('350.0000', '0.0000', '0.0000', '90.0000', '0.0000', '0.0000', '0.0000', '440.0000'), []], $aging(PartySide::Payable, 'Bahari', '2026-12-01'));
        $this->assertSame([$row('0.0000', '0.0000', '0.0000', '90.0000', '0.0000', '0.0000', '0.0000', '90.0000'), []], $aging(PartySide::Payable, 'Bahari', '2026-12-01', $this->north->id));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_parties(): void {
        $this->parties(1, 3);
        [$few, $fewBranch] = $this->queryCounts(3);

        $this->parties(4, 40);
        [$more, $moreBranch] = $this->queryCounts(40);

        $this->assertSame($few, $more);
        $this->assertSame($fewBranch, $moreBranch);

        // Kelompok kedua menambah sejumlah query tetap, bukan sebanyak pihaknya.
        $size = AgingBuilder::GROUP + 20;
        $this->parties(41, $size);
        [$twoGroups] = $this->queryCounts($size);

        $this->assertGreaterThan($few, $twoGroups);
        $this->assertLessThanOrEqual($few + 15, $twoGroups);
    }

    /**
     * @return array{0: int, 1: int} jumlah query halaman umur semua cabang dan per cabang
     */
    private function queryCounts(int $parties): array {
        $counts = [];
        foreach (['', (string) $this->branch->id] as $branch) {
            // Pemanasan: isi cache setting dan sejenisnya.
            $this->aging(['branch_id' => $branch]);
            $this->actingWithAccess(self::GRANTS);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $props    = $this->reportProps('reports.receivableAging', ['as_of' => '', 'fiscal_period_id' => '', 'branch_id' => $branch]);
            $counts[] = \count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertSame($parties, $props['total']);
            // Tiap pihak: faktur 100 dikurangi uang muka 30.
            $this->assertSame(number_format($parties * 70, 4, '.', ''), $props['totals']['total']);
        }

        return $counts;
    }

    /** Pihak ke-`$from` sampai ke-`$to`, masing-masing dengan faktur bertermin dan uang muka. */
    private function parties(int $from, int $to): void {
        for ($i = $from; $i <= $to; $i++) {
            $id = $this->namedCustomer(sprintf('P%04d', $i));
            $this->invoice(100, '2026-09-01', [['2026-10-01', 50], ['2026-12-20', 50]], customerId: $id);
            $template = $this->makeUnpaidSalesInvoice(1);
            $payment  = $this->makePaymentEntry($template, 30, $this->receivable, $this->cash, [
                'partyable_id' => $id, 'paymentable_type' => null, 'paymentable_id' => null,
                'date'         => CarbonImmutable::parse('2026-11-10 08:00:00', 'UTC'), 'branch_id' => $this->branch->id,
            ]);
            $this->book($payment, $this->receivable, -30, [Customer::class, $id], '2026-11-10');
        }
    }

    /** Faktur bertermin, valas, retur, uang muka, cabang, pembayaran lintas cabang, pembatalan alokasi, dan utang. */
    private function mixedData(): void {
        $second = $this->namedCustomer('Bintang');
        $third  = $this->namedCustomer('Cakra');

        $first = $this->invoice(900, '2026-08-01', [['2026-08-10', 300], ['2026-10-20', 300], ['2026-12-15', 300]]);
        $this->receive($first, 400, '2026-11-10');
        $this->invoice(100, '2026-09-01', [['2026-10-01', 40], ['2026-12-20', 60]], ['currency_code' => 'USD', 'exchange_rate' => 15000], baseAmount: 1500000);
        $this->invoice(80, '2026-11-12', returnAgainst: $first);
        $this->advance(150, '2026-11-20');

        $this->invoice(2000, '2026-09-01', customerId: $second);
        $shared = $this->invoice(300, '2026-10-05', [['2026-10-30', 300]]);
        $this->book($shared, $this->receivable, 55, [Customer::class, $second], '2026-10-06');
        $partial = $this->invoice(600, '2026-09-11', [['2026-10-11', 200], ['2026-12-11', 400]], customerId: $second);
        $payment = $this->receive($partial, 250, '2026-11-05');
        app(PaymentAllocationService::class)->reverse($payment->fresh(), CarbonImmutable::parse('2026-11-25', 'UTC'));

        $north = $this->invoice(100, '2026-09-01', extra: ['branch_id' => $this->north->id], customerId: $third);
        $this->invoice(200, '2026-09-02', extra: ['branch_id' => $this->south->id], customerId: $third);
        $this->invoice(400, '2026-09-03', extra: ['branch_id' => null], customerId: $third);
        $this->receive($north, 30, '2026-11-10', $this->south->id);
        // Pihak dengan baris buku besar tetapi tanpa open item.
        $this->book(null, $this->receivable, 50, [Customer::class, $this->namedCustomer('Delta')], '2026-09-02');

        $bill = $this->bill(700, '2026-09-01', [['2026-11-15', 300], ['2026-12-30', 400]]);
        $paid = $this->makePaymentEntry($bill, 350, $this->cash, $this->payable, [
            'partyable_id' => $this->supplierId, 'date' => CarbonImmutable::parse('2026-11-20 08:00:00', 'UTC'), 'branch_id' => $this->branch->id,
        ]);
        app(PaymentEntryService::class)->onApproved($paid->fresh());
        $this->bill(90, '2026-09-02', extra: ['branch_id' => $this->north->id]);
    }

    /**
     * @return list<string>
     */
    private function partyIds(PartySide $side): array {
        $ids = [];
        foreach (app(PartyLedgerService::class)->partiesWithEntries('2026-12-01', type: $side->morphClass()) as $party) {
            $ids[] = $party['id'];
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function aging(array $query = []): array {
        // Filter tersimpan di sesi: setiap pemanggilan menyatakan seluruhnya.
        $query += ['as_of' => '', 'fiscal_period_id' => '', 'branch_id' => ''];

        return $this->actingWithAccess(self::GRANTS)->reportProps('reports.receivableAging', $query);
    }
}
