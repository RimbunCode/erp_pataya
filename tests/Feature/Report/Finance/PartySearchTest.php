<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Report\Finance\PartySearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 14 (U-5-37): pencarian pihak di server pada filter buku besar pelanggan dan pemasok.
 */
class PartySearchTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private int $lineNo = 10;

    private const GRANTS = [SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class, GeneralLedger::class];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();
        // Permintaan JSON hanya membawa cookie bahasa bila kredensial diaktifkan.
        $this->withCredentials();
        $this->book(null, $this->receivable, 1, [Customer::class, $this->customerId], '2026-11-01');
        $this->book(null, $this->payable, -1, [Supplier::class, $this->supplierId], '2026-11-01');
    }

    public function test_a_party_beyond_the_first_500_is_found_by_name(): void {
        $this->bulkCustomers(520);

        $listing = $this->search();
        $this->assertCount(PartySearch::LIMIT, $listing['options']);
        $this->assertTrue($listing['truncated']);

        // Dahulu hanya 500 pertama menurut nama yang dapat dipilih; Z0520 berada di luarnya.
        $found = $this->search('Z0520');
        $this->assertSame([['value' => $this->customerIdByName('Z0520'), 'label' => 'Z0520']], $found['options']);
        $this->assertFalse($found['truncated']);
    }

    public function test_a_party_without_an_open_invoice_is_found_and_one_without_ledger_lines_is_not(): void {
        // Hanya baris pembayaran tanpa tagihan: tidak punya piutang terbuka, tetapi ada di buku besar.
        $paid = $this->namedCustomer('Sudah Lunas');
        $this->book(null, $this->receivable, 0.01, [Customer::class, $paid], '2026-11-02');
        $this->namedCustomer('Tanpa Transaksi');

        $this->assertSame([$paid], array_column($this->search('lunas')['options'], 'value'));
        $this->assertSame([], $this->search('Tanpa Transaksi')['options']);
    }

    public function test_the_keyword_is_plain_text_not_a_like_pattern(): void {
        $underscore = $this->namedCustomerWithLine('Toko A_B');
        $this->namedCustomerWithLine('Toko AxB');
        $percent = $this->namedCustomerWithLine('Diskon 50%');
        $this->namedCustomerWithLine('Diskon 500');
        $bang = $this->namedCustomerWithLine('Hore!');
        $this->namedCustomerWithLine('Hore');

        $this->assertSame([$underscore], array_column($this->search('A_B')['options'], 'value'));
        $this->assertSame([$underscore], array_column($this->search('_')['options'], 'value'));
        $this->assertSame([$percent], array_column($this->search('%')['options'], 'value'));
        $this->assertSame([$percent], array_column($this->search('50%')['options'], 'value'));
        $this->assertSame([$bang], array_column($this->search('!')['options'], 'value'));
        $this->assertSame([], $this->search('\\')['options']);

        // Garis miring terbalik tidak dirusak sepanjang jalur HTTP, pola, dan query. Tes ini berjalan di SQLite, yang
        // tidak punya escape bawaan, jadi tidak membuktikan perilaku MySQL; di sana `\` literal dijamin oleh klausa
        // ESCAPE eksplisit (belum teruji di MySQL).
        $backslash = $this->namedCustomerWithLine('Arsip C:\\Data');
        $this->assertSame([$backslash], array_column($this->search('\\')['options'], 'value'));
        $this->assertSame([$backslash], array_column($this->search('C:\\D')['options'], 'value'));
    }

    public function test_the_result_count_is_limited_and_marked_truncated(): void {
        $this->bulkCustomers(PartySearch::LIMIT + 5, 'Cari');

        $result = $this->search('Cari');
        $this->assertCount(PartySearch::LIMIT, $result['options']);
        $this->assertTrue($result['truncated']);
        $this->assertSame('Cari0001', $result['options'][0]['label']);

        // Tepat pada batas: tidak ditandai terpotong; satu lebih: terpotong.
        $this->bulkCustomers(PartySearch::LIMIT, 'Pas');
        $atLimit = $this->search('Pas');
        $this->assertCount(PartySearch::LIMIT, $atLimit['options']);
        $this->assertFalse($atLimit['truncated']);
        $this->bulkCustomers(1, 'Pas99');
        $over = $this->search('Pas');
        $this->assertCount(PartySearch::LIMIT, $over['options']);
        $this->assertTrue($over['truncated']);

        $exact = $this->search('Cari000');
        $this->assertCount(9, $exact['options']);
        $this->assertFalse($exact['truncated']);
    }

    public function test_only_the_id_and_name_leave_the_server_and_the_sides_do_not_mix(): void {
        DB::table('customers')->where('id', $this->customerId)->update(['email' => 'rahasia@example.test', 'phone' => '0812345']);

        $response = $this->actingWithAccess(self::GRANTS)->getJson(route('reports.customerStatement.parties', ['q' => 'Andalas']));
        $response->assertOk()->assertExactJson([
            'options'   => [['value' => $this->customerId, 'label' => 'Andalas']],
            'truncated' => false,
        ]);
        $this->assertStringNotContainsString('rahasia', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->assertSame([], $this->search('Andalas', 'reports.supplierStatement.parties')['options']);
        $this->assertSame([$this->supplierId], array_column($this->search('Bahari', 'reports.supplierStatement.parties')['options'], 'value'));
        $this->assertSame([], $this->search('Bahari')['options']);
    }

    public function test_a_deleted_party_is_not_offered(): void {
        $gone = $this->namedCustomerWithLine('Sudah Dihapus');
        Customer::query()->whereKey($gone)->delete();

        $this->assertSame([], $this->search('Dihapus')['options']);
    }

    public function test_every_denial_is_the_same_403(): void {
        $cases = [
            'tanpa izin laporan'     => [Customer::class, Supplier::class, GeneralLedger::class],
            'izin sisi lain saja'    => [PurchaseInvoice::class, Customer::class, Supplier::class],
            'tanpa izin modul pihak' => [SalesInvoice::class, PurchaseInvoice::class, GeneralLedger::class],
            'laporan hanya-pembuat'  => [SalesInvoice::class => [true], PurchaseInvoice::class => [true], Customer::class, Supplier::class],
            'pihak hanya-pembuat'    => [SalesInvoice::class, PurchaseInvoice::class, Customer::class => [true], Supplier::class => [true]],
        ];

        $messages = [];
        foreach ($cases as $grants) {
            $response = $this->actingWithAccess($grants)->getJson(route('reports.customerStatement.parties', ['q' => 'Andalas']));
            $response->assertForbidden();
            $messages[] = $response->json('message');
        }
        // Isi respons tidak membedakan sebab penolakan.
        $this->assertCount(1, array_unique($messages));

        $this->actingWithAccess([PurchaseInvoice::class, Customer::class, Supplier::class])->getJson(route('reports.supplierStatement.parties', ['q' => 'Bahari']))->assertOk();
        $this->actingWithAccess([SalesInvoice::class, Customer::class, Supplier::class])->getJson(route('reports.supplierStatement.parties', ['q' => 'Bahari']))->assertForbidden();
    }

    public function test_a_guest_gets_the_same_403(): void {
        $this->app['auth']->forgetGuards();

        $this->getJson(route('reports.customerStatement.parties', ['q' => 'Andalas']))->assertForbidden();
    }

    public function test_a_branch_limited_user_only_finds_parties_with_lines_in_that_branch(): void {
        $north = $this->namedCustomer('Pelanggan Utara');
        $south = $this->namedCustomer('Pelanggan Selatan');
        $this->book(null, $this->receivable, 5, [Customer::class, $north], '2026-11-02', $this->north->id);
        $this->book(null, $this->receivable, 5, [Customer::class, $south], '2026-11-02', $this->south->id);

        // Pengguna cabang utara tidak melihat pelanggan selatan, juga bila meminta cabang selatan.
        foreach ([[], ['branch_id' => $this->south->id], ['branch_id' => $this->north->id]] as $query) {
            $result = $this->actingWithAccess(self::GRANTS, $this->north, [$this->north])
                ->getJson(route('reports.customerStatement.parties', ['q' => 'Pelanggan'] + $query))->assertOk()->json();
            $this->assertSame([$north], array_column($result['options'], 'value'));
        }

        // Cabang utama bebas memilih: semua, atau satu cabang.
        $all = $this->actingWithAccess(self::GRANTS)->getJson(route('reports.customerStatement.parties', ['q' => 'Pelanggan']))->json();
        $this->assertEqualsCanonicalizing([$north, $south], array_column($all['options'], 'value'));
        $one = $this->actingWithAccess(self::GRANTS)->getJson(route('reports.customerStatement.parties', ['q' => 'Pelanggan', 'branch_id' => $this->south->id]))->json();
        $this->assertSame([$south], array_column($one['options'], 'value'));

        // Pengguna yang bukan anggota cabang aktif ditolak seperti halamannya.
        $this->actingWithAccess(self::GRANTS, $this->south, [$this->north])
            ->getJson(route('reports.customerStatement.parties', ['q' => 'Pelanggan']))->assertForbidden();
    }

    public function test_invalid_input_is_rejected(): void {
        $this->actingWithAccess(self::GRANTS);

        $this->getJson(route('reports.customerStatement.parties', ['q' => ['a']]))->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson(route('reports.customerStatement.parties', ['q' => str_repeat('a', PartySearch::MAX_KEYWORD_LENGTH + 1)]))->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson(route('reports.customerStatement.parties', ['branch_id' => ['x']]))->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->getJson(route('reports.customerStatement.parties', ['q' => str_repeat('a', PartySearch::MAX_KEYWORD_LENGTH)]))->assertOk();
        // Kata kunci kosong atau spasi saja memberi daftar pertama.
        $this->getJson(route('reports.customerStatement.parties', ['q' => '   ']))->assertOk()->assertJsonPath('options.0.label', 'Andalas');
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_results(): void {
        $this->bulkCustomers(3, 'Kecil');
        $this->bulkCustomers(18, 'Besar');
        $this->actingWithAccess(self::GRANTS)->getJson(route('reports.customerStatement.parties', ['q' => 'Kecil']))->assertOk();

        DB::enableQueryLog();
        $this->getJson(route('reports.customerStatement.parties', ['q' => 'Kecil']))->assertOk();
        $few = \count(DB::getQueryLog());
        DB::flushQueryLog();
        $result = $this->getJson(route('reports.customerStatement.parties', ['q' => 'Besar']))->assertOk()->json();
        $many   = \count(DB::getQueryLog());

        $this->assertCount(18, $result['options']);
        $this->assertSame($few, $many);
    }

    public function test_the_page_field_points_at_the_search_and_keeps_the_selected_party(): void {
        $this->bulkCustomers(520);
        $last = $this->customerIdByName('Z0520');

        $fields = $this->actingWithAccess(self::GRANTS)
            ->reportProps('reports.customerStatement', ['party_id' => $last, 'date_from' => '2026-01-01', 'date_to' => '2026-12-01', 'fiscal_period_id' => '', 'branch_id' => ''])['filterFields'];
        $field = collect($fields)->firstWhere('key', 'party_id');

        $this->assertSame('search', $field['type']);
        $this->assertSame(route('reports.customerStatement.parties'), $field['searchUrl']);
        $this->assertTrue($field['truncated']);
        $this->assertCount(PartySearch::LIMIT + 1, $field['options']);
        $this->assertSame(['value' => $last, 'label' => 'Z0520'], $field['options'][array_key_last($field['options'])]);
    }

    /**
     * @return array{options: list<array{value: string, label: string}>, truncated: bool}
     */
    private function search(?string $keyword = null, string $route = 'reports.customerStatement.parties'): array {
        return $this->actingWithAccess(self::GRANTS)->getJson(route($route, $keyword === null ? [] : ['q' => $keyword]))->assertOk()->json();
    }

    private function namedCustomerWithLine(string $name): string {
        $id = $this->namedCustomer($name);
        $this->book(null, $this->receivable, 1, [Customer::class, $id], '2026-11-02');

        return $id;
    }

    private function customerIdByName(string $name): string {
        return (string) DB::table('customers')->where('name', $name)->value('id');
    }

    /**
     * Pelanggan bernama `{prefix}{0001..}` dengan satu baris buku besar masing-masing (disisipkan langsung agar cepat).
     */
    private function bulkCustomers(int $count, string $prefix = 'Z'): void {
        $line      = (array) DB::table('general_ledgers')->where('partyable_id', $this->customerId)->first();
        $customers = [];
        $lines     = [];
        for ($i = 1; $i <= $count; $i++) {
            $id          = (string) Str::ulid();
            $customers[] = ['id' => $id, 'name' => sprintf('%s%04d', $prefix, $i), 'created_at' => now(), 'updated_at' => now()];
            $lines[]     = [...$line, 'id' => (string) Str::ulid(), 'code' => "{$prefix}{$i}", 'line_no' => ++$this->lineNo, 'partyable_id' => $id];
        }
        foreach (array_chunk($customers, 100) as $batch) {
            DB::table('customers')->insert($batch);
        }
        foreach (array_chunk($lines, 50) as $batch) {
            DB::table('general_ledgers')->insert($batch);
        }
    }
}
