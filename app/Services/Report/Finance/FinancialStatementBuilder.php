<?php

namespace App\Services\Report\Finance;

use App\Enums\AccountRole;
use App\Enums\CashFlowCategory;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Settlement\ControlAccountSet;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Merakit laporan hierarkis dari pohon akun dan saldo `BalanceReader` (Finance Fase 5): Neraca Saldo (Task 4.1), Laba
 * Rugi (Task 5.1), Neraca (Task 5.2), dan Arus Kas (Task 6.2). Laba Rugi dan Neraca memotong pohon per bagian lewat
 * `SectionTree`; Arus Kas menempatkan akun per aktivitas menurut kategorinya.
 *
 * Pada Neraca Saldo, rollup menjumlahkan saldo mentah (debit - kredit) akun itu sendiri dan seluruh turunannya, baru
 * kemudian disajikan menurut `balance_type` tiap baris; dengan begitu anak yang saldo normalnya berbeda dari induknya
 * (mis. akun kontra) otomatis mengurangi induk. Pohon disusun dari `parent_id`; `lft`/`rgt` diturunkan darinya dan
 * hanya diperiksa kesesuaiannya. Akun yang sudah dihapus (soft delete) ikut selama dirinya atau turunannya punya nilai,
 * karena baris jurnalnya masih ada di buku besar.
 */
final class FinancialStatementBuilder {
    private const AMOUNTS = ['opening', 'debit', 'credit', 'closing', 'entry_debit', 'entry_credit'];

    /**
     * @param  array<string, array<string, string>>  $balances  keluaran `BalanceReader::trialBalance`
     */
    public function trialBalance(array $balances, bool $onlyActive = false): TrialBalanceStatement {
        $accounts = DB::table('accounts')
            ->orderBy('lft')
            ->orderBy('account_number')
            ->get(['id', 'parent_id', 'lft', 'rgt', 'account_number', 'account_name', 'balance_type', 'deleted_at'])
            ->keyBy('id')
            ->all();

        // Kolom jurnal penutup tahun buku (D-4) hanya ikut bila ada jurnal penutup yang dipisah dari mutasi pada rentang ini.
        $withEntries = $this->hasClosingEntries($balances);

        $children = [];
        $rootIds  = [];
        foreach ($accounts as $id => $account) {
            if ($account->parent_id !== null && $account->parent_id !== $account->id && isset($accounts[$account->parent_id])) {
                $children[$account->parent_id][] = $id;
            } else {
                $rootIds[] = $id;
            }
        }

        $visited = [];
        $roots   = [];
        $build   = function (string $id, ?string $parentId, int $level) use (&$build, &$visited, $accounts, $children, $balances, $onlyActive, $withEntries): ?array {
            $visited[$id] = true;
            $account      = $accounts[$id];
            $own          = $balances[$id] ?? null;
            $raw          = [
                'opening' => AccountBalanceBucket::amount($own['opening_balance'] ?? null),
                'debit'   => AccountBalanceBucket::amount($own['debit'] ?? null),
                'credit'  => AccountBalanceBucket::amount($own['credit'] ?? null),
                'closing' => AccountBalanceBucket::amount($own['closing_balance'] ?? null),
                // Jurnal penutup tahun buku dipisah dari mutasi (D-4): saldo akhir = awal + mutasi + penutup.
                'entry_debit'  => AccountBalanceBucket::amount($own['closing_entry_debit'] ?? null),
                'entry_credit' => AccountBalanceBucket::amount($own['closing_entry_credit'] ?? null),
            ];
            $ownRaw = $raw;
            $active = $own !== null;
            $nodes  = [];

            foreach ($children[$id] ?? [] as $childId) {
                if (isset($visited[$childId])) {
                    continue;
                }
                $child = $build($childId, $id, $level + 1);
                if ($child === null) {
                    continue;
                }
                foreach (self::AMOUNTS as $key) {
                    $raw[$key] = $raw[$key]->plus($child['raw'][$key]);
                }
                $active  = $active || $child['active'];
                $nodes[] = $child['node'];
            }

            $keep = $active || (! $onlyActive && ($account->deleted_at === null || $nodes !== []));
            if (! $keep) {
                return null;
            }

            return [
                'raw'    => $raw,
                'active' => $active,
                'node'   => new StatementNode(
                    accountId: $id,
                    parentId: $parentId,
                    code: (string) $account->account_number,
                    label: (string) $account->account_name,
                    level: $level,
                    balanceType: AccountBalanceBucket::isCreditNormal($account->balance_type) ? AccountBalanceSign::CREDIT : AccountBalanceSign::DEBIT,
                    amounts: $this->present($raw, $account->balance_type, $withEntries),
                    children: $nodes,
                    ownAmounts: $nodes !== [] && $this->hasValue($ownRaw) ? $this->present($ownRaw, $account->balance_type, $withEntries) : null,
                ),
            ];
        };

        // Akar dulu; akun yang tidak tercapai (rantai induk melingkar) tetap dimunculkan sebagai akar.
        foreach ([...$rootIds, ...array_keys($accounts)] as $id) {
            if (isset($visited[$id])) {
                continue;
            }
            $root = $build((string) $id, null, 0);
            if ($root !== null) {
                $roots[] = $root['node'];
            }
        }

        return new TrialBalanceStatement(
            roots: $roots,
            totals: $this->totals($balances, $withEntries),
            accountsWithoutBalanceType: $this->withoutBalanceType($accounts, $balances),
            treeInconsistent: $this->treeInconsistent($accounts),
        );
    }

    /**
     * Laba Rugi (Task 5.1, Requirement 4): mutasi akun `profit_and_loss` dalam rentang, per bagian, dengan Laba Kotor
     * dan Laba Bersih. Seluruh jumlah dihitung dari saldo mentah (debit - kredit), baru disajikan menurut sisi bagiannya;
     * karena itu akun HPP bersaldo normal kredit tetap mengurangi laba.
     *
     * @param  list<array<string, array<string, string>>>  $columns  keluaran `BalanceReader::trialBalance` untuk rentang
     *                                                               laporan, lalu rentang pembanding bila ada
     */
    public function incomeStatement(array $columns, bool $onlyActive = false): FinancialStatement {
        $accounts = $this->statementAccounts();
        $sections = array_map(fn (stdClass $account) => StatementSection::profitAndLoss($account->report_type, $account->root_type, $account->account_type), $accounts);
        // Akun selisih kurs belum terealisasi (peran `unrealized_fx_gain`/`unrealized_fx_loss` pada profil mana pun) tampil
        // pada bagian tersendiri (Finance Fase 6, Requirement 5.1), terpisah dari selisih kurs terealisasi.
        $unrealized = array_flip(app(ControlAccountSet::class)->profileAccountIdsFor(AccountRole::UnrealizedFxGain, AccountRole::UnrealizedFxLoss));
        foreach ($sections as $id => $section) {
            if ($section !== null && isset($unrealized[$id])) {
                $sections[$id] = StatementSection::UNREALIZED_FX;
            }
        }

        // Bernilai = punya mutasi pada salah satu kolom.
        $moved = [];
        foreach ($columns as $column => $balances) {
            foreach ($balances as $id => $balance) {
                $debit  = AccountBalanceBucket::amount($balance['debit']);
                $credit = AccountBalanceBucket::amount($balance['credit']);
                if ($debit->isZero() && $credit->isZero()) {
                    continue;
                }
                $moved[$id] ??= $this->zeros(\count($columns));
                $moved[$id][$column] = $debit->minus($credit);
            }
        }

        $values = array_filter($moved, fn (string $id) => ($sections[$id] ?? null) !== null, ARRAY_FILTER_USE_KEY);
        $tree   = new SectionTree($accounts, $sections, $values, $onlyActive, \count($columns));
        $raw    = $this->sectionSums($sections, $values, [StatementSection::REVENUE, StatementSection::COGS, StatementSection::EXPENSE, StatementSection::PL_UNCLASSIFIED, StatementSection::UNREALIZED_FX], \count($columns));

        $totals = [
            'revenue'       => $this->presentColumns($raw[StatementSection::REVENUE], StatementSection::REVENUE),
            'cogs'          => $this->presentColumns($raw[StatementSection::COGS], StatementSection::COGS),
            'expense'       => $this->presentColumns($raw[StatementSection::EXPENSE], StatementSection::EXPENSE),
            'unclassified'  => $this->presentColumns($raw[StatementSection::PL_UNCLASSIFIED], StatementSection::PL_UNCLASSIFIED),
            'unrealized_fx' => $this->presentColumns($raw[StatementSection::UNREALIZED_FX], StatementSection::UNREALIZED_FX),
        ];
        $totals['gross_profit'] = $this->combine($totals['revenue'], $totals['cogs'], subtract: true);
        $totals['net_profit']   = $this->combine($this->combine($this->combine($totals['gross_profit'], $totals['expense'], subtract: true), $totals['unclassified']), $totals['unrealized_fx']);

        $lines = [];
        $this->appendSection($lines, $tree, StatementSection::REVENUE, $totals['revenue']);
        $this->appendSection($lines, $tree, StatementSection::COGS, $totals['cogs']);
        $lines[] = $this->resultLine('gross_profit', $totals['gross_profit']);
        $this->appendSection($lines, $tree, StatementSection::EXPENSE, $totals['expense']);
        if ($tree->section(StatementSection::PL_UNCLASSIFIED) !== []) {
            $this->appendSection($lines, $tree, StatementSection::PL_UNCLASSIFIED, $totals['unclassified']);
        }
        if ($tree->section(StatementSection::UNREALIZED_FX) !== []) {
            $this->appendSection($lines, $tree, StatementSection::UNREALIZED_FX, $totals['unrealized_fx']);
        }
        $lines[] = $this->resultLine('net_profit', $totals['net_profit']);

        // Akun laba rugi yang bermutasi, ditambah akun pendapatan/beban yang tercatat di luar Laba Rugi.
        $relevant = array_filter($moved, fn (string $id) => isset($accounts[$id]) && ($sections[$id] !== null
            || StatementSection::expectedReportType($accounts[$id]->root_type) === StatementSection::REPORT_PROFIT_LOSS
            || ! StatementSection::isKnownReportType($accounts[$id]->report_type)), ARRAY_FILTER_USE_KEY);
        $warnings = $this->classificationWarnings($accounts, array_keys($relevant));
        foreach (array_keys($values) as $id) {
            $account = $accounts[$id];
            if ($sections[$id] === StatementSection::COGS && AccountBalanceBucket::isCreditNormal($account->balance_type)) {
                $warnings['cogs_credit_normal'][] = (string) $account->account_number;
            }
            if (($account->account_type ?? '') === '') {
                $warnings['missing_account_type'][] = (string) $account->account_number;
            }
        }
        $hasCogsAccount = false;
        foreach ($accounts as $id => $account) {
            $hasCogsAccount = $hasCogsAccount || ($sections[$id] === StatementSection::COGS && $account->deleted_at === null);
        }
        if (! $hasCogsAccount && $values !== []) {
            $warnings['no_cogs_account'] = [];
        }

        return new FinancialStatement($lines, $totals, $warnings, $this->treeInconsistent($accounts));
    }

    /**
     * Neraca per tanggal (Task 5.2, Requirement 5). Akun neraca memakai saldo akhir. Akun laba rugi tidak ditampilkan
     * satu per satu: saldonya sebelum awal tahun fiskal menjadi Laba Ditahan Belum Ditutup dan mutasi sejak awal tahun
     * fiskal sampai tanggal laporan menjadi Laba Berjalan. Status tahun fiskal tidak diperhatikan: selama belum ada
     * jurnal penutup saldonya masih di akun laba rugi, dan sesudah ada jurnal penutup jumlahnya menjadi nol sendiri.
     *
     * @param  list<array{balances: array<string, array<string, string>>, split: bool}>  $columns  kolom laporan lalu
     *                                                                                             pembanding; `balances` dibaca dari awal tahun fiskal (`split` benar) sampai tanggalnya, atau tanpa batas awal bila
     *                                                                                             tidak ada tahun fiskal yang mencakup tanggal itu (laba tidak dapat dipisah)
     * @param  int  $minorUnit  digit satuan terkecil mata uang dasar; selisih di bawahnya ditampilkan nol (U-5-16)
     */
    public function balanceSheet(array $columns, int $minorUnit, bool $onlyActive = false): FinancialStatement {
        $accounts = $this->statementAccounts();
        $sections = array_map(fn (stdClass $account) => StatementSection::balanceSheet($account->report_type, $account->root_type), $accounts);
        $count    = \count($columns);

        $values   = [];
        $earnings = ['current' => [], 'retained' => [], 'unsplit' => []];
        $touched  = [];
        foreach ($columns as $column => ['balances' => $balances, 'split' => $split]) {
            $current  = AccountBalanceBucket::amount(null);
            $retained = AccountBalanceBucket::amount(null);
            foreach ($balances as $id => $balance) {
                if (! isset($accounts[$id])) {
                    continue;
                }
                $closing = AccountBalanceBucket::amount($balance['closing_balance']);
                if ($sections[$id] === null) {
                    $retained     = $retained->plus(AccountBalanceBucket::amount($balance['opening_balance']));
                    $current      = $current->plus(AccountBalanceBucket::amount($balance['debit'])->minus(AccountBalanceBucket::amount($balance['credit'])));
                    $touched[$id] = true;
                } elseif (! $closing->isZero()) {
                    $values[$id] ??= $this->zeros($count);
                    $values[$id][$column] = $closing;
                    $touched[$id]         = true;
                }
            }
            // Laba disajikan kredit - debit.
            $earnings['current'][$column]  = $split ? $current->negated() : null;
            $earnings['retained'][$column] = $split ? $retained->negated() : null;
            $earnings['unsplit'][$column]  = $split ? null : $retained->plus($current)->negated();
        }

        $tree = new SectionTree($accounts, $sections, $values, $onlyActive, $count);
        $raw  = $this->sectionSums($sections, $values, [StatementSection::ASSET, StatementSection::LIABILITY, StatementSection::EQUITY, StatementSection::BS_UNCLASSIFIED], $count);

        $totals = [
            'assets'            => $this->presentColumns($raw[StatementSection::ASSET], StatementSection::ASSET),
            'liabilities'       => $this->presentColumns($raw[StatementSection::LIABILITY], StatementSection::LIABILITY),
            'equity_accounts'   => $this->presentColumns($raw[StatementSection::EQUITY], StatementSection::EQUITY),
            'unclassified'      => $this->presentColumns($raw[StatementSection::BS_UNCLASSIFIED], StatementSection::BS_UNCLASSIFIED),
            'current_earnings'  => $earnings['current'],
            'retained_earnings' => $earnings['retained'],
            'unsplit_earnings'  => $earnings['unsplit'],
        ];
        $totals['equity'] = $totals['equity_accounts'];
        $virtual          = [];
        foreach (['retained_earnings', 'current_earnings', 'unsplit_earnings'] as $key) {
            if (array_filter($totals[$key], fn (?BigDecimal $amount) => $amount !== null) === []) {
                continue;
            }
            $virtual[] = StatementLine::make("virtual:{$key}", StatementLine::VIRTUAL, __("report.finance.statement.virtual.{$key}"), $totals[$key], 'section:' . StatementSection::EQUITY, 1);
            foreach ($totals[$key] as $column => $amount) {
                if ($amount !== null) {
                    $totals['equity'][$column] = $totals['equity'][$column]->plus($amount);
                }
            }
        }
        $totals['liabilities_equity'] = $this->combine($totals['liabilities'], $totals['equity']);
        // Selaras dengan pemeriksaan keseimbangan: selisih yang dianggap sama tidak ditampilkan sebagai selisih.
        $tolerance            = FinanceConsistencyChecker::tolerance($minorUnit);
        $totals['difference'] = array_map(
            fn (BigDecimal $difference) => $difference->abs()->isLessThan($tolerance) ? AccountBalanceBucket::amount(null) : $difference,
            $this->combine($totals['assets'], $totals['liabilities_equity'], subtract: true),
        );

        $lines = [];
        $this->appendSection($lines, $tree, StatementSection::ASSET, $totals['assets']);
        $this->appendSection($lines, $tree, StatementSection::LIABILITY, $totals['liabilities']);
        $this->appendSection($lines, $tree, StatementSection::EQUITY, $totals['equity'], $virtual);
        $lines[] = $this->resultLine('liabilities_equity', $totals['liabilities_equity']);
        // Tidak ikut dijumlahkan ke sisi mana pun: tampil apa adanya dan menjadi bagian dari selisih.
        if ($tree->section(StatementSection::BS_UNCLASSIFIED) !== []) {
            $this->appendSection($lines, $tree, StatementSection::BS_UNCLASSIFIED, $totals['unclassified']);
        }
        $lines[] = $this->resultLine('difference', $totals['difference']);

        $unclassified = array_fill(0, $count, []);
        foreach ($accounts as $id => $account) {
            if ($sections[$id] !== StatementSection::BS_UNCLASSIFIED) {
                continue;
            }
            foreach ($values[$id] ?? [] as $column => $amount) {
                if (! $amount->isZero()) {
                    $unclassified[$column][] = (string) $account->account_number;
                }
            }
        }

        return new FinancialStatement($lines, $totals, $this->classificationWarnings($accounts, array_keys($touched)), $this->treeInconsistent($accounts), $unclassified);
    }

    /**
     * Penyajian ulang tingkat BARIS JURNAL (Task 6.4, keputusan pemilik produk 14 Desember 2026; IAS 7 par. 16(b), 20(c),
     * 28): (1) baris jurnal pelepasan aset pada akun harga perolehan, akumulasi penyusutan, dan laba/rugi pelepasan
     * dikeluarkan dari operasi (pengaruh akun neraca dicabut dari tempatnya, laba/rugi dicabut lewat baris pengurang di
     * operasi, laba bersih tidak berubah) dan disajikan sebagai "Hasil pelepasan aset" di investasi, sebesar harga jual
     * yang diakui; (2) mutasi akun kas/bank valas pada jurnal revaluasi (dan pembaliknya) dikeluarkan dari operasi dan
     * disajikan sebagai "Pengaruh perubahan kurs terhadap kas" di luar tiga aktivitas. Jumlah ketiga aktivitas plus
     * pengaruh kurs tetap sama dengan perubahan kas.
     *
     * Arus Kas metode tidak langsung (Task 6.2, Requirement 6.2-6.4). Pada jurnal seimbang, jumlah mutasi (debit -
     * kredit) seluruh akun nol, sehingga perubahan kas = laba bersih + jumlah (kredit - debit) seluruh akun neraca
     * bukan kas. Tiap akun masuk tepat satu tempat (`CashFlowPlacement`); pengaruhnya pada kas ditampilkan positif bila
     * menambah kas.
     *
     * "Belum terklasifikasi" selalu dihitung sebagai perubahan saldo akun kas dikurangi ketiga aktivitas, tidak pernah
     * dipaksa nol. Rinciannya dihitung terpisah: akun yang tidak berada di aktivitas mana pun, ditambah selisih
     * debit-kredit bila ada jurnal tidak seimbang; jumlahnya (`unclassified_detail`) dicocokkan dengan totalnya.
     *
     * @param  list<array<string, array<string, string>>>  $columns  keluaran `BalanceReader::trialBalance` untuk rentang
     *                                                               laporan, lalu rentang pembanding bila ada
     * @param  bool  $singleBranch  saldo dibatasi ke satu cabang; jurnal lintas cabang lalu tampak tidak seimbang
     * @param  list<array{disposal?: array<string, BigDecimal>, revaluation?: array<string, BigDecimal>}>  $reclass
     *                                                                                                               mutasi baris jurnal pelepasan aset dan jurnal revaluasi per kolom
     *                                                                                                               (`BalanceReader::journalMovements`); kosong = tanpa penyajian ulang
     */
    public function cashFlow(array $columns, bool $singleBranch = false, array $reclass = []): FinancialStatement {
        $accounts = DB::table('accounts')
            ->orderBy('lft')
            ->orderBy('account_number')
            ->get(['id', 'account_number', 'account_name', 'report_type', 'account_type', 'cash_flow_category', 'is_group', 'deleted_at'])
            ->keyBy('id')
            ->all();
        $places = array_map(fn (stdClass $account) => CashFlowPlacement::of($account->report_type, $account->cash_flow_category), $accounts);
        $count  = \count($columns);

        $netProfit = $this->zeros($count);
        $imbalance = $this->zeros($count);
        $effects   = []; // akun => pengaruh pada kas per kolom, hanya akun neraca bukan kas yang bermutasi
        $opening   = []; // akun kas => saldo awal per kolom
        $closing   = []; // akun kas => saldo akhir per kolom
        $valued    = []; // akun yang punya saldo atau mutasi
        foreach ($columns as $column => $balances) {
            foreach ($balances as $id => $balance) {
                if (! isset($accounts[$id])) {
                    continue;
                }
                $valued[$id]        = true;
                $movement           = AccountBalanceBucket::amount($balance['debit'])->minus(AccountBalanceBucket::amount($balance['credit']));
                $imbalance[$column] = $imbalance[$column]->plus($movement);

                if ($places[$id] === CashFlowPlacement::PROFIT_LOSS) {
                    $netProfit[$column] = $netProfit[$column]->minus($movement);
                } elseif ($places[$id] === CashFlowPlacement::CASH) {
                    $start = AccountBalanceBucket::amount($balance['opening_balance']);
                    $end   = AccountBalanceBucket::amount($balance['closing_balance']);
                    if (! $start->isZero() || ! $end->isZero() || ! $movement->isZero()) {
                        $opening[$id] ??= $this->zeros($count);
                        $closing[$id] ??= $this->zeros($count);
                        $opening[$id][$column] = $start;
                        $closing[$id][$column] = $end;
                    }
                } elseif (! $movement->isZero()) {
                    $effects[$id] ??= $this->zeros($count);
                    $effects[$id][$column] = $movement->negated();
                }
            }
        }

        $disposalGain     = $this->zeros($count); // laba (+) atau rugi (-) pelepasan yang dicabut dari operasi
        $disposalProceeds = $this->zeros($count);
        $fxEffect         = $this->zeros($count);
        foreach ($reclass as $column => $moves) {
            // Keputusan pemilik produk 17 Desember 2026: penyajian ulang pelepasan hanya bila SEMUA akun neraca yang bergerak
            // pada jurnal pelepasan kolom ini sudah berkategori aset (bukan kas dan bukan belum terklasifikasi); bila tidak,
            // tidak ada yang ditebak: akunnya tetap menjadi penyebab belum terklasifikasi (U-5-24) dan jurnalnya tidak dicabut.
            $disposal = array_filter($moves['disposal'] ?? [], fn (BigDecimal $movement, string|int $id) => isset($accounts[$id]), ARRAY_FILTER_USE_BOTH);
            foreach ($disposal as $id => $movement) {
                if (\in_array($places[$id], [CashFlowPlacement::CASH, CashFlowPlacement::UNCLASSIFIED], true)) {
                    $disposal = [];
                    break;
                }
            }
            foreach ($disposal as $id => $movement) {
                if ($places[$id] === CashFlowPlacement::PROFIT_LOSS) {
                    $disposalGain[$column] = $disposalGain[$column]->plus($movement);
                } else {
                    $effects[$id] ??= $this->zeros($count);
                    $effects[$id][$column] = $effects[$id][$column]->plus($movement);
                }
                $disposalProceeds[$column] = $disposalProceeds[$column]->minus($movement);
            }
            foreach ($moves['revaluation'] ?? [] as $id => $movement) {
                if (isset($accounts[$id]) && $places[$id] === CashFlowPlacement::CASH) {
                    $fxEffect[$column] = $fxEffect[$column]->plus($movement);
                }
            }
        }
        $effects = array_filter($effects, fn (array $values) => $this->hasValue($values));

        $effectSums = $this->sectionSums($places, $effects, [CashFlowPlacement::NON_CASH, CashFlowPlacement::WORKING_CAPITAL, CashFlowPlacement::INVESTING, CashFlowPlacement::FINANCING, CashFlowPlacement::UNCLASSIFIED], $count);
        $cashStart  = $this->sumColumns($opening, $count);
        $cashEnd    = $this->sumColumns($closing, $count);

        $totals = [
            'net_profit'      => $netProfit,
            'non_cash'        => $effectSums[CashFlowPlacement::NON_CASH],
            'working_capital' => $effectSums[CashFlowPlacement::WORKING_CAPITAL],
            'investing'       => $effectSums[CashFlowPlacement::INVESTING],
            'financing'       => $effectSums[CashFlowPlacement::FINANCING],
        ];
        $totals['disposal_gain']     = $disposalGain;
        $totals['disposal_proceeds'] = $disposalProceeds;
        $totals['fx_adjustment']     = $this->combine($this->zeros($count), $fxEffect, subtract: true);
        $totals['fx_effect']         = $fxEffect;
        $totals['investing']         = $this->combine($totals['investing'], $disposalProceeds);
        $totals['operating']         = $this->combine($this->combine($this->combine($this->combine($netProfit, $disposalGain), $totals['fx_adjustment']), $totals['non_cash']), $totals['working_capital']);
        $totals['activities']        = $this->combine($this->combine($totals['operating'], $totals['investing']), $totals['financing']);
        $totals['cash_opening']      = $cashStart;
        $totals['cash_closing']      = $cashEnd;
        $totals['cash_change']       = $this->combine($cashEnd, $cashStart, subtract: true);
        $totals['unclassified']      = $this->combine($this->combine($totals['cash_change'], $totals['activities'], subtract: true), $fxEffect, subtract: true);
        $totals['imbalance']         = $imbalance;

        $causes     = array_filter($effects, fn (string $id) => $places[$id] === CashFlowPlacement::UNCLASSIFIED, ARRAY_FILTER_USE_KEY);
        $unbalanced = $this->hasValue($imbalance);
        $listed     = fn (array $values, string $place): array => array_values(array_filter(
            array_keys($accounts),
            fn (int|string $id) => isset($values[$id]) && $places[$id] === $place,
        ));
        $causeIds = $listed($causes, CashFlowPlacement::UNCLASSIFIED);
        // Dijumlahkan dari baris penyebab yang benar-benar ditampilkan, bukan dari jumlah per tempat.
        $totals['unclassified_detail'] = $this->combine($this->sumColumns(array_intersect_key($causes, array_flip($causeIds)), $count), $imbalance);
        $operating                     = 'section:cf_operating';
        $lines                         = [];
        $lines[]                       = StatementLine::make($operating, StatementLine::SECTION, __('report.finance.statement.section.cf_operating'), hasChildren: true);
        $lines[]                       = StatementLine::make('virtual:cf_net_profit', StatementLine::VIRTUAL, __('report.finance.statement.virtual.cf_net_profit'), $netProfit, $operating, 1);
        foreach (['disposal_gain' => 'cf_disposal_gain', 'fx_adjustment' => 'cf_fx_adjustment'] as $total => $key) {
            if ($this->hasValue($totals[$total])) {
                $lines[] = StatementLine::make("virtual:{$key}", StatementLine::VIRTUAL, __("report.finance.statement.virtual.{$key}"), $totals[$total], $operating, 1);
            }
        }
        $this->appendCashGroup($lines, $accounts, $listed($effects, CashFlowPlacement::NON_CASH), $effects, CashFlowPlacement::NON_CASH, $totals['non_cash'], $operating);
        $this->appendCashGroup($lines, $accounts, $listed($effects, CashFlowPlacement::WORKING_CAPITAL), $effects, CashFlowPlacement::WORKING_CAPITAL, $totals['working_capital'], $operating);
        $lines[]  = StatementLine::make('total:cf_operating', StatementLine::TOTAL, __('report.finance.statement.total.cf_operating'), $totals['operating']);
        $proceeds = $this->hasValue($disposalProceeds)
            ? [StatementLine::make('virtual:cf_disposal_proceeds', StatementLine::VIRTUAL, __('report.finance.statement.virtual.cf_disposal_proceeds'), $disposalProceeds, 'section:' . CashFlowPlacement::INVESTING, 1)]
            : [];
        $this->appendCashGroup($lines, $accounts, $listed($effects, CashFlowPlacement::INVESTING), $effects, CashFlowPlacement::INVESTING, $totals['investing'], extra: $proceeds);
        $this->appendCashGroup($lines, $accounts, $listed($effects, CashFlowPlacement::FINANCING), $effects, CashFlowPlacement::FINANCING, $totals['financing']);
        $lines[] = $this->resultLine('cf_activities', $totals['activities']);
        if ($this->hasValue($fxEffect)) {
            $lines[] = $this->resultLine('cf_fx_effect', $fxEffect);
        }
        // Tampil juga bila perubahan akun-akunnya saling meniadakan: tidak ada yang disembunyikan.
        if ($causes !== [] || $unbalanced || $this->hasValue($totals['unclassified'])) {
            $extra = $unbalanced
                ? [StatementLine::make('virtual:cf_imbalance', StatementLine::VIRTUAL, __('report.finance.statement.virtual.' . ($singleBranch ? 'cf_imbalance_branch' : 'cf_imbalance')), $imbalance, 'section:' . CashFlowPlacement::UNCLASSIFIED, 1)]
                : [];
            $this->appendCashGroup($lines, $accounts, $causeIds, $causes, CashFlowPlacement::UNCLASSIFIED, $totals['unclassified'], extra: $extra);
        }
        $lines[] = $this->resultLine('cf_cash_change', $totals['cash_change']);
        $cashIds = $listed($closing, CashFlowPlacement::CASH);
        $this->appendCashGroup($lines, $accounts, $cashIds, $opening, 'cf_cash_opening', $cashStart, idPrefix: 'opening:');
        $this->appendCashGroup($lines, $accounts, $cashIds, $closing, 'cf_cash_closing', $cashEnd, idPrefix: 'closing:');

        $unclassified = array_fill(0, $count, []);
        // Benar bila satu-satunya penyebab selisih kolom itu adalah akun neraca yang belum diberi kategori.
        $uncategorizedOnly = array_map(
            fn (int $column) => $imbalance[$column]->isZero() && $totals['unclassified'][$column]->isEqualTo($totals['unclassified_detail'][$column]),
            range(0, $count - 1),
        );
        foreach ($causeIds as $id) {
            foreach ($causes[$id] as $column => $amount) {
                if (! $amount->isZero()) {
                    $unclassified[$column][]    = (string) $accounts[$id]->account_number;
                    $uncategorizedOnly[$column] = $uncategorizedOnly[$column] && $this->isUncategorized($accounts[$id]);
                }
            }
        }

        $hasCashAccount = false;
        foreach ($accounts as $id => $account) {
            $hasCashAccount = $hasCashAccount || ($places[$id] === CashFlowPlacement::CASH && $this->canAffectCashFlow($account, isset($valued[$id])));
        }

        return new FinancialStatement($lines, $totals, $this->cashFlowWarnings($accounts, $valued, $hasCashAccount), false, $unclassified, $hasCashAccount, $uncategorizedOnly);
    }

    /** Akun neraca tanpa kategori arus kas yang sah; `none` adalah pilihan pengguna, bukan "belum berkategori". */
    private function isUncategorized(stdClass $account): bool {
        return CashFlowCategory::appliesTo($account->report_type) && CashFlowCategory::tryFrom((string) $account->cash_flow_category) === null;
    }

    /** Akun induk dan akun terhapus tanpa nilai tidak dapat memengaruhi angka mana pun. */
    private function canAffectCashFlow(stdClass $account, bool $hasValue): bool {
        return $hasValue || (! $account->is_group && $account->deleted_at === null);
    }

    /**
     * Baris judul kelompok Arus Kas, akun-akunnya, baris virtual bila ada, lalu totalnya.
     *
     * @param  list<StatementLine>  $lines
     * @param  array<string, stdClass>  $accounts
     * @param  list<int|string>  $ids  akun yang ditampilkan, urut tampil
     * @param  array<string, list<BigDecimal>>  $values
     * @param  list<BigDecimal>  $total
     * @param  string|null  $parentId  kelompok induk; null = kelompok teratas
     * @param  list<StatementLine>  $extra
     * @param  string  $idPrefix  pembeda id baris bila satu akun muncul pada dua kelompok
     */
    private function appendCashGroup(array &$lines, array $accounts, array $ids, array $values, string $group, array $total, ?string $parentId = null, array $extra = [], string $idPrefix = ''): void {
        $level    = $parentId === null ? 0 : 1;
        $headerId = "section:{$group}";
        $lines[]  = StatementLine::make($headerId, StatementLine::SECTION, __("report.finance.statement.section.{$group}"), parentId: $parentId, level: $level, hasChildren: $ids !== [] || $extra !== []);

        foreach ($ids as $id) {
            $account = $accounts[$id];
            $lines[] = StatementLine::make($idPrefix . $id, StatementLine::ACCOUNT, (string) $account->account_name, $values[$id], $headerId, $level + 1, (string) $account->account_number, (string) $id);
        }

        array_push($lines, ...$extra);
        $lines[] = StatementLine::make("total:{$group}", StatementLine::TOTAL, __("report.finance.statement.total.{$group}"), $total, $parentId, $level);
    }

    /**
     * Akun yang belum berkategori dan masalah klasifikasi pada Arus Kas (Requirement 6.1 dan 6.4); tidak ada yang
     * diisi atau diubah.
     *
     * @param  array<string, stdClass>  $accounts
     * @param  array<string, bool>  $valued  akun yang punya saldo atau mutasi pada laporan
     * @return array<string, list<string>>
     */
    private function cashFlowWarnings(array $accounts, array $valued, bool $hasCashAccount): array {
        $warnings = $hasCashAccount ? [] : ['cash_flow_no_cash_account' => []];

        foreach ($accounts as $id => $account) {
            $number   = (string) $account->account_number;
            $hasValue = isset($valued[$id]);
            if (! $this->canAffectCashFlow($account, $hasValue)) {
                continue;
            }

            if ($account->report_type === StatementSection::REPORT_PROFIT_LOSS) {
                if (($account->cash_flow_category ?? '') !== '') {
                    $warnings['cash_flow_category_ignored'][] = $number;
                }
            } elseif (! CashFlowCategory::appliesTo($account->report_type)) {
                if ($hasValue) {
                    $warnings['unknown_report_type'][] = $number;
                }
            } elseif ($this->isUncategorized($account)) {
                $warnings['cash_flow_uncategorized'][] = $number;
                if (\in_array($account->account_type, CashFlowCategory::SUGGESTED_CASH_ACCOUNT_TYPES, true)) {
                    $warnings['cash_flow_cash_suggested'][] = $number;
                }
            }
            if ($hasValue && $account->deleted_at !== null) {
                $warnings['deleted_account'][] = $number;
            }
        }

        return $warnings;
    }

    /**
     * @param  array<string, list<BigDecimal>>  $values
     * @return list<BigDecimal>
     */
    private function sumColumns(array $values, int $columns): array {
        return array_reduce($values, fn (array $sum, array $amounts) => $this->combine($sum, $amounts), $this->zeros($columns));
    }

    /**
     * @return array<string, stdClass> id => akun, termasuk yang sudah dihapus, urut tampil
     */
    private function statementAccounts(): array {
        return DB::table('accounts')
            ->orderBy('lft')
            ->orderBy('account_number')
            ->get(['id', 'parent_id', 'lft', 'rgt', 'account_number', 'account_name', 'balance_type', 'root_type', 'report_type', 'account_type', 'deleted_at'])
            ->keyBy('id')
            ->all();
    }

    /**
     * Masalah klasifikasi pada akun yang punya nilai di laporan; tidak ada yang diubah diam-diam.
     *
     * @param  array<string, stdClass>  $accounts
     * @param  list<string>  $ids
     * @return array<string, list<string>>
     */
    private function classificationWarnings(array $accounts, array $ids): array {
        $wanted   = array_flip($ids);
        $warnings = [];
        foreach ($accounts as $id => $account) {
            if (! isset($wanted[$id])) {
                continue;
            }
            $number = (string) $account->account_number;
            $parent = $account->parent_id === null ? null : ($accounts[$account->parent_id] ?? null);

            if (! StatementSection::isKnownReportType($account->report_type)) {
                $warnings['unknown_report_type'][] = $number;
            } elseif (StatementSection::expectedReportType($account->root_type) !== $account->report_type
                || ($parent !== null && ($parent->root_type !== $account->root_type || $parent->report_type !== $account->report_type))) {
                $warnings['classification_mismatch'][] = $number;
            }
            if ($account->account_type === StatementSection::COGS_ACCOUNT_TYPE && $account->report_type !== StatementSection::REPORT_PROFIT_LOSS) {
                $warnings['cogs_outside_profit_loss'][] = $number;
            }
            if (! \in_array(strtolower(trim((string) $account->balance_type)), [AccountBalanceSign::DEBIT, AccountBalanceSign::CREDIT], true)) {
                $warnings['missing_balance_type'][] = $number;
            }
            if ($account->deleted_at !== null) {
                $warnings['deleted_account'][] = $number;
            }
        }

        return $warnings;
    }

    /**
     * Jumlah saldo mentah per bagian, dihitung dari saldo per akun (bukan dari baris pohon).
     *
     * @param  array<string, string|null>  $sections
     * @param  array<string, list<BigDecimal>>  $values
     * @param  list<string>  $wanted
     * @return array<string, list<BigDecimal>>
     */
    private function sectionSums(array $sections, array $values, array $wanted, int $columns): array {
        $sums = array_fill_keys($wanted, $this->zeros($columns));
        foreach ($values as $id => $amounts) {
            $section = $sections[$id];
            foreach ($amounts as $column => $amount) {
                $sums[$section][$column] = $sums[$section][$column]->plus($amount);
            }
        }

        return $sums;
    }

    /**
     * Baris judul bagian, akun-akunnya, baris virtual bila ada, lalu totalnya.
     *
     * @param  list<StatementLine>  $lines
     * @param  list<BigDecimal>  $total
     * @param  list<StatementLine>  $extra
     */
    private function appendSection(array &$lines, SectionTree $tree, string $section, array $total, array $extra = []): void {
        $nodes    = $tree->section($section);
        $headerId = "section:{$section}";
        $lines[]  = StatementLine::make($headerId, StatementLine::SECTION, __("report.finance.statement.section.{$section}"), hasChildren: $nodes !== [] || $extra !== []);

        $append = function (array $node, string $parentId, int $level) use (&$append, &$lines, $section): void {
            $account = $node['account'];
            $id      = (string) $account->id;
            $lines[] = StatementLine::make($id, StatementLine::ACCOUNT, (string) $account->account_name, $this->presentColumns($node['total'], $section), $parentId, $level, (string) $account->account_number, $id, $node['children'] !== []);
            // Bagian akun induk itu sendiri, agar baris di bawahnya berjumlah sama dengan induk dan cocok dengan Buku Besar.
            if ($node['own'] !== null) {
                $lines[] = StatementLine::make("own:{$id}", StatementLine::OWN, __('report.finance.trial_balance.own_row', ['name' => $account->account_name]), $this->presentColumns($node['own'], $section), $id, $level + 1, (string) $account->account_number, $id);
            }
            foreach ($node['children'] as $child) {
                $append($child, $id, $level + 1);
            }
        };
        foreach ($nodes as $node) {
            $append($node, $headerId, 1);
        }

        array_push($lines, ...$extra);
        $lines[] = StatementLine::make("total:{$section}", StatementLine::TOTAL, __("report.finance.statement.total.{$section}"), $total);
    }

    /**
     * @param  list<BigDecimal>  $amounts
     */
    private function resultLine(string $key, array $amounts): StatementLine {
        return StatementLine::make("result:{$key}", StatementLine::RESULT, __("report.finance.statement.result.{$key}"), $amounts);
    }

    /**
     * @param  list<BigDecimal>  $raw  saldo mentah debit - kredit
     * @return list<BigDecimal>
     */
    private function presentColumns(array $raw, string $section): array {
        return array_map(fn (BigDecimal $amount) => AccountBalanceSign::present($amount, StatementSection::side($section)), $raw);
    }

    /**
     * @param  list<BigDecimal>  $left
     * @param  list<BigDecimal>  $right
     * @return list<BigDecimal>
     */
    private function combine(array $left, array $right, bool $subtract = false): array {
        return array_map(fn (BigDecimal $a, BigDecimal $b) => $subtract ? $a->minus($b) : $a->plus($b), $left, $right);
    }

    /**
     * @return list<BigDecimal>
     */
    private function zeros(int $columns): array {
        return array_fill(0, $columns, AccountBalanceBucket::amount(null));
    }

    /**
     * Saldo mentah (debit - kredit) yang disajikan menurut saldo normal akun; mutasi tetap apa adanya.
     *
     * @param  array<string, BigDecimal>  $raw
     * @return array<string, string>
     */
    private function present(array $raw, ?string $balanceType, bool $withEntries = false): array {
        $amounts = [
            'opening' => (string) AccountBalanceSign::present($raw['opening'], $balanceType),
            'debit'   => (string) $raw['debit'],
            'credit'  => (string) $raw['credit'],
        ];
        if ($withEntries) {
            $amounts['closing_entry_debit']  = (string) $raw['entry_debit'];
            $amounts['closing_entry_credit'] = (string) $raw['entry_credit'];
        }
        $amounts['closing'] = (string) AccountBalanceSign::present($raw['closing'], $balanceType);

        return $amounts;
    }

    /**
     * @param  array<string, BigDecimal>  $raw
     */
    private function hasValue(array $raw): bool {
        foreach ($raw as $amount) {
            if (! $amount->isZero()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, array<string, string>>  $balances
     */
    private function hasClosingEntries(array $balances): bool {
        foreach ($balances as $balance) {
            if (! AccountBalanceBucket::amount($balance['closing_entry_debit'] ?? null)->isZero() || ! AccountBalanceBucket::amount($balance['closing_entry_credit'] ?? null)->isZero()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Total dihitung dari saldo per akun (bukan dari baris pohon), sehingga tidak ada yang terhitung dua kali.
     *
     * @param  array<string, array<string, string>>  $balances
     * @return array<string, string> `closing_entry_*` hanya ada bila `$withEntries`
     */
    private function totals(array $balances, bool $withEntries = false): array {
        $zero = AccountBalanceBucket::amount(null);
        $keys = $withEntries
            ? ['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_entry_debit', 'closing_entry_credit', 'closing_debit', 'closing_credit']
            : ['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'];
        $totals = array_fill_keys($keys, $zero);

        foreach ($balances as $balance) {
            foreach (['opening', 'closing'] as $side) {
                $value = AccountBalanceBucket::amount($balance["{$side}_balance"]);
                $key   = $value->isNegative() ? "{$side}_credit" : "{$side}_debit";

                $totals[$key] = $totals[$key]->plus($value->abs());
            }
            $totals['debit']  = $totals['debit']->plus(AccountBalanceBucket::amount($balance['debit']));
            $totals['credit'] = $totals['credit']->plus(AccountBalanceBucket::amount($balance['credit']));
            if ($withEntries) {
                $totals['closing_entry_debit']  = $totals['closing_entry_debit']->plus(AccountBalanceBucket::amount($balance['closing_entry_debit'] ?? null));
                $totals['closing_entry_credit'] = $totals['closing_entry_credit']->plus(AccountBalanceBucket::amount($balance['closing_entry_credit'] ?? null));
            }
        }

        return array_map(fn (BigDecimal $total) => (string) $total, $totals);
    }

    /**
     * @param  array<string, stdClass>  $accounts
     * @param  array<string, array<string, string>>  $balances
     * @return list<string>
     */
    private function withoutBalanceType(array $accounts, array $balances): array {
        $codes = [];
        foreach (array_keys($balances) as $id) {
            if (isset($accounts[$id]) && ! \in_array(strtolower(trim((string) $accounts[$id]->balance_type)), [AccountBalanceSign::DEBIT, AccountBalanceSign::CREDIT], true)) {
                $codes[] = (string) $accounts[$id]->account_number;
            }
        }

        return $codes;
    }

    /**
     * @param  array<string, stdClass>  $accounts
     */
    private function treeInconsistent(array $accounts): bool {
        foreach ($accounts as $account) {
            $parent = $account->parent_id === null ? null : ($accounts[$account->parent_id] ?? null);
            if ($parent !== null && ! ($parent->lft < $account->lft && $account->rgt < $parent->rgt)) {
                return true;
            }
        }

        return false;
    }
}
