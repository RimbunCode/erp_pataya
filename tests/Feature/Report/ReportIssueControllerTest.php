<?php

namespace Tests\Feature\Report;

use App\Models\Asset\AssetService;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Helpdesk\Ticket;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Report\ReportCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportIssueControllerTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        if (! FormatingSeries::where('model', Ticket::class)->exists()) {
            FormatingSeries::create([
                'model'  => Ticket::class,
                'name'   => 'Ticket',
                'format' => '#@[yy]/@[iiii]',
                'logs'   => ['iy' => []],
            ]);
        }

        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        Notification::fake();

        // Middleware LanguageMiddleware mengalihkan ke /lang bila cookie bahasa belum ada.
        $this->withCookie('lang', 'id');
    }

    /**
     * Pengguna dengan izin `select` pada tiap model (modul sumber laporan).
     *
     * @param  array<class-string, bool>  $grants  model => only_creator
     */
    private function actingWithSelect(array $grants = [StockLedgerEntry::class => false]): static {
        $permissions = [];
        foreach ($grants as $model => $onlyCreator) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => ['select' => true, 'read' => true]]]];
        }

        return $this->actingAs(User::factory()->create())->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0']);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array {
        return array_replace([
            'report'     => 'stock_balance',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'url'        => 'https://erp.test/reports/stock-balance',
        ], $override);
    }

    public function test_pengguna_berizin_dapat_melaporkan_masalah(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'filter'     => ['Gudang' => 'Gudang A'],
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertSessionHas('reportIssueTicket');
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['type' => 'bug_problem', 'priority' => 'high', 'assign_to_type' => 'role']);
    }

    public function test_validasi_menolak_jumlah_baris_tidak_valid(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 'banyak',
            'table_rows' => -1,
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertSessionHasErrors(['kpi_rows', 'table_rows']);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_validasi_menolak_nama_laporan_karangan(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'Laporan Karangan Sendiri',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertSessionHasErrors(['report']);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_validasi_menolak_label_filter_di_luar_daftar(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'filter'     => ['Disetujui oleh' => 'Direktur'],
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertSessionHasErrors(['filter']);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_label_filter_bawaan_yang_mengandung_spasi_tetap_diterima(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'filter'     => ['Tanggal dari' => '2026-01-01', 'Gudang' => 'Gudang A'],
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_validasi_menolak_url_bukan_http(): void {
        $response = $this->actingWithSelect()->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 7,
            'table_rows' => 5,
            'url'        => 'javascript:alert(1)',
        ]);

        $response->assertSessionHasErrors(['url']);
        $this->assertDatabaseCount('tickets', 0);
    }

    /**
     * @return array<string, array{0: array<class-string, bool>, 1: string}>
     */
    public static function insufficientGrants(): array {
        return [
            'tanpa izin'                      => [[], 'stock_balance'],
            'izin modul lain'                 => [[AssetService::class => false], 'stock_balance'],
            'hanya pembuat'                   => [[StockLedgerEntry::class => true], 'stock_balance'],
            'laporan keuangan, hanya Journal' => [[Journal::class => false], 'general_ledger'],
            'laporan keuangan, hanya pembuat' => [[GeneralLedger::class => true], 'trial_balance'],
        ];
    }

    /**
     * @param  array<class-string, bool>  $grants
     */
    #[DataProvider('insufficientGrants')]
    public function test_melaporkan_masalah_mensyaratkan_izin_baca_laporannya(array $grants, string $report): void {
        $this->actingWithSelect($grants)->post(route('reports.issues.store'), $this->payload(['report' => $report]))->assertForbidden();

        $this->assertDatabaseCount('tickets', 0);
        Notification::assertNothingSent();
    }

    public function test_setiap_laporan_katalog_dapat_dilaporkan_dengan_izin_modul_sumbernya(): void {
        $definitions = app(ReportCatalog::class)->all();

        foreach ($definitions as $key => $definition) {
            $this->actingWithSelect([$definition->permissionModel => false])
                ->post(route('reports.issues.store'), $this->payload(['report' => $key]))
                ->assertSessionHas('reportIssueTicket');
        }

        $this->assertDatabaseCount('tickets', \count($definitions));
    }

    public function test_judul_ticket_diambil_dari_katalog(): void {
        $this->actingWithSelect()->post(route('reports.issues.store'), $this->payload());

        $title = app(ReportCatalog::class)->find('stock_balance')->title;
        $this->assertSame(__('report.issue.subject', ['report' => $title]), DB::table('tickets')->value('subject'));
    }

    public function test_judul_laporan_tidak_diterima_sebagai_pengenal(): void {
        $this->actingWithSelect()->post(route('reports.issues.store'), $this->payload(['report' => 'Stok Persediaan']))
            ->assertSessionHasErrors('report');

        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_tamu_tidak_bisa_melaporkan_masalah(): void {
        $response = $this->post(route('reports.issues.store'), [
            'report'     => 'stock_balance',
            'kpi_rows'   => 1,
            'table_rows' => 0,
            'url'        => 'https://erp.test/reports/stock-balance',
        ]);

        $response->assertRedirect(route('login'));
        $this->assertDatabaseCount('tickets', 0);
    }
}
