<?php

namespace Tests\Support;

use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Bagan akun bertingkat, cabang, izin sesi, dan unduhan untuk test Neraca Saldo dan Buku Besar (Finance Fase 5,
 * Task 4). Dipakai bersama `BuildsFinanceFixtures`.
 */
trait BuildsLedgerReports {
    /** @var array<string, Account> nomor akun => akun */
    protected array $coa = [];

    protected Branch $north;
    protected Branch $south;

    /**
     * Fixture, cabang, tahun fiskal 2026, dan bahasa; tanpa bagan akun.
     *
     * @param  list<class-string>  $models  model tambahan untuk `setUpFinanceFixtures()`
     */
    protected function setUpReportContext(array $models = []): void {
        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class, ...$models]);
        DB::table('branches')->where('id', $this->branch->id)->update(['is_main_branch' => true]);
        $this->north = Branch::create(['name' => 'Utara', 'code' => 'UT']);
        $this->south = Branch::create(['name' => 'Selatan', 'code' => 'SL']);
        $this->user->branches()->sync([$this->branch->id]);
        app(FiscalPeriodService::class)->generateYear(2026);

        // Middleware LanguageMiddleware mengalihkan ke /lang bila cookie bahasa belum ada.
        $this->withCookie('lang', 'id');
        app()->setLocale('id');
    }

    protected function setUpLedgerReports(): void {
        $this->setUpReportContext();

        $this->account('1000', 'Aset', null, 'asset', 'debit');
        $this->account('1100', 'Kas', '1000', 'asset', 'debit');
        $this->account('1250', 'Aset Tetap', '1000', 'asset', 'debit');
        $this->account('1251.1', 'Peralatan', '1250', 'asset', 'debit');
        // Akun kontra: saldo normal kredit di bawah induk debit.
        $this->account('1259', 'Akumulasi Penyusutan', '1250', 'asset', 'credit');
        $this->account('4000', 'Pendapatan', null, 'income', 'credit');
        $this->account('4100', 'Penjualan', '4000', 'income', 'credit');
        $this->account('5100', 'Beban', null, 'expense', 'debit');
    }

    protected function account(string $number, string $name, ?string $parent, string $rootType, string $balanceType): Account {
        return $this->coa[$number] = Account::create([
            'account_name'   => $name,
            'account_number' => $number,
            'root_type'      => $rootType,
            'report_type'    => \in_array($rootType, ['asset', 'liability', 'equity'], true) ? 'balance_sheet' : 'profit_and_loss',
            'balance_type'   => $balanceType,
            'parent_id'      => $parent === null ? null : $this->coa[$parent]->id,
        ]);
    }

    protected function postEntry(
        string $debit,
        string $credit,
        float|string $amount,
        string $date,
        ?string $branchId = null,
        ?string $description = null,
        ?Model $party = null,
        ?Model $source = null,
    ): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->coa[$debit]->id, debit: $amount, party: $party),
                new JournalLineDraft($this->coa[$credit]->id, credit: $amount),
            ],
            source: $source,
            branchId: $branchId ?? $this->branch->id,
            description: $description,
        ));
    }

    /**
     * Sesi dengan izin `select`/`read` pada tiap model, cabang aktif, dan keanggotaan cabang pengguna.
     *
     * @param  array<int|string, mixed>  $grants  daftar model, atau model => daftar `only_creator` per entri
     * @param  list<Branch>|null  $branches  null = anggota cabang utama
     */
    protected function actingWithAccess(array $grants = [GeneralLedger::class], ?Branch $current = null, ?array $branches = null): static {
        $permissions = [];
        foreach ($grants as $key => $value) {
            [$model, $creatorOnly] = \is_int($key) ? [$value, [false]] : [$key, $value];
            $permissions[$model]   = [0 => array_map(fn (bool $only) => [
                'model'        => $model,
                'level'        => 0,
                'only_creator' => $only,
                'permissions'  => ['select' => true, 'read' => true],
            ], $creatorOnly)];
        }

        $this->user->branches()->sync(array_map(fn (Branch $branch) => $branch->id, $branches ?? [$this->branch]));
        BranchScopeCache::forget();
        DataTableScope::forgetBranchMainStatusCache();

        return $this->actingAs($this->user->fresh())->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $current?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed> props halaman
     */
    protected function reportProps(string $route, array $query = []): array {
        $response = $this->get(route($route, $query));
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function downloadCsv(string $report, array $query = []): string {
        $response = $this->get(route('reports.export', ['report' => $report, 'format' => 'csv'] + $query));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', (string) $response->headers->get('Content-Disposition'));
        $path    = $response->baseResponse->getFile()->getPathname();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    /**
     * @return list<list<string>> baris CSV
     */
    protected function csvRows(string $content): array {
        return array_map(fn (string $line) => str_getcsv($line, escape: '\\'), explode("\n", trim($content)));
    }
}
