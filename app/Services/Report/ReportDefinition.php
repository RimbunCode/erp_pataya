<?php

namespace App\Services\Report;

use App\Models\Core\SavedFilter;
use App\Models\Model;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\FilterEvaluator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Definisi satu laporan untuk jalur export dan hitung ulang (spec modul-laporan, Req 5.6 dan 7).
 *
 * Semua laporan memakai bentuk yang sama, sehingga export dan hitung ulang tidak perlu
 * mengetahui detail tiap laporan. Penghitung ulang (recount) menjumlahkan baris hasil filter
 * di aplikasi, sebagai pembanding bebas terhadap KPI yang dihitung SQL.
 */
final class ReportDefinition {
    /**
     * @param  class-string  $permissionModel  modul sumber, untuk izin select (Req 6.1)
     * @param  class-string  $rowModel  model baca-saja (view laporan)
     * @param  list<string>  $filterKeys  parameter query yang dibaca laporan
     * @param  Closure(array<string, string|null>): ReportFilter  $makeFilter
     * @param  Closure(ReportFilter): ReportKpi  $kpi
     * @param  Closure(Collection): array<string, int|float>  $recount
     * @param  array<string, string>  $kpiLabels  nama KPI => label
     * @param  array<string, string>  $columns  atribut baris => label kolom export
     * @param  (Closure(ReportFilter, string, self): Response)|null  $download  jalur export sendiri (laporan keuangan:
     *                                                                          baris bukan dari `rows()` atau dibaca per
     *                                                                          potongan). Laporan seperti ini tidak punya
     *                                                                          hitung ulang; konsistensinya diperiksa sendiri.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $permissionModel,
        public readonly string $rowModel,
        public readonly array $filterKeys,
        public readonly Closure $makeFilter,
        public readonly Closure $kpi,
        public readonly Closure $recount,
        public readonly array $kpiLabels,
        public readonly array $columns,
        public readonly ?Closure $download = null,
    ) {}

    /**
     * Salinan dengan kolom export lain (laporan yang kolomnya bergantung pada isinya).
     *
     * @param  array<string, string>  $columns
     */
    public function withColumns(array $columns): self {
        return new self(
            key: $this->key,
            title: $this->title,
            permissionModel: $this->permissionModel,
            rowModel: $this->rowModel,
            filterKeys: $this->filterKeys,
            makeFilter: $this->makeFilter,
            kpi: $this->kpi,
            recount: $this->recount,
            kpiLabels: $this->kpiLabels,
            columns: $columns,
            download: $this->download,
        );
    }

    /**
     * Seluruh baris hasil filter, diurutkan seperti tabel. Dipakai export (Req 7.2) dan
     * hitung ulang akurat (Req 5.6), dengan kondisi cabang dan filter yang sama dengan tabel.
     *
     * @param  Request|null  $table  bila diisi (export), filter dan urutan tabel di layar ikut dipakai
     * @return Collection<int, Model>
     */
    public function rows(ReportFilter $filter, ?Request $table = null): Collection {
        $query = ($this->rowModel)::query();
        DataTableScope::applyBranchFilter($query);
        $filter->applyTo($query);
        if ($table === null) {
            return $query->orderBy(($this->rowModel)::getDefaultSortColumn())->get();
        }

        // Aturan yang sama dengan `dataTable()`: `fid`, atau filter bawaan; `sort`, atau urutan filter, atau bawaan model.
        $columns = ($this->rowModel)::getColumns(1);
        $saved   = $this->tableFilter($table);
        if ($saved !== null) {
            (new FilterEvaluator($columns))->apply($query, $saved->filter ?? []);
        }
        $sort      = (string) ($table->input('sort') ?? $saved?->sort);
        $column    = ltrim($sort, '-');
        $config    = collect($columns)->firstWhere('name', $column);
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        if (! $config || ($config['sortable'] ?? true) === false) {
            [$column, $direction] = [($this->rowModel)::getDefaultSortColumn(), 'desc'];
        }

        return $query->orderBy($column, $direction)->orderBy((new $this->rowModel)->getKeyName())->get();
    }

    /** Filter tabel yang sedang berlaku di layar, atau null. */
    public function tableFilter(Request $request): ?SavedFilter {
        if (! $request->filled('fid')) {
            return SavedFilter::defaultFor($this->rowModel)->first();
        }
        $saved = SavedFilter::find($request->string('fid')->toString());

        return $saved?->model === $this->rowModel ? $saved : null;
    }
}
