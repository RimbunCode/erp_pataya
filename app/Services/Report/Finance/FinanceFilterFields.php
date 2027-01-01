<?php

namespace App\Services\Report\Finance;

use App\Enums\Permission;
use App\Models\Core\Branch;
use App\Models\Finances\FiscalPeriod;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Isian bar filter laporan keuangan. Pilihan yang berasal dari data (pihak) dibatasi cabang efektif filter dan izin
 * modul pemiliknya; pilihan cabang hanya ada bila pengguna memang bebas memilih (U-5-2).
 */
final class FinanceFilterFields {
    public function __construct(
        private readonly FinanceBranchScope $branches,
        private readonly LedgerReferenceResolver $references,
        private readonly PartySearch $partySearch,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function trialBalance(): array {
        return [
            ...$this->shared(),
            $this->select('only_active', __('report.filter.only_active'), [['value' => '1', 'label' => __('report.filter.only_active_value')]]),
            $this->closingOption(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function incomeStatement(IncomeStatementFilter $filter): array {
        return [
            ...$this->comparativePeriod($filter),
            $this->select('only_active', __('report.filter.only_active'), [['value' => '1', 'label' => __('report.filter.only_active_value')]]),
            $this->closingOption(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cashFlow(CashFlowFilter $filter): array {
        return [...$this->comparativePeriod($filter), $this->closingOption()];
    }

    /**
     * Opsi "sertakan jurnal penutup" (Finance Fase 6, Requirement 6.7): bawaan jurnal penutup tahun buku dikecualikan dari
     * Laba Rugi, mutasi Neraca Saldo, dan Arus Kas.
     *
     * @return array<string, mixed>
     */
    private function closingOption(): array {
        return $this->select('include_closing', __('report.filter.closing_journals'), [['value' => '1', 'label' => __('report.filter.included')]]);
    }

    /**
     * Rentang laporan (dengan nilai bawaannya), rentang pembanding, cabang, dan opsi legacy.
     *
     * @return list<array<string, mixed>>
     */
    private function comparativePeriod(ComparativePeriodFilter $filter): array {
        // `keeps`: pasangan rentang yang masih bernilai bawaan ikut dikirim seperti terlihat saat isian ini diubah.
        $period = $this->withDefaults($this->period(), $filter->defaults(), ['date_from' => ['date_to'], 'date_to' => ['date_from']]);

        return [
            ...$period,
            ['key' => 'compare_from', 'label' => __('report.filter.compare_from'), 'type' => 'date'],
            ['key' => 'compare_to', 'label' => __('report.filter.compare_to'), 'type' => 'date'],
            ...$this->scope(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function balanceSheet(BalanceSheetFilter $filter): array {
        return $this->withDefaults([
            $this->select('fiscal_period_id', __('report.filter.fiscal_period'), $this->periods(), ['as_of']),
            ['key' => 'as_of', 'label' => __('report.filter.as_of'), 'type' => 'date', 'clears' => ['fiscal_period_id']],
            ['key' => 'compare_as_of', 'label' => __('report.filter.compare_as_of'), 'type' => 'date'],
            ...$this->scope(),
            $this->select('only_active', __('report.filter.only_active'), [['value' => '1', 'label' => __('report.filter.only_with_balance')]]),
        ], $filter->defaults());
    }

    /**
     * Umur piutang/utang: tanggal laporan atau periode fiskal, dan cabang.
     *
     * @return list<array<string, mixed>>
     */
    public function aging(AgingFilter $filter): array {
        return $this->withDefaults([
            $this->select('fiscal_period_id', __('report.filter.fiscal_period'), $this->periods(), ['as_of']),
            ['key' => 'as_of', 'label' => __('report.filter.as_of'), 'type' => 'date', 'clears' => ['fiscal_period_id']],
            ...$this->branch(),
        ], $filter->defaults());
    }

    /**
     * Rekap Pajak: masa pajak (bulan) dan cabang. Tanpa pilihan periode fiskal, rentang tanggal, dan jurnal legacy.
     *
     * @return list<array<string, mixed>>
     */
    public function taxSummary(TaxSummaryFilter $filter): array {
        return $this->withDefaults([
            ['key' => 'month', 'label' => __('report.filter.tax_month'), 'type' => 'month'],
            ...$this->branch(),
        ], $filter->defaults());
    }

    /**
     * Buku besar pihak: pihak, rentang, dan cabang. Pihak dicari di server (U-5-37): isian hanya memuat beberapa pihak
     * pertama, pihak yang sedang dipilih, dan alamat pencariannya. Pilihan pihak hanya dengan izin modul pihaknya (U-5-7);
     * tanpa izin, pihak yang dipilih lewat tautan tetap terbawa dan dapat dikosongkan.
     *
     * @return list<array<string, mixed>>
     */
    public function partyStatement(PartyStatementFilter $filter, PermissionChecker $permissions): array {
        $side       = $filter->side();
        $selected   = $filter->partyId();
        $options    = [];
        $truncated  = false;
        $searchable = $this->references->allowed($permissions, $side->partyClass(), Permission::Select);
        if ($searchable) {
            ['options' => $options, 'truncated' => $truncated] = $this->partySearch->search($side, null, $filter->branchId(), $permissions);
        }
        if ($selected !== null && ! \in_array($selected, array_column($options, 'value'), true)) {
            $name      = app(PartyDirectory::class)->names($side, [$selected], $permissions)[$selected] ?? $selected;
            $options[] = ['value' => $selected, 'label' => $name];
        }

        $party = $this->select('party_id', __("report.filter.{$side->value}_party"), $options);
        if ($searchable) {
            // `search`: isian mencari ke alamat ini (kata kunci `q`, cabang `branch_id`) alih-alih menyaring `options`.
            $party['type']      = 'search';
            $party['searchUrl'] = route($side->statementRoute() . '.parties');
            $party['truncated'] = $truncated;
        }

        return [
            $party,
            ...$this->withDefaults($this->period(), $filter->defaults(), ['date_from' => ['date_to'], 'date_to' => ['date_from']]),
            ...$this->branch(),
        ];
    }

    /**
     * Menandai isian tanggal yang sedang memakai nilai bawaan: ditampilkan di halaman, tidak ikut disimpan.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, string>  $defaults  kunci isian => nilai bawaan yang dipakai
     * @param  array<string, list<string>>  $keeps  kunci isian => pasangannya dalam satu rentang
     * @return list<array<string, mixed>>
     */
    private function withDefaults(array $fields, array $defaults, array $keeps = []): array {
        if ($defaults === []) {
            return $fields;
        }

        return array_map(function (array $field) use ($defaults, $keeps): array {
            if (isset($defaults[$field['key']])) {
                $field['default'] = $defaults[$field['key']];
            }
            if (isset($keeps[$field['key']])) {
                $field['keeps'] = $keeps[$field['key']];
            }

            return $field;
        }, $fields);
    }

    /**
     * @param  array<string, string|null>  $values  nilai filter tersimpan
     * @return list<array<string, mixed>>
     */
    public function ledger(LedgerFilter $filter, array $values, PermissionChecker $permissions): array {
        $fields = [...$this->shared(), $this->select('account_id', __('report.filter.account_id'), $this->accounts())];

        $partyTypes = [];
        foreach (LedgerReferenceResolver::PARTY_MODELS as $model) {
            if ($this->references->allowed($permissions, $model, Permission::Select)) {
                $partyTypes[$model] = $this->references->typeLabel($model);
            }
        }
        if ($partyTypes !== []) {
            $fields[] = $this->select('party_type', __('report.filter.party_type'), $this->options($partyTypes), ['party_id']);
            $selected = $values['party_type'] ?? null;
            if ($selected !== null && isset($partyTypes[$selected])) {
                $fields[] = $this->select('party_id', __('report.filter.party_id'), $this->parties($selected, $filter->branchId()));
            }
        }

        $types = [];
        foreach (array_filter([...$this->sourceTypes($filter->branchId()), $filter->selected('source_type')]) as $type) {
            $types[$type] = $this->references->typeLabel($type);
        }
        $fields[] = $this->select('source_type', __('report.filter.source_type'), $this->options($types), ['source_id']);

        // Dokumen sumber dipilih lewat tautan pada baris; isian ini ada agar tetap terbawa dan dapat dikosongkan.
        if ($filter->selected('source_id') !== null) {
            $fields[] = $this->select('source_id', __('report.filter.source_id'), [['value' => $filter->selected('source_id'), 'label' => $this->sourceLabel($filter->selected('source_type'), $filter->selected('source_id'), $permissions)]]);
        }

        return $fields;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function shared(): array {
        return [...$this->period(), ...$this->scope()];
    }

    /**
     * Periode fiskal atau rentang tanggal.
     *
     * @return list<array<string, mixed>>
     */
    private function period(): array {
        return [
            $this->select('fiscal_period_id', __('report.filter.fiscal_period'), $this->periods(), ['date_from', 'date_to']),
            ['key' => 'date_from', 'label' => __('report.filter.date_from'), 'type' => 'date', 'clears' => ['fiscal_period_id']],
            ['key' => 'date_to', 'label' => __('report.filter.date_to'), 'type' => 'date', 'clears' => ['fiscal_period_id']],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function periods(): array {
        return FiscalPeriod::query()->orderByDesc('start_date')->get(['id', 'name'])
            ->map(fn (FiscalPeriod $period) => ['value' => (string) $period->id, 'label' => (string) $period->name])->all();
    }

    /**
     * Cabang (bila bebas memilih) dan jurnal legacy tak seimbang.
     *
     * @return list<array<string, mixed>>
     */
    private function scope(): array {
        return [
            ...$this->branch(),
            $this->select('include_legacy', __('report.filter.legacy_unbalanced'), [['value' => '0', 'label' => __('report.filter.excluded')]]),
        ];
    }

    /**
     * Pilihan cabang, hanya bila pengguna bebas memilih.
     *
     * @return list<array<string, mixed>>
     */
    private function branch(): array {
        if ($this->branches->resolve(null) !== null) {
            return [];
        }
        $branches = Branch::query()->withoutGlobalScope('country')->whereNull('branchable_type')->select(['id', 'name'])->orderBy('name')->get()
            ->map(fn (Branch $branch) => ['value' => (string) $branch->id, 'label' => (string) $branch->name])->all();

        return [$this->select('branch_id', __('report.filter.branch'), $branches)];
    }

    /** Nomor dokumen hanya untuk yang boleh dibaca dan dijangkau cabangnya; selain itu id apa adanya (W13-6). */
    private function sourceLabel(?string $class, string $id, PermissionChecker $permissions): string {
        if ($class === null || ! is_subclass_of($class, Model::class) || ! $this->references->allowed($permissions, $class, Permission::Select)) {
            return $id;
        }

        // Jenis sumber tanpa kolom kode atau cabang tetap tampil sebagai id.
        return rescue(fn () => app(FinanceBranchAccess::class)->canAccessDocument($class, $id) ? (string) ($class::query()->whereKey($id)->value('code') ?? $id) : $id, $id, false);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function accounts(): array {
        return DB::table('accounts')->whereNull('deleted_at')->orderBy('account_number')->get(['id', 'account_number', 'account_name'])
            ->map(fn ($account) => ['value' => (string) $account->id, 'label' => "{$account->account_number} - {$account->account_name}"])->all();
    }

    /**
     * Jenis dokumen sumber jurnal; untuk laporan berbatas cabang hanya yang punya baris di cabang itu.
     *
     * @return list<string>
     */
    private function sourceTypes(?string $branchId): array {
        return DB::table('journals')
            ->whereNotNull('source_type')
            ->when($branchId !== null, fn (Builder $query) => $query->whereExists(fn (Builder $line) => $line->selectRaw('1')
                ->from('general_ledgers')
                ->whereColumn('general_ledgers.journal_id', 'journals.id')
                ->whereNull('general_ledgers.deleted_at')
                ->where('general_ledgers.branch_id', $branchId)))
            ->distinct()
            ->orderBy('source_type')
            ->pluck('source_type')
            ->all();
    }

    /**
     * Pihak yang muncul di buku besar pada cabang efektif.
     *
     * @param  class-string  $model  salah satu `LedgerReferenceResolver::PARTY_MODELS`
     * @return list<array{value: string, label: string}> urut nama
     */
    private function parties(string $model, ?string $branchId): array {
        $inLedger = DB::table('general_ledgers')
            ->select('partyable_id')
            ->whereNull('deleted_at')
            ->where('partyable_type', $model)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId));

        return $model::query()->whereIn('id', $inLedger)->orderBy('name')->orderBy('id')
            ->get()
            ->map(fn ($party) => ['value' => (string) $party->getKey(), 'label' => (string) $party->name])->values()->all();
    }

    /**
     * @param  array<string, string>  $labels  nilai => label
     * @return list<array{value: string, label: string}>
     */
    private function options(array $labels): array {
        $options = [];
        foreach ($labels as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @param  list<array{value: string, label: string}>  $options
     * @param  list<string>  $clears  isian yang dikosongkan saat isian ini berubah
     * @return array<string, mixed>
     */
    private function select(string $key, string $label, array $options, array $clears = []): array {
        return ['key' => $key, 'label' => $label, 'type' => 'select', 'options' => $options, 'clears' => $clears];
    }
}
