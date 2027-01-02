<?php

namespace App\Http\Controllers;

use App\Models\Asset\AssetOwnershipMorphTo;
use App\Models\Core\Log;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Sales\SalesSetting;
use App\Models\Scopes\DataTableScope;
use App\Models\User\RolePermission;
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchAccess;
use App\Services\Core\DataTable\Group\GroupColumnGate;
use App\Services\Core\DataTable\Group\GroupLevelResolver;
use App\Services\Core\DataTable\Group\GroupNodeQuery;
use App\Services\Core\DataTable\Group\GroupPath;
use App\Services\Core\DataTable\Group\LinkModelGroupGate;
use App\Services\Core\DataTable\Group\ResolvedGroupLevel;
use App\Services\Core\DataTable\Template\DataTableColumnPresenter;
use App\Services\Core\DataTableColumnSelector;
use App\Services\Core\FilterColumnResolver;
use App\Services\Core\FilterEvaluator;
use App\Services\Core\LinkModelFilterConverter;
use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\Lookup\LookupFilterGate;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\Lookup\LookupJoinGate;
use App\Services\Core\Lookup\LookupRelations;
use App\Services\Core\PermissionChecker;
use App\Services\Core\SchemaColumnCache;
use App\Services\Report\ReportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ModelController extends Controller {
    /**
     * Atribut meta appends (LinkModel::getArrayableAppends) yang BUKAN kolom data
     * tapi dibutuhkan komponen LinkModel/SelectModel (navigasi, render label, state UI).
     * Selalu lolos pembatasan kolom lookup.
     */
    private const ALWAYS_ALLOWED_ATTRIBUTES = [
        'route', 'canDelete', 'canUpdate', 'keyModel', 'appendStatus', 'thisModel', 'templateLink', 'disabledOn',
    ];

    private array $safeColumnsCache     = [];
    private array $relatedModelMapCache = [];
    private array $morphTypeMapCache    = [];

    /**
     * Satu operator pada kondisi `joins.on`. `$value` selalu nilai ber-binding, kecuali operator `column` yang nama
     * kolomnya sudah divalidasi `LookupJoinGate` (hanya string).
     */
    private function filterOperator(Builder|JoinClause $query, $key, $operatorFilter, $value, $boolean = 'and') {
        preg_match('/^([^\[\]]+)/', $operatorFilter, $matches);
        $operatorFilter = $matches[1] ?? '';
        switch ($operatorFilter) {
            case 'or':
            case 'and':
                $query->where(function ($builder) use ($key, $value, $operatorFilter) {
                    foreach ($value as $operator => $val) {
                        $this->filterOperator($builder, $key, $operator, $val, $operatorFilter);
                    }
                }, boolean: $boolean);
                break;
            case '>':
                $query->where($key, '>', $value, $boolean);
                break;
            case '>=':
                $query->where($key, '>=', $value, $boolean);
                break;
            case '<':
                $query->where($key, '<', $value, $boolean);
                break;
            case '<=':
                $query->where($key, '<=', $value, $boolean);
                break;
            case 'in':
                $query->whereIn($key, $value, $boolean);
                break;
            case 'notIn':
                $query->whereNotIn($key, $value, $boolean);
                break;
            case 'jsonContains':
                $query->whereRaw("json_overlaps($key, ?)", [json_encode($value)], $boolean);
                // dd($query->toRawSql());
                break;
            case 'jsonDoesntContains':
                $query->whereRaw("not json_overlaps($key, ?)", [json_encode($value)], $boolean);
                break;
            case 'like':
                $query->where($key, 'like', "%{$value}%", $boolean);
                break;
            case 'notLike':
                $query->where($key, 'not like', "%{$value}%", $boolean);
                break;
            case 'between':
                $query->whereBetween($key, $value, $boolean);
                break;
            case 'notBetween':
                $query->whereNotBetween($key, $value, $boolean);
                break;
            case 'column':
                $query->whereColumn($key, '=', (string) $value, $boolean);
                break;
            case '!=':
            case 'notEqual':
            case 'not':
                $query->where($key, '!=', $value, $boolean);
                break;
            case '==':
            case 'equal':
            default:
                $query->where($key, '=', $value, $boolean);
        }
    }

    private function applyLinkModelFilters(Builder $query, array $filters): void {
        // includeHidden=true: sertakan FK (ber-flag hidden/searchable:false) agar
        // FilterColumnResolver dapat me-resolve filter atas FK. FilterEvaluator
        // dijalankan dgn allowNonSearchable=true sehingga FK yg searchable:false
        // tetap lolos whitelist. Kolom ini TIDAK dikembalikan ke response (UI).
        $columns = $query->getModel()::getColumns(1, true);
        $tree    = (new LinkModelFilterConverter($columns))->toTree($filters);
        (new FilterEvaluator($columns, true))->apply($query, $tree);
    }

    /**
     * Nama kolom yang dirujuk templateLink model. Token bisa:
     *   :name                  → search & display dari `name`
     *   :name{:title}          → search dari `name`, display dari `title`
     *   :relation.col          → relasi (segmen pertama = nama relasi)
     * Untuk `:name{:title}` KEDUA kolom (search `name` + display `title`) harus
     * lolos lookup. Tiap kolom diambil segmen pertamanya (relasi-safe; kolom anak
     * relasi dibatasi rekursi).
     *
     * @return list<string>
     */
    private function templateLinkColumns(string $model): array {
        if (! \method_exists($model, 'templateLink')) {
            return [];
        }
        \preg_match_all('/:((\w[\w]+{:[\w.]+})|(\w[\w.]*))/', (string) $model::templateLink(), $matches);

        $names = [];
        foreach ($matches[0] ?? [] as $token) {
            $token = \ltrim($token, ':');
            // bagian display dalam {:...}
            if (\preg_match('/{:([\w.]+)}/', $token, $m)) {
                $names[] = \explode('.', $m[1])[0];
            }
            // bagian search/utama (sebelum {})
            $search  = \preg_replace('/{:.*}/', '', $token);
            $names[] = \explode('.', $search)[0];
        }

        return \array_values(\array_unique(\array_filter($names, fn ($n) => $n !== '')));
    }

    /**
     * Himpunan nama kolom yang AMAN dikembalikan lookup untuk sebuah model:
     *   templateLink + id + (requested ∩ linkable) − (visibleFor gagal izin).
     * Relasi (type relation/relations) yang diminta/ditemplate diizinkan sbg key
     * agar payload relasi tetap ada (kolom anaknya dibatasi rekursif saat map data).
     *
     * @param  list<string>  $requested  kolom yang diminta form (fields/columns)
     * @param  list<string>  $withRelations  relasi top-level diminta lewat `with` (eager-load)
     * @return array<string,bool> set nama kolom aman (key)
     */
    private function safeLookupColumns(string $model, array $requested, PermissionChecker $perm, array $withRelations = [], bool $includeAllLinkable = false): array {
        $cacheKey = $model . ':' . md5(serialize($requested) . serialize($withRelations));
        if (isset($this->safeColumnsCache[$cacheKey])) {
            return $this->safeColumnsCache[$cacheKey];
        }

        $columns = $model::getColumns(1);
        $byName  = [];
        foreach ($columns as $col) {
            if (isset($col['name'])) {
                $byName[$col['name']] = $col;
            }
        }

        $safe = [];
        // id + primary key selalu (untuk identitas opsi dropdown).
        $safe[(new $model)->getKeyName()] = true;
        $safe['id']                       = true;

        // Atribut meta appends (LinkModel::getArrayableAppends) — bukan kolom data,
        // melainkan meta yang LinkModel/SelectModel butuh utk navigasi/render. Selalu lolos.
        foreach (self::ALWAYS_ALLOWED_ATTRIBUTES as $attr) {
            $safe[$attr] = true;
        }

        // templateLink.
        foreach ($this->templateLinkColumns($model) as $name) {
            $safe[$name] = true;
        }

        // Wildcard "*": expand ke semua nama kolom — linkable & visibleFor tetap dievaluasi.
        if (\in_array('*', $requested, true)) {
            $requested = \array_keys($byName);
        }

        $requestedSet = \array_flip($requested);
        $withSet      = \array_flip($withRelations);
        foreach ($byName as $name => $col) {
            $type       = $col['type'] ?? null;
            $isRelation = \in_array($type, ['relation', 'relations'], true);

            // Relasi: izinkan sbg key bila diminta langsung, diminta lewat field
            // dot-notation (mis. "items.price" → izinkan "items"), sudah di
            // templateLink, atau diminta lewat `with` (eager-load) DAN ber-linkable.
            // Kolom anaknya dibatasi rekursif.
            if ($isRelation) {
                $hasDotField = false;
                foreach ($requested as $f) {
                    if (\str_starts_with((string) $f, $name . '.')) {
                        $hasDotField = true;
                        break;
                    }
                }
                // `with` adalah kontrak relasi eksplisit dari form (eager-load): relasi
                // yang diminta lolos sbg key TANPA syarat `linkable` (linkable adalah
                // gate kolom skalar, bukan relasi). Kolom ANAK relasi tetap disaring
                // rekursif (safeRelationColumns/filterRowColumns) sesuai aturan kolom.
                if (isset($requestedSet[$name]) || isset($safe[$name]) || $hasDotField || isset($withSet[$name])) {
                    // Gate visibleFor (bila ada): jangan loloskan relasi sensitif
                    // ke user yang tak memenuhi izin.
                    if (! empty($col['visibleFor']) && ! $perm->satisfies((array) $col['visibleFor'])) {
                        continue;
                    }
                    $safe[$name] = true;
                }

                continue;
            }

            // Kolom non-relasi di luar templateLink: harus linkable atau forceSelect.
            // linkable di luar cache mode juga harus diminta eksplisit lewat $requested
            // (fields dari client). forceSelect selalu lolos tanpa syarat itu.
            if (! isset($safe[$name])) {
                $isForceSelect = ($col['forceSelect'] ?? false) === true;
                if (! $isForceSelect) {
                    $isLinkable = ($col['linkable'] ?? false) === true;
                    if (! $isLinkable) {
                        continue;
                    }
                    if (! $includeAllLinkable && ! isset($requestedSet[$name])) {
                        continue;
                    }
                }
            }

            // Gate visibleFor (bila ada): buang bila user tak memenuhi.
            if (! empty($col['visibleFor']) && ! $perm->satisfies((array) $col['visibleFor'])) {
                unset($safe[$name]);

                continue;
            }

            $safe[$name] = true;
        }

        return $this->safeColumnsCache[$cacheKey] = $safe;
    }

    /**
     * Subset `$fields` dot-notation yang berada DI BAWAH relasi `$rel`, dengan
     * prefiks relasi dilepas. Mis. fields ["items.price","items.tax.rate","code"],
     * rel "items" → ["price","tax.rate"]. Untuk membatasi kolom relasi sesuai
     * kebutuhan form (multi-level via dot).
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function relationFields(array $fields, string $rel): array {
        $prefix = $rel . '.';
        $out    = [];
        foreach ($fields as $f) {
            if (\str_starts_with((string) $f, $prefix)) {
                $out[] = \substr((string) $f, \strlen($prefix));
            }
        }

        return $out;
    }

    /**
     * Saring satu row hasil toArray() ke kolom aman; relasi yang ikut di-load
     * dibatasi rekursif memakai kolom aman model relasinya. Kolom relasi dibatasi
     * sesuai `$fields` dot-notation (mis. "items.price"), termasuk relasi balik ke dokumen
     * induk pada tampilan per item (parentColumn).
     *
     * `$withRelationPaths` (path relasi mentah dari request `with`, dot-notation
     * snake per segmen) diturunkan rekursif spt `$fields` — relasi BERTINGKAT (mis.
     * `items.item`) yang di-eager-load via `with` harus tetap lolos gate `$safe`
     * child, bukan cuma level pertamanya. Tanpa ini, relasi cucu yang SUDAH
     * ter-hydrate DB tetap dibuang di lapis kedua ini (mismatch dgn SELECT-level).
     *
     * @param  array<string,mixed>  $row
     * @param  array<string,bool>  $safe  set kolom aman model ini
     * @param  array<string,string>  $relatedModels  nameRelasi → FQCN model relasi
     * @param  array<string,string>  $morphTypes  nameRelasi morph → nama kolom tipe morph di row ini (morphTypeMap)
     * @param  list<string>  $fields  kolom diminta (dot-notation utk relasi)
     * @param  list<string>  $withRelationPaths  path relasi mentah diminta `with` (dot-notation)
     */
    private function filterRowColumns(array $row, array $safe, array $relatedModels, array $morphTypes, PermissionChecker $perm, array $fields = [], array $withRelationPaths = []): array {
        $out = [];
        foreach ($row as $key => $value) {
            if (! isset($safe[$key])) {
                continue;
            }

            // Relasi ter-load: batasi kolom anaknya sesuai fields "<rel>.<col>".
            if (isset($relatedModels[$key]) && \is_array($value)) {
                $relModel  = $relatedModels[$key];
                $relFields = $this->relationFields($fields, $key);
                $relWith   = $this->relationFields($withRelationPaths, $key);
                $relSafe   = $this->safeLookupColumns($relModel, $relFields, $perm, $relWith);
                $relRels   = $this->relatedModelMap($relModel);
                // Relasi plural (list of rows) vs singular (satu row).
                $isList = \array_is_list($value) && (\count($value) === 0 || \is_array($value[0] ?? null));
                if ($isList) {
                    $out[$key] = \array_map(
                        fn ($child) => \is_array($child) ? $this->filterRowColumns($child, $relSafe, $relRels, $this->morphTypeMap($relModel), $perm, $relFields, withRelationPaths: $relWith) : $child,
                        $value,
                    );
                } else {
                    $out[$key] = $this->filterRowColumns($value, $relSafe, $relRels, $this->morphTypeMap($relModel), $perm, $relFields, withRelationPaths: $relWith);
                }

                continue;
            }

            // Relasi morph (tak ada di relatedModels -- class child berbeda per-row).
            // SELECT-level tak bisa prune morph child, jadi saring DI SINI per-row:
            // FQCN dari kolom tipe morph di ROW INDUK (nama kolomnya dari metadata
            // relasi, `morphTypeMap`), lalu batasi ke kolom amannya. Gagal tertutup:
            // kelas anak yang tak bisa ditentukan membuang seluruh relasi.
            if (isset($morphTypes[$key]) && \is_array($value)) {
                $morphClass = $this->morphClassFromRow($key, $morphTypes[$key], $row);
                if ($morphClass === null || ! \method_exists($morphClass, 'getColumns')) {
                    continue;
                }
                $relFields = $this->relationFields($fields, $key);
                $relWith   = $this->relationFields($withRelationPaths, $key);
                $relSafe   = $this->safeLookupColumns($morphClass, $relFields, $perm, $relWith);
                $relRels   = $this->relatedModelMap($morphClass);
                $out[$key] = $this->filterRowColumns($value, $relSafe, $relRels, $this->morphTypeMap($morphClass), $perm, $relFields, withRelationPaths: $relWith);

                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Tentukan FQCN class child relasi morph dari ROW INDUK. Nama kolom tipe morph
     * (`$typeColumn`) berasal dari metadata relasi (`morphTypeMap`), bukan ditebak dari
     * nama relasi, karena kolomnya bisa berprefiks lain (mis. `payment_scheduleable_type`).
     * Return null bila kelasnya tak bisa ditentukan (pemanggil membuang relasinya).
     *
     * @param  array<string,mixed>  $row  row induk (hasil toArray)
     * @return class-string|null
     */
    private function morphClassFromRow(string $key, string $typeColumn, array $row): ?string {
        $class = $row[$typeColumn] ?? null;
        if (\is_string($class) && $class !== '' && \class_exists($class)) {
            return $class;
        }
        // Morph ber-tipe enum string (bukan FQCN): Asset::ownership
        // (`supplier|customer`) -- diterjemahkan lewat peta lokal relasinya,
        // supaya kolom anak TETAP disaring (bukan lolos tanpa filter).
        if ($key === 'ownership' && \is_string($class) && isset(AssetOwnershipMorphTo::MODELS[$class])) {
            return AssetOwnershipMorphTo::MODELS[$class];
        }

        return null;
    }

    /**
     * Peta nama-relasi morphTo (snake, sesuai key kolom getColumns) → nama kolom tipe
     * morph di tabel model ini. Dipakai `filterRowColumns` untuk menyaring anak morph.
     *
     * @return array<string,string>
     */
    private function morphTypeMap(string $model): array {
        if (isset($this->morphTypeMapCache[$model])) {
            return $this->morphTypeMapCache[$model];
        }

        $map = [];
        if (\method_exists($model, 'getColumns')) {
            foreach ($model::getColumns(1) as $col) {
                if (($col['typeRelation'] ?? null) === 'morph' && ! empty($col['name'])) {
                    $map[$col['name']] = (string) ($col['morphType'] ?? '');
                }
            }
        }

        return $this->morphTypeMapCache[$model] = $map;
    }

    /**
     * Peta relasi aman → kolom aman child, untuk SELECT-level pruning relasi
     * (resolveForSafe). Hanya relasi non-morph yang ada di `$safe` (type relation)
     * di-resolve; morph dilewati (child SELECT *, tak bisa prune build-time).
     *
     * `$withRelations` di sini adalah relasi TOP-LEVEL diminta `with` (mis.
     * "items.item" → "items"). Segmen nested di baliknya ("item") diteruskan sbg
     * `$withRelations` KHUSUS child agar `safeLookupColumns` child tahu relasi
     * bertingkat itu juga diminta (relasi child baru lolos gate bila di $withSet
     * ATAU direquest lewat fields dot — tanpa ini, FK relasi nested tak ke-SELECT
     * sehingga relasi cucu gagal ter-hydrate walau ada di `with` request).
     *
     * @param  array<string,bool>  $safe  kolom aman model utama
     * @param  array<string,string>  $relModels  relasi → FQCN (relatedModelMap)
     * @param  list<string>  $fields  kolom diminta (dot-notation utk relasi)
     * @param  list<string>  $withRelationPaths  path relasi mentah dari request `with` (dot-notation, snake per segmen)
     * @return array<string,array<string,bool>>
     */
    private function safeRelationColumns(array $safe, array $relModels, array $fields, PermissionChecker $perm, array $withRelationPaths = []): array {
        $out = [];
        foreach ($relModels as $rel => $childClass) {
            if (! isset($safe[$rel]) || ! \class_exists($childClass) || ! \method_exists($childClass, 'getColumns')) {
                continue;
            }
            $childFields = $this->relationFields($fields, $rel);
            $childWith   = $this->relationFields($withRelationPaths, $rel);
            $out[$rel]   = $this->safeLookupColumns($childClass, $childFields, $perm, $childWith);
        }

        return $out;
    }

    /**
     * Peta nama-relasi (snake, sesuai key kolom getColumns) → FQCN model relasi.
     * Relasi MORPH dikecualikan: class child-nya berbeda per-row (tak bisa dari
     * metadata) sehingga ditangani per-row via morphClassFromRow di filterRowColumns.
     * Hanya morphTo yang ditandai `typeRelation: morph` (lihat
     * LinkModel::computeColumnsFlat) — morphMany/morphOne class child-nya FIXED,
     * ditandai `basic` spt relasi biasa, jadi otomatis lolos di sini.
     *
     * @return array<string,string>
     */
    private function relatedModelMap(string $model): array {
        if (isset($this->relatedModelMapCache[$model])) {
            return $this->relatedModelMapCache[$model];
        }

        $map = [];
        foreach ($model::getColumns(1) as $col) {
            if (
                \in_array($col['type'] ?? null, ['relation', 'relations'], true)
                && ($col['typeRelation'] ?? null) !== 'morph'
                && ! empty($col['name'])
                && ! empty($col['related'])
            ) {
                $map[$col['name']] = $col['related'];
            }
        }

        return $this->relatedModelMapCache[$model] = $map;
    }

    /**
     * Kondisi `joins.on` (sudah lolos `LookupJoinGate`): kunci selalu `tabel.kolom`, tidak pernah nama relasi.
     */
    private function filterToQuery(JoinClause $query, $filters, $boolean = 'and') {
        foreach ($filters as $key => $value) {
            preg_match('/^([^\[\]]+)/', $key, $matches);
            $key = $matches[1] ?? '';
            switch ($key) {
                case 'or':
                case 'and':
                    $query->where(function (JoinClause $query) use ($value, $key) {
                        $this->filterToQuery($query, $value, $key);
                    }, boolean: $boolean);
                    break;

                default:
                    if (\preg_match('/^raw\((.+)\)$/', $key, $matches)) {
                        $key = $matches[1];
                    }
                    if (\is_array($value)) {
                        $query->where(function (JoinClause $query) use ($key, $value) {
                            foreach ($value as $operator => $val) {
                                $this->filterOperator($query, $key, $operator, $val);
                            }
                        }, boolean: $boolean);
                    } else {
                        $query->where($key, $value, boolean: $boolean);
                    }
                    break;

            }
        }
    }

    /** Nama kolom dari request yang boleh dipakai mencari atau mengurutkan. */
    private function mayFilterBy(string $model, mixed $name): bool {
        return LookupColumns::match($model, $name) !== null && LookupFilterGate::allowsName($model, $name);
    }

    /** Kata cari dari request, paling banyak 100 karakter: tiap pecahannya menambah kondisi kueri. */
    private function searchTerm(Request $request): string {
        return \mb_substr((string) ($request->search ?? ''), 0, 100);
    }

    private function queryTranslations(Builder|JoinClause $query, Request $request, $search, $boolean = 'and', bool $useTranslate = true) {
        if (! $useTranslate) {
            return $query;
        }
        $hasTranslate = $request->has('translate');
        if ($hasTranslate) {
            $translates = (array) $request->translate;
            $query->where(function (Builder $query) use ($translates, $search) {
                $search = \strtolower($search);
                $model  = $query->getModel()::class;
                foreach ($translates as $column => $map) {
                    if (! $this->mayFilterBy($model, $column)) {
                        continue;
                    }
                    foreach ((array) $map as $value => $keyword) {
                        $value = match (\strtolower($value)) {
                            'true'  => true,
                            'false' => false,
                            default => $value,
                        };
                        if (\is_string($keyword)) {
                            $keyword = \strtolower($keyword);
                            if (
                                \str_contains($keyword, $search)
                            ) {
                                $query->orWhere($column, $value);
                            }
                        } elseif (\is_array($keyword)) {
                            foreach ($keyword as $val) {
                                if (
                                    \str_contains($val, $search)
                                ) {
                                    $query->orWhere($column, $value);
                                }
                            }
                        }
                    }
                }
            }, boolean: $boolean);
        }

        return $query;
    }

    public function __invoke(Request $request) {
        if ($this->isInertiaRequest($request)) {
            abort(404);

            return;
        }
        LookupGuard::activate($request);
        DataTableScope::assertRequestShape($request);
        $isCache = $request->boolean('cacheMode');
        $model   = $this->modelFromRequest($request->model);
        $this->enforceSelectForGuardedLookup($request, $model);
        if ($request->has('joins')) {
            LookupJoinGate::validate($model, $request->joins);
        }
        LookupRelations::sanitizeRequest($request, $model);
        $search                 = $isCache ? '' : $this->searchTerm($request);
        $includeGlobalWarehouse = $this->canLookupGlobalWarehouse($request, $model);
        $transferTargets        = $this->canLookupTransferTargets($request, $model);
        $request->attributes->set('includeGlobalBranchAuthorized', $includeGlobalWarehouse || $transferTargets);
        LookupGuard::authorizeAcrossBranches($request, $model);
        $template = $model::templateLink();
        // Ekstrak daftar atribut dari template
        preg_match_all('/:((\w[\w]+{:[\w]+})|(\w[\w.]*))/', $template, $matches);
        if (! $isCache) {
            if ($request->has('keywords')) {
                $flatAttributes = \array_values(\array_filter((array) $request->keywords, fn ($name) => $this->mayFilterBy($model, $name)));
                $resolvedPaths  = [];
            } else {
                $allAttrs = array_unique(array_map(
                    fn ($attr) => preg_replace('/{:.*}/', '', ltrim($attr, ':')),
                    $matches[0],
                ));

                // Gunakan FilterColumnResolver untuk klasifikasi tiap token via getColumns —
                // ini sumber kebenaran: apakah segmen adalah relasi atau kolom/attribute.
                $resolver = new FilterColumnResolver($model::getColumns(1, true));

                $flatAttributes = [];
                // Tiap entry: ['relations' => [{function, isMorph},...], 'columnName' => 'col']
                $resolvedPaths = [];

                foreach ($allAttrs as $attr) {
                    $path = $resolver->resolvePath($attr);
                    if ($path === null) {
                        continue; // token tidak valid / tidak ditemukan di getColumns
                    }

                    $colType    = $path['column']['type'] ?? null;
                    $isRelation = \in_array($colType, ['relation', 'relations'], true);

                    if (empty($path['relations']) && ! $isRelation) {
                        // Kolom/attribute flat di tabel model saat ini
                        $flatAttributes[] = $path['columnName'];
                    } elseif ($isRelation && empty($path['relations'])) {
                        // Bare relation tanpa kolom spesifik — resolve kolom dari templateLink child
                        $relatedClass = $path['column']['related'] ?? null;
                        if ($relatedClass && \method_exists($relatedClass, 'templateLink')) {
                            $childResolver = new FilterColumnResolver($relatedClass::getColumns(1, true));
                            \preg_match_all('/:((\w[\w]+{:[\w]+})|(\w[\w.]*))/', (string) $relatedClass::templateLink(), $m);
                            $childAttrs = \array_unique(\array_map(
                                fn ($t) => \preg_replace('/{:.*}/', '', \ltrim($t, ':')),
                                $m[0],
                            ));
                            foreach ($childAttrs as $childAttr) {
                                $childPath = $childResolver->resolvePath($childAttr);
                                if ($childPath === null) {
                                    continue;
                                }
                                $childColType = $childPath['column']['type'] ?? null;
                                if (! \in_array($childColType, ['relation', 'relations'], true)) {
                                    // Tambahkan sebagai path dengan 1 relasi
                                    $resolvedPaths[] = [
                                        'relations' => [[
                                            'function' => $path['column']['nameOfFunction'] ?? $path['columnName'],
                                            'isMorph'  => ($path['column']['typeRelation'] ?? 'basic') === 'morph',
                                        ]],
                                        'column'     => $childPath['column'],
                                        'columnName' => $childPath['columnName'],
                                    ];
                                }
                            }
                        }
                    } elseif (! $isRelation) {
                        // Satu atau lebih level relasi dengan kolom akhir — whereHas bersarang
                        $resolvedPaths[] = $path;
                    }
                    // Jika isRelation && !empty(relations): segmen akhir adalah relasi tanpa kolom → skip
                    // (tidak bisa search di relasi tanpa tahu kolom tujuan)
                }
            }

            $flatAttributes = \collect($flatAttributes)->unique()->values()->toArray();

            // Closure rekursif untuk membangun nested whereHas dari chain relasi
            $buildRelationQuery = function (Builder $query, array $relations, string $columnName, string $item) use (&$buildRelationQuery) {
                $rel = array_shift($relations);
                $fn  = $rel['function'];
                $query->orWhereHas($fn, function (Builder $q) use ($relations, $columnName, $item, $buildRelationQuery) {
                    if (empty($relations)) {
                        $q->where($columnName, 'like', "%{$item}%");
                    } else {
                        $buildRelationQuery($q, $relations, $columnName, $item);
                    }
                });
            };

            // Closure untuk menambahkan semua relation search ke query
            $addRelationSearch = function (Builder $query, string $item) use ($resolvedPaths, $buildRelationQuery) {
                foreach ($resolvedPaths as $path) {
                    $buildRelationQuery($query, $path['relations'], $path['columnName'], $item);
                }
            };

            if (\method_exists($model, 'scopeLinkModel')) {
                $query = $model::linkModel($search);
            } else {
                $query = $model::where(function (Builder $query) use ($search, $flatAttributes, $addRelationSearch, $request, $isCache) {
                    foreach (\explode(' ', $search) as $word) {
                        // `PSN/PO-0099/26` dipecah menjadi PSN, PO, 0099, 26: setiap pecahan wajib cocok (GAPA-501).
                        \preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $word, $matches);
                        foreach ($matches[0] as $item) {
                            $query->where(function (Builder $query) use ($item, $flatAttributes, $addRelationSearch, $request, $isCache) {
                                if ($flatAttributes) {
                                    $query->whereAny($flatAttributes, 'like', "%{$item}%");
                                }
                                $addRelationSearch($query, $item);
                                $this->queryTranslations($query, $request, $item, 'or', ! $isCache);
                            });
                        }
                    }
                });
            }

        } else {
            $query = $model::query();
        }
        if ($includeGlobalWarehouse) {
            $query->withoutGlobalScope('branch');
        } elseif ($transferTargets) {
            $this->includeUsableBranches($query);
        }
        $with = $request->with ?? [];
        $with = $isCache ? ($model::getRelationKeys(relations: $with) ?? []) : $with;

        // Wildcard "*": expand ke semua nama relasi top-level dari getColumns.
        if (\in_array('*', (array) $with, true)) {
            $allRelations = \array_values(\array_map(
                fn ($col) => $col['nameOfFunction'] ?? $col['name'],
                \array_filter(
                    $model::getColumns(1),
                    fn ($col) => \in_array($col['type'] ?? null, ['relation', 'relations'], true),
                ),
            ));
            $with = $allRelations;
        }

        // Nama relasi top-level yang diminta lewat `with` (numeric/assoc/dot-notation
        // dinormalisasi ke segmen pertama, mis. "branches.city" → "branches").
        // Di-snake_case agar match key getColumns: relasi method camelCase
        // (mis. defaultUom/childrenUnsafe) di-emit getColumns sbg snake (default_uom/
        // children_unsafe), sedangkan `with` request memakai nama method camelCase.
        // Dipakai gate kolom agar relasi yang diminta via `with` tak di-prune.
        //
        // $withRelationPaths mempertahankan PATH PENUH (tiap segmen di-snake, mis.
        // "items.item" → "items.item") — dibutuhkan agar relasi BERTINGKAT (Purchase-
        // OrderItem::item di dalam PurchaseOrder::items) juga lolos gate kolom child;
        // tanpa ini, FK relasi nested tak ke-SELECT & relasi cucu gagal ter-hydrate
        // walau eksplisit diminta via `with`.
        $withRelations     = [];
        $withRelationPaths = [];
        foreach ((array) $with as $k => $v) {
            $rel = \is_int($k) ? $v : $k;
            if (\is_string($rel) && $rel !== '') {
                $segments            = \array_map(fn ($s) => Str::snake($s), \explode('.', $rel));
                $withRelations[]     = $segments[0];
                $withRelationPaths[] = \implode('.', $segments);
            }
        }
        $withRelations     = \array_values(\array_unique($withRelations));
        $withRelationPaths = \array_values(\array_unique($withRelationPaths));

        if ($request->has('joins')) {
            // Kolom tabel yang di-join tidak pernah di-SELECT (`LookupJoinGate`): join hanya untuk menyaring.
            foreach ($request->joins as $key => $join) {
                if (array_keys($join['on']) === range(0, count($join['on']) - 1)) {
                    $query->join($key, $join['on'][0], $join['on'][1], $join['on'][2], $join['type'] ?? 'inner');
                } else {
                    $query->join($key, function (JoinClause $query) use ($join) {
                        $query->on(function ($query) use ($join) {
                            $this->filterToQuery($query, $join['on']);
                        });
                    }, type: $join['type'] ?? 'inner');
                }
            }
            $query->addSelect($model::getTableName() . '.*');
        }
        if (! $isCache && $request->has('filters')) {
            $query->where(function (Builder $query) use ($request) {
                $this->applyLinkModelFilters($query, $request->filters ?? []);
            });
        }

        $queryForCount = $query->clone();
        // Paginasi (infinite scroll dropdown): `page` menggantikan `limit`. Tanpa
        // `page`, perilaku `limit` lama tetap (konsumen lain, mis. SearchBar).
        $paginate = ! $isCache && $request->has('page');
        if (! $isCache && ! $paginate && $request->has('limit')) {
            $query->limit($request->limit);
        }

        // Kolom aman dihitung lebih dulu agar dipakai BOTH untuk SELECT-level (DB
        // hanya baca kolom aman) DAN filterRowColumns (lapis kedua, response).
        $perm   = PermissionChecker::forUser($request);
        $fields = \is_array($request->fields ?? null) ? \array_values($request->fields) : [];
        // Jalur grup dropdown (linkmodel-grouping-search Req 5): kolom level
        // diminta eksplisit supaya lolos safeLookupColumns (skalar tetap wajib
        // linkable/templateLink), lalu level disaring ke kolom aman. `joins` +
        // `group` = grup diabaikan (Req 5.3); cache mode tak memakai grup server.
        $groupActive = ! $isCache && ! $request->has('joins') && LinkModelGroupGate::isActive($request);
        $groupLevels = $groupActive ? LinkModelGroupGate::candidateLevels($request, $model) : [];
        if ($groupLevels !== []) {
            $fields = [...$fields, ...\array_column($groupLevels, 'column')];
        }
        $safe     = $this->safeLookupColumns($model, $fields, $perm, $withRelations, $isCache);
        $relModes = $this->relatedModelMap($model);
        if ($groupActive) {
            $groupLevels = LinkModelGroupGate::apply($request, $groupLevels, $safe);
        }

        // SELECT-level pruning: hanya bila TIDAK ada join (jalur join pakai addSelect
        // manual + SELECT *, konflik dgn select presisi). Cache mode tetap aman.
        if (! $request->has('joins')) {
            $columns      = $model::getColumns(1);
            $templateLink = \method_exists($model, 'templateLink') ? $model::templateLink() : null;
            $safeRelCols  = $this->safeRelationColumns($safe, $relModes, $fields, $perm, $withRelationPaths);
            $selector     = new DataTableColumnSelector(new FilterColumnResolver($columns));
            $resolved     = $selector->resolveForSafe($columns, new $model, $safe, $safeRelCols, $templateLink);

            $query->select($resolved['select']);
            // with map (closure child-select / null→SELECT*) digabung relasi manual.
            $withMap = $resolved['with'];
            foreach ((array) $with as $k => $v) {
                $rel = \is_int($k) ? $v : $k;
                if (\is_string($rel) && ! \array_key_exists($rel, $withMap)) {
                    $withMap[$rel] = \is_int($k) ? null : $v;
                }
            }
            // null entries → eager-load apa adanya (numeric); closure no-op merusak morphTo.
            $with = DataTableColumnSelector::withArray($withMap);
        }

        // Single-item lookup by id: direlokasi ke sini agar $safe dan $columns sudah tersedia
        // untuk applyAppends. find() langsung via model (tanpa search constraints $query).
        // withTrashed bila model ber-SoftDeletes: nilai relasi tersimpan (mis. Ticket/Todo show)
        // harus tetap resolve walau record-nya sudah di-soft-delete.
        if ($request->has('id')) {
            $usesSoftDeletes = \in_array(SoftDeletes::class, class_uses_recursive($model));
            $lookupQuery     = $model::query();
            if ($includeGlobalWarehouse) {
                $request->validate(['id' => ['required', 'ulid']]);
                $lookupQuery->withoutGlobalScope('branch');
            } elseif ($transferTargets) {
                $request->validate(['id' => ['required', 'ulid']]);
                $this->includeUsableBranches($lookupQuery);
            }
            if ($usesSoftDeletes) {
                $lookupQuery->withTrashed();
            }
            $dataModel = $lookupQuery->find($request->id);
            if ($dataModel !== null) {
                if ($request->has('with')) {
                    $dataModel->load(\array_values(\array_diff((array) $request->with, ['*'])));
                }
                if (! $request->has('joins') && isset($columns)) {
                    DataTableColumnSelector::applyAppends($dataModel, $columns, $safe);
                }
                // Kolom disaring seperti jalur daftar (butir E(1), disetujui pemilik produk 11 Desember 2026): hanya
                // templateLink, `fields` yang diminta form, relasi `with`, dan penanda soft-delete; kolom yang tidak
                // linkable atau gagal `visibleFor` tidak keluar. Form yang membaca kolom lain wajib memintanya lewat `fields`.
                if ($usesSoftDeletes) {
                    $safe['deleted_at'] = true;
                }

                return response()->json($this->filterRowColumns(
                    $dataModel->toArray(),
                    $safe,
                    $relModes,
                    $this->morphTypeMap($model),
                    $perm,
                    $fields,
                    withRelationPaths: $withRelationPaths,
                ));
            }

            return response()->json($dataModel);
        }

        $query->with($with);
        if (\is_string($request->order)) {
            $orders = explode(':', $request->order);
            if ($this->mayFilterBy($model, $orders[0])) {
                $query->orderBy($orders[0], \strtolower($orders[1] ?? '') === 'desc' ? 'desc' : 'asc');
            }
        }
        $filterRow = fn ($value) => $this->filterRowColumns(
            \is_array($value) ? $value : $value->toArray(),
            $safe,
            $relModes,
            $this->morphTypeMap($model),
            $perm,
            $fields,
            withRelationPaths: $withRelationPaths,
        );

        if ($groupActive && ($groupLevels !== [] || $request->has('groupPath')) && isset($columns)) {
            return $this->groupedLookupResponse($request, $query, $model, $groupLevels, $columns, $safe, $relModes, $perm, $filterRow);
        }

        if ($paginate) {
            $show      = \max(1, \min(100, (int) $request->input('show', 25)));
            $page      = \max(1, (int) $request->input('page', 1));
            $pageRows  = (clone $query)->forPage($page, $show)->get();
            $total     = $page === 1 && $pageRows->count() < $show ? $pageRows->count() : $queryForCount->count();
            $collected = $pageRows;
            if (! $request->has('joins') && isset($columns)) {
                DataTableColumnSelector::applyAppends($collected, $columns, $safe);
            }

            return response()->json([
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => \max(1, (int) \ceil($total / $show)),
                'per_page'     => $show,
                'data'         => \array_map($filterRow, $collected->toArray() ?? []),
            ]);
        }

        $collection = $query->get();
        if (! $request->has('joins') && isset($columns)) {
            DataTableColumnSelector::applyAppends($collection, $columns, $safe);
        }
        $data = $collection->toArray() ?? [];

        // Lapis kedua (defense-in-depth): saring tiap row ke kolom aman, termasuk
        // relasi morph child yang tak bisa di-prune di SELECT.
        $results = array_map($filterRow, $data);

        return response()->json([
            'total' => $queryForCount->count(),
            'data'  => $results,
        ]);
    }

    private function canLookupGlobalWarehouse(Request $request, string $model): bool {
        $user = $request->user();
        if (! $request->boolean('includeGlobalBranch') || $model !== Warehouse::class
            || $request->input('model') !== Warehouse::class || $request->filled('select') || $user === null) {
            return false;
        }

        return RolePermission::query()
            ->whereIn('model', [PurchaseSetting::class, SalesSetting::class])
            ->where('level', 0)
            ->whereHas('role', fn (Builder $roles): Builder => $roles
                ->where('is_disabled', false)
                ->whereHas('users', fn (Builder $users): Builder => $users->whereKey($user->getKey())))
            ->get(['permissions'])
            ->contains(fn (RolePermission $permission): bool => ($permission->permissions['read'] ?? false)
                || ($permission->permissions['write'] ?? false));
    }

    /**
     * Gudang tujuan transfer Stock Entry (`includeGlobalBranch: "transferTarget"`): lookup Gudang juga menampilkan cabang lain
     * yang boleh dipakai pengguna, sama dengan yang diterima saat simpan. Permintaan dengan `select`, `with`, `fields`,
     * `columns`, `joins`, atau `cacheMode` tidak mendapat cabang tambahan.
     */
    private function canLookupTransferTargets(Request $request, string $model): bool {
        $user = $request->user();
        if ($request->input('includeGlobalBranch') !== 'transferTarget' || $model !== Warehouse::class
            || $request->input('model') !== Warehouse::class || $request->filled('select') || $request->boolean('cacheMode')
            || ! empty($request->input('with')) || ! empty($request->input('fields')) || ! empty($request->input('columns'))
            || ! empty($request->input('joins'))
            || $user === null) {
            return false;
        }
        // Cabang aktif yang tidak sah tetap tidak mendapat baris apa pun (`HasBranch`).
        if (! BranchAccess::isMainBranchUser($user) && ! BranchAccess::usableActive($user, $request->session()->get('currentBranch'))) {
            return false;
        }

        $permissions = PermissionChecker::forUser($request);

        return $permissions->canAction(StockEntry::class, 'create') || $permissions->canAction(StockEntry::class, 'write');
    }

    private function includeUsableBranches(Builder $query): void {
        $query->withoutGlobalScope('branch');
        $branchIds = UsableWarehouse::usableBranchIds();
        if ($branchIds !== null) {
            // Global scope, bukan `where` biasa: filter `or` dari klien tidak bisa melewatinya.
            $query->withGlobalScope('usableBranches', fn (Builder $scoped) => $scoped->whereIn($scoped->getModel()->qualifyColumn('branch_id'), $branchIds));
        }
    }

    /**
     * Jawaban node grup untuk route `model` (dropdown LinkModel): level-0 bila
     * `groupPath` kosong/tak ada, sub-grup atau baris daun sesuai panjang
     * `groupPath`. `groupPath` invalid -> 422 (GroupPath::parse). Baris & label
     * relasi disaring kolom aman (Requirement 3.2-3.3, 5).
     *
     * @param  list<array{column: string, granularity: mixed, range: mixed}>  $requestedLevels  level lolos gerbang kolom aman
     * @param  list<array<string,mixed>>  $columns
     * @param  array<string,bool>  $safe
     * @param  array<string,string>  $relModes
     */
    private function groupedLookupResponse(Request $request, Builder $query, string $model, array $requestedLevels, array $columns, array $safe, array $relModes, PermissionChecker $perm, \Closure $filterRow) {
        $modelInstance    = new $model;
        $table            = $modelInstance->getTable();
        $dataTableColumns = GroupColumnGate::sanitizeColumns($columns, $modelInstance);
        $levels           = GroupLevelResolver::resolve($request, [], [], $dataTableColumns, $modelInstance, $table);
        if ($levels === []) {
            return response()->json(['message' => 'Tidak ada level grup yang valid untuk groupPath ini.'], 422);
        }

        $show       = \max(1, \min(100, (int) $request->input('show', 25)));
        $sampleBase = clone $query;
        $node       = new GroupNodeQuery(
            $query,
            $levels,
            $show,
            loadSamples: function (array $ids) use ($sampleBase, $table, $modelInstance, $columns, $safe) {
                $models = (clone $sampleBase)
                    ->whereIn($table . '.' . $modelInstance->getKeyName(), $ids)
                    ->get();
                DataTableColumnSelector::applyAppends($models, $columns, $safe);

                return $models->keyBy(fn (Model $m) => $m->getKey());
            },
        );

        // Satu node (sub-grup atau baris daun) pada `$path` halaman `$page`,
        // sudah tersaring kolom aman. `$depth` = panjang path (label level itu).
        $nodePayload = function (array $path, int $page) use ($node, $levels, $columns, $safe, $filterRow, $request, $relModes, $perm): array {
            $isLeaf    = \count($path) === \count($levels);
            $paginator = $isLeaf ? $node->rows($path, $page) : $node->groups($path, $page);
            if ($isLeaf) {
                DataTableColumnSelector::applyAppends($paginator, $columns, $safe);
            }
            $depthFilter = $this->groupLabelFilter(
                $request->duplicate(['groupPath' => \json_encode($path)]),
                \array_map(fn (ResolvedGroupLevel $level) => ['column' => $level->column], $levels),
                $relModes,
                $perm,
            );

            return $this->filterGroupNodePayload(
                ['type' => $isLeaf ? 'rows' : 'groups', ...$paginator->toArray()],
                $filterRow,
                $depthFilter,
            );
        };

        $path    = GroupPath::parse($request->input('groupPath'), $levels);
        $page    = \max(1, (int) $request->input('groupPage', 1));
        $payload = $nodePayload($path, $page);

        // Pencarian: sertakan isi grup yang otomatis terbuka (aturan sama dgn
        // `computeAutoExpand` FE) langsung di respons level-0 sebagai `children`,
        // supaya hasil pertama tampil tanpa fetch lazy per grup. Hanya halaman 1
        // level-0; grup yang dibuka manual / halaman berikutnya tetap lazy.
        $prefill = (int) $request->input('prefill', 0);
        if ($prefill > 0 && $path === [] && $page === 1 && ($payload['type'] ?? null) === 'groups') {
            $attach = function (array &$descriptors, array $parentPath) use (&$attach, $nodePayload, $prefill): void {
                $used   = 0;
                $picked = 0;
                foreach ($descriptors as &$descriptor) {
                    $count = (int) ($descriptor['count'] ?? 0);
                    if ($picked >= 3 || ($picked > 0 && $used + $count > $prefill)) {
                        break;
                    }
                    $picked++;
                    $used += $count;
                    $childPath = [...$parentPath, $descriptor['raw'] ?? null];
                    $child     = $nodePayload($childPath, 1);
                    if (($child['type'] ?? null) === 'groups') {
                        $attach($child['data'], $childPath);
                    }
                    $descriptor['children'] = $child;
                }
            };
            $attach($payload['data'], []);
        }

        if ($request->boolean('groupTree') && ! $request->has('groupPath')) {
            $payload['groupMeta'] = [
                // `valueTrans`/`parse`: dekode label nilai grup di dropdown (LinkModel
                // tak punya metadata kolom) -- cermin `columnMeta` header DataTable2.
                'levels' => \array_map(function (ResolvedGroupLevel $level) use ($dataTableColumns) {
                    $meta = \collect($dataTableColumns)->firstWhere('name', $level->column) ?? [];

                    return [
                        ...$level->toGroup(),
                        'type' => $level->type,
                        ...\array_filter(
                            ['valueTrans' => $meta['valueTrans'] ?? null, 'parse' => $meta['parse'] ?? null],
                            fn ($value) => $value !== null,
                        ),
                    ];
                }, $levels),
                'aggregates' => [],
            ];
            $payload['defaultGroups'] = \array_values(\array_filter(
                \array_map(
                    fn (ResolvedGroupLevel $level) => $level->toGroup(),
                    GroupLevelResolver::resolveDefaults([], \method_exists($model, 'getDefaultGroups') ? $model::getDefaultGroups() : [], $dataTableColumns, $modelInstance, $table),
                ),
                fn (array $group) => isset($safe[$group['column']]),
            ));
        }

        return response()->json($payload);
    }

    /**
     * Penyaring objek `label` relasi pada deskriptor grup untuk level ke-depth
     * (kolom anak relasi dibatasi aturan kolom aman model relasinya).
     *
     * @param  list<array{column: string}>  $levels  level yang sudah lolos gerbang
     * @param  array<string,string>  $relModels
     */
    private function groupLabelFilter(Request $request, array $levels, array $relModels, PermissionChecker $perm): \Closure {
        $path  = \json_decode((string) $request->input('groupPath', '[]'), true);
        $depth = \is_array($path) ? \count($path) : 0;

        return function (?array $label) use ($levels, $depth, $relModels, $perm): ?array {
            $column = $levels[$depth]['column'] ?? null;
            $model  = $column !== null ? ($relModels[$column] ?? null) : null;
            // Relasi morph (`groupMorph`): model target dibawa label itu sendiri
            // (`thisModel`, dari GroupLabelResolver) -- hanya diterima bila model
            // Eloquent nyata, lalu tetap disaring kolom aman model tsb.
            if ($model === null && \is_string($label['thisModel'] ?? null)) {
                $candidate = $label['thisModel'];
                if (\class_exists($candidate) && \is_subclass_of($candidate, Model::class) && \method_exists($candidate, 'getColumns')) {
                    $model = $candidate;
                }
            }
            if ($label === null || $model === null) {
                // Tak ada model relasi yang bisa dipakai menyaring: fail-closed.
                return null;
            }

            return $this->filterRowColumns(
                $label,
                $this->safeLookupColumns($model, [], $perm),
                $this->relatedModelMap($model),
                $this->morphTypeMap($model),
                $perm,
            );
        };
    }

    /**
     * @param  array<string,mixed>  $descriptor
     * @return array<string,mixed>
     */
    private function filterGroupDescriptor(array $descriptor, \Closure $labelFilter): array {
        // Grup NULL: label hanya bisa berasal dari config developer (`groupNullLabel`,
        // mis. nama perusahaan) -- bukan data model target, tak perlu disaring.
        if (\array_key_exists('label', $descriptor) && ($descriptor['key'] ?? null) !== 'null') {
            $descriptor['label'] = $labelFilter(\is_array($descriptor['label']) ? $descriptor['label'] : null);
        }

        return $descriptor;
    }

    /**
     * Saring payload respons expand grup (`type` rows|groups).
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function filterGroupNodePayload(array $payload, \Closure $filterRow, \Closure $labelFilter): array {
        if (! isset($payload['data']) || ! \is_array($payload['data'])) {
            return $payload;
        }
        $payload['data'] = ($payload['type'] ?? null) === 'rows'
            ? \array_map($filterRow, $payload['data'])
            : \array_map(fn (array $descriptor) => $this->filterGroupDescriptor($descriptor, $labelFilter), $payload['data']);

        return $payload;
    }

    /**
     * Path relasi (nama method) yang diminta lewat `with` atau tersirat dari kolom bertitik (`items.item.is_stock_item`
     * menyiratkan `items.item`). Hanya relasi yang dideklarasikan model. Relasi balik ke dokumen induk dikecualikan
     * karena sudah dimuat sendiri; kolomnya disaring aturan kolom aman yang sama.
     *
     * @param  class-string  $target
     * @param  list<string>  $requested
     * @return list<string>
     */
    private function requestedRelationPaths(string $target, Request $request, array $requested, ?string $parentRel): array {
        $candidates = (array) $request->input('with', []);
        foreach ($requested as $column) {
            if (\str_contains($column, '.')) {
                $candidates[] = $column;
                $candidates[] = Str::beforeLast($column, '.');
            }
        }

        return \array_values(\array_filter(
            LookupRelations::sanitize($target, $candidates),
            fn (string $path) => $parentRel === null || Str::before($path, '.') !== $parentRel,
        ));
    }

    public function selectData(Request $request) {
        // Hanya melayani permintaan data, sama dengan `__invoke` (PUR-9).
        abort_unless($request->ajax() || $request->expectsJson(), 404);
        LookupGuard::activate($request);
        DataTableScope::assertRequestShape($request);
        $parent = $this->modelFromRequest(\is_string($request->model) ? \str_replace('/', '\\', $request->model) : null);
        // Izin model induk diperiksa sebelum nama relasi diresolusi: tanpa izin selalu 403.
        $this->enforceSelectForGuardedLookup($request, $parent);

        $target       = $parent;
        $parentColumn = null;
        if ($request->filled('select')) {
            $target = $this->relatedModelFromRequest($parent, $request->input('select'));

            // per-item: eager-load relasi balik parent + tandai kolomnya.
            if ($parentRel = $target::$parentRelation ?? null) {
                $request->merge(['with' => \array_values(\array_unique([...($request->with ?? []), $parentRel]))]);
                $parentColumn = Str::snake($parentRel);
            }
        }

        $this->enforceSelectForGuardedLookup($request, $target);
        $includeGlobalWarehouse = $this->canLookupGlobalWarehouse($request, $target);
        $transferTargets        = $this->canLookupTransferTargets($request, $target);
        $request->attributes->set('includeGlobalBranchAuthorized', $includeGlobalWarehouse || $transferTargets);
        LookupGuard::authorizeAcrossBranches($request, $target);
        $columns       = $target::getColumns(1);
        $showedColumns = $request->columns ?? [];

        // Per-item: relasi parent kerap ber-`ignore:true` di configColumns (mis.
        // WorkOrderItem::workOrder) sehingga getColumns membuangnya. Re-inject entri
        // kolom relasi parent agar (a) tampil di metadata, dan (b) terlihat sbg
        // relasi visible oleh adaptive-select macro (collectRelation → eager-load
        // parent + SELECT FK). Tanpa ini, parentColumn ada tapi data parent null.
        if ($parentColumn && ! \in_array($parentColumn, \array_column($columns, 'name'), true)) {
            // nameOfFunction = relasi balik di model TARGET (child) menuju parent
            // (mis. WorkOrderItem::workOrder) — bukan $select (relasi parent→child).
            // adaptive-select memanggil $target->{$parentRel}() untuk ambil FK.
            // Ditambah sebagai entri daftar: kunci teks membuat JSON `columns` menjadi objek dan dialog SelectModel galat.
            $columns[] = [
                'name'           => $parentColumn,
                'type'           => 'relation',
                'typeRelation'   => 'basic',
                'nameOfFunction' => $parentRel,
                'related'        => $parent,
                'route'          => null,
                'sortable'       => false,
                'searchable'     => true,
                'show'           => true,
                'primaryKey'     => (new $parent)->getKeyName(),
                'titleTrans'     => (new $target)->translateKey
                    ? (new $target)->translateKey . '.columns.' . $parentColumn
                    : null,
                'columns' => [],
            ];
        }

        foreach ($columns as $key => $column) {
            // un-ignore kolom parent (per-item) walau ter-ignore di configColumns.
            if ($parentColumn && $column['name'] === $parentColumn) {
                $columns[$key]['show'] = true;
            }
            if (\count($showedColumns) > 0 && $column['name'] !== $parentColumn) {
                $columns[$key]['show'] = false;
                foreach ($showedColumns as $order => $showedCol) {
                    if ($column['name'] === $showedCol) {
                        $columns[$key]['show']  = true;
                        $columns[$key]['order'] = $order;
                        break;
                    }
                }
            }
        }

        // Kolom yang tidak boleh menyaring juga tidak ditawarkan di filter dan urutan tabel (`LookupFilterGate`).
        foreach ($columns as $key => $column) {
            if ($column['name'] !== $parentColumn && ! LookupFilterGate::allows($target, $column)) {
                $columns[$key]['searchable'] = false;
                $columns[$key]['sortable']   = false;
            }
        }

        // Tiga jalur filter (semua AND): baseFilters (tree LinkModel) + filters
        // ({root:{k,o,v,c}} native) di sini; fid/sort/paginate/submitable via macro.
        $query = $target::query();
        if ($includeGlobalWarehouse) {
            $query->withoutGlobalScope('branch');
        } elseif ($transferTargets) {
            $this->includeUsableBranches($query);
        }

        // Per-item: macro `dataTable` membangun ulang kolom via getColumns(1)
        // (mengabaikan re-inject di atas) sehingga adaptive-select tak tahu perlu
        // FK relasi parent yang ber-`ignore:true`. SELECT FK eksplisit di sini agar
        // belongsTo parent dapat di-resolve (addSelect akumulatif dgn macro).
        if ($parentColumn && isset($parentRel)) {
            $parentRelation = (new $target)->{$parentRel}();
            if ($parentRelation instanceof BelongsTo) {
                $targetTable = (new $target)->getTable();
                $query->addSelect("{$targetTable}.{$parentRelation->getForeignKeyName()}");
            }
        }

        if ($baseFilters = $request->baseFilters) {
            $this->applyLinkModelFilters($query, $baseFilters);
        }
        if ($filters = $request->filters) {
            (new FilterEvaluator($columns))->apply($query, $filters);
        }

        // Kata kunci pencarian bebas (`search`) — DITEMUKAN SAAT VERIFIKASI VISUAL
        // BROWSER (bukan asumsi requirements.md): endpoint ini (selectData, dipakai
        // SelectModel & Advance Search Dialog LinkModel) TIDAK PERNAH punya mekanisme
        // search teks bebas sama sekali — beda dari __invoke() (route "model", dropdown
        // biasa) yang punya. SelectModel tak pernah kirim `search` (murni FilterBuilder),
        // jadi gap ini baru kelihatan sekarang. Versi ringkas (bukan replikasi penuh
        // __invoke() yang menangani whereHas relasi bertingkat) — cari di kolom FLAT
        // (non-relasi) sumber templateLink saja, cukup utk kasus umum (mis. Country ':name').
        // $columns (dari $target::getColumns(1)) adalah LIST numerik (bukan keyed
        // by name) — lihat safeLookupColumns() yg juga membangun $byName sendiri
        // dgn cara sama. Dibutuhkan di sini (search) DAN di blok addSelect di bawah.
        $columnsByName = \array_column($columns, null, 'name');

        if ($search = \trim($this->searchTerm($request))) {
            $flatAttributes = \array_values(\array_filter(
                $this->templateLinkColumns($target),
                // Accessor (mis. `title` Warehouse) ada di metadata tetapi bukan kolom tabel.
                fn ($name) => ! \in_array($columnsByName[$name]['type'] ?? null, ['relation', 'relations'], true)
                    && SchemaColumnCache::hasColumn((new $target)->getTable(), $name),
            ));
            $words = \array_values(\array_filter(\explode(' ', $search), fn ($w) => \trim($w) !== ''));
            if ($flatAttributes !== [] && $words !== []) {
                $query->where(function (Builder $q) use ($words, $flatAttributes) {
                    foreach ($words as $word) {
                        $q->whereAny($flatAttributes, 'like', "%{$word}%");
                    }
                });
            }
        }

        // Kolom aman dihitung SEBELUM dataTable() dipanggil (beda dari urutan lama):
        // macro `dataTable` (DataTableScope::addDataTable) punya adaptive-select
        // SENDIRI berbasis cookie/`show` (App\Services\Core\DataTableColumnSelector::
        // safeColumnsFromVisible) — TIDAK tahu apa-apa soal `linkable`. Jadi kolom
        // `linkable` yang tak kebetulan `show:true`/ada di cookie TIDAK PERNAH masuk
        // SQL SELECT walau lolos `safeLookupColumns()` di bawah — filterRowColumns()
        // (setelah macro) cuma bisa memangkas kolom yang SUDAH ter-fetch, tak bisa
        // memunculkan kolom yang tak pernah di-SELECT. Maka saat `includeAllLinkable`,
        // kolom aman non-relasi di-addSelect EKSPLISIT di sini SEBELUM macro jalan —
        // additive (pola sama addSelect FK parentColumn di atas), macro tetap
        // menambah select-nya sendiri di atasnya tanpa konflik.
        $perm      = PermissionChecker::forUser($request);
        $requested = $parentColumn ? [...$showedColumns, $parentColumn] : $showedColumns;
        // `fields`: kolom yang dibutuhkan pemanggil tetapi tidak ditampilkan di tabel (mis. uraian baris). Aturan
        // kolom aman sama dengan `columns`; kolom relasi memakai notasi titik (mis. `items.quantity`).
        $requested     = [...$requested, ...\array_values(\array_filter((array) $request->input('fields', []), 'is_string'))];
        $relationPaths = $this->requestedRelationPaths($target, $request, $requested, $parentRel ?? null);
        $withPaths     = \array_map(fn (string $path) => \implode('.', \array_map(Str::snake(...), \explode('.', $path))), $relationPaths);
        // Jalur grup (linkmodel-grouping-search): level kandidat dari request/
        // default model. Kolom level masuk `requested` (diminta eksplisit) --
        // kolom skalar tetap wajib linkable/templateLink/forceSelect, relasi lolos
        // selama lolos visibleFor; semua level lalu disaring ke kolom aman
        // SEBELUM macro dijalankan (Requirement 3.1).
        $groupActive = LinkModelGroupGate::isActive($request);
        $groupLevels = $groupActive ? LinkModelGroupGate::candidateLevels($request, $target) : [];
        if ($groupLevels !== []) {
            $requested = [...$requested, ...\array_column($groupLevels, 'column')];
        }
        $includeAllLinkable = $request->boolean('includeAllLinkable');
        $safe               = $this->safeLookupColumns($target, $requested, $perm, \array_values(\array_unique(\array_map(fn (string $path) => Str::before($path, '.'), $withPaths))), $includeAllLinkable);
        $relModels          = $this->relatedModelMap($target);
        if ($groupActive) {
            $groupLevels = LinkModelGroupGate::apply($request, $groupLevels, $safe);
        }
        if ($parentColumn && isset($parentRel, $parent)) {
            $safe[$parentColumn]      = true;
            $relModels[$parentColumn] = $parent;
        }

        // Kolom skalar yang diminta eksplisit ikut di-SELECT dengan alasan yang sama.
        $selectNames = $includeAllLinkable ? \array_keys($safe) : \array_values(\array_intersect(\array_keys($safe), $requested));
        if ($selectNames !== []) {
            $targetTable = (new $target)->getTable();
            $extraSelect = [];
            foreach ($selectNames as $name) {
                // Relasi bukan kolom DB (ditangani `with`), ATRIBUT selalu-aman
                // (ALWAYS_ALLOWED_ATTRIBUTES) adalah computed/appended attribute
                // Eloquent (bukan kolom tabel) — keduanya bukan kandidat addSelect.
                if (\in_array($name, self::ALWAYS_ALLOWED_ATTRIBUTES, true)) {
                    continue;
                }
                // safeLookupColumns() SELALU menambah literal 'id' ke $safe
                // (fallback lama, dipakai filterRowColumns() memfilter array PHP
                // — aman walau 'id' bukan kolom asli). Model dgn PK bukan 'id'
                // (mis. Country PK-nya 'code') bikin 'id' jadi entri PHANTOM di
                // $safe yang TIDAK ada di $columnsByName sama sekali. addSelect()
                // cuma boleh pakai kolom yang BENAR ada di metadata skema.
                // Accessor di templateLink (mis. `title` Warehouse) ada di metadata tetapi bukan kolom tabel.
                if (! isset($columnsByName[$name]) || ! SchemaColumnCache::hasColumn($targetTable, $name)) {
                    continue;
                }
                $colType = $columnsByName[$name]['type'] ?? null;
                if (\in_array($colType, ['relation', 'relations'], true)) {
                    continue;
                }
                $extraSelect[] = "{$targetTable}.{$name}";
            }
            if ($extraSelect !== []) {
                $query->addSelect($extraSelect);
            }
        }

        // Batasi kolom tiap row paginate ke kolom aman (templateLink + columns∩linkable
        // − visibleFor gagal). `columns` (showedColumns) berperan sbg kolom diminta;
        // parentColumn (relasi balik per-item) selalu diizinkan agar tetap tampil.
        $reqFields = \array_values($requested);
        $filterRow = fn ($row) => $this->filterRowColumns(
            \is_array($row) ? $row : $row->toArray(),
            $safe,
            $relModels,
            $this->morphTypeMap($target),
            $perm,
            $reqFields,
            $withPaths,
        );
        $labelFilter = $this->groupLabelFilter($request, $groupLevels, $relModels, $perm);

        try {
            $result = $query->dataTable($request, $showedColumns);
        } catch (HttpResponseException $e) {
            // Request expand grup (`groupPath`): macro menjawab JSON langsung dan
            // MELEWATI penyaring kolom aman di bawah -- saring di sini (Requirement 3.2-3.3).
            if (! $groupActive || ! $request->has('groupPath')) {
                throw $e;
            }

            return response()->json(
                $this->filterGroupNodePayload(
                    \json_decode($e->getResponse()->getContent(), true) ?? [],
                    $filterRow,
                    $labelFilter,
                ),
                $e->getResponse()->getStatusCode(),
            );
        }

        $paginated = $result['data'];
        $groupMeta = $result['groupMeta'] ?? null;
        if ($relationPaths !== [] && $groupMeta === null && ($paginated instanceof LengthAwarePaginator || $paginated instanceof Model)) {
            // Macro hanya memuat kolom relasi yang tampil di tabel; relasi yang diminta dimuat ulang di sini, lalu
            // kolomnya disaring `filterRow`. Master yang sudah dihapus (barang, satuan) tetap ikut seperti di macro,
            // tetapi baris anak yang dihapus tidak.
            ($paginated instanceof Model ? $paginated : $paginated->getCollection())->load(\array_fill_keys($relationPaths, function ($relation): void {
                if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo
                    && \in_array(SoftDeletes::class, class_uses_recursive($relation->getRelated()), true)) {
                    $relation->withTrashed();
                }
            }));
        }
        if ($paginated instanceof Model) {
            // Ambil satu baris lewat `id`: kolomnya disaring sama dengan jalur daftar. Diperiksa lebih dulu karena
            // Eloquent Model juga punya method `through` (relasi), bukan pemetaan baris.
            $paginated = $filterRow($paginated);
        } elseif (\is_object($paginated) && \method_exists($paginated, 'through')) {
            $paginated->through($groupMeta !== null
                ? fn (array $descriptor) => $this->filterGroupDescriptor($descriptor, $labelFilter)
                : $filterRow);
        }

        $payload = [
            'model'               => $target,
            'route'               => Str::plural((new $target)->getNameClass()),
            'translateKey'        => (new $target)->translateKey ?? null,
            'columns'             => DataTableColumnPresenter::forFrontend($columns),
            'templateLinkColumns' => $this->templateLinkColumns($target),
            'parentColumn'        => $parentColumn,
            'data'                => $paginated,
        ];
        if ($request->boolean('groupTree')) {
            // Hanya default yang lolos gate kolom aman (nama kolom terlarang tak bocor).
            $payload['groupMeta']     = $groupMeta;
            $payload['defaultGroups'] = \array_values(\array_filter(
                $result['defaultGroups'] ?? [],
                fn (array $group) => isset($safe[$group['column']]),
            ));
        }

        return response()->json($payload);
    }

    public function columns(Request $request, string $model) {
        // if ($this->isInertiaRequest($request)) {
        //   abort(404);
        //   return;
        // }
        $model         = $this->modelFromRequest(str_replace('/', '\\', $model));
        $showedColumns = $request->columns ?? [];
        if ($request->filled('select')) {
            $model = $this->relatedModelFromRequest($model, $request->input('select'));
        }
        $columns = $model::getColumns(1);
        if (count($showedColumns) > 0) {
            foreach ($columns as $key => $column) {
                $columns[$key]['show'] = false;
                foreach ($showedColumns as $order => $showedCol) {
                    if ($column['name'] == $showedCol) {
                        $columns[$key]['show']  = true;
                        $columns[$key]['order'] = $order;
                        break;
                    }
                }
            }
        }

        // Requirement I (optimasi dashboard): response ini murni metadata
        // schema (getColumns()) — TIDAK ada gating PermissionChecker/visibleFor
        // sama sekali di method ini (beda dari __invoke()/selectData()), jadi
        // SAMA utk semua user & aman di-cache browser. max_age pendek (bukan
        // selama-lamanya) krn schema BISA berubah stlh deploy; opsi A (cache
        // module-level FE) sudah nutup dalam satu sesi SPA, ini nutup jarak
        // full-reload (F5) yang bikin cache module-level itu hilang.
        return response()->json([
            'model'   => $model,
            'route'   => Str::plural((new $model)->getNameClass()),
            'columns' => DataTableColumnPresenter::forFrontend($columns),
        ])->setCache(['private' => true, 'max_age' => 300]);
    }

    public function datatable(Request $request) {
        LookupGuard::activate($request);
        DataTableScope::assertRequestShape($request);
        $model         = $this->modelFromRequest($request->model);
        $showedColumns = $request->showedColumns;
        $this->enforceSelectForGuardedLookup($request, $model);
        $this->enforceSelectForDataTable($request, $model);
        // Endpoint ini tidak dipakai frontend dan mengirim baris utuh: relasi yang diminta bebas tidak dimuat, supaya
        // tidak menjadi jalan memutar ke data keuangan lewat model lain.
        $request->offsetUnset('with');
        $request->query->remove('with');

        return $model::dataTable($request, $showedColumns);
    }

    /**
     * Class dari request wajib model aplikasi; selain itu 422 sebelum ada yang di-instansiasi atau dipanggil.
     *
     * @return class-string<Model> nama kelas kanonik
     */
    private function modelFromRequest(mixed $model): string {
        abort_unless(\is_string($model) && \is_subclass_of($model, Model::class) && \method_exists($model, 'getColumns'), 422, 'Model class not found');

        return (new \ReflectionClass($model))->getName();
    }

    /**
     * Model anak dari relasi yang dideklarasikan (`select`); nama lain 422 tanpa dipanggil.
     *
     * @return class-string<Model>
     */
    private function relatedModelFromRequest(string $model, mixed $select): string {
        $related = LookupRelations::resolve($model, $select)['related'] ?? null;
        abort_unless($related !== null, 422, 'Relation does not exist');

        return $related;
    }

    /**
     * Log aktivitas tidak punya kolom cabang: batas cabangnya dihitung dari dokumen yang dicatat (lihat
     * `CommandBranchScope::constrainMorphed`), hanya di `LogController`. Lewat lookup generik ditolak 404.
     */
    private function rejectLogModel(string $model): void {
        abort_if(\is_a($model, Log::class, true), 404);
    }

    /**
     * Endpoint lookup generik (`model`, `model.selectData`, `model.datatable`) tidak memeriksa izin `select` model
     * sasaran; hanya kolom yang aman dikirim. Model sensitif (buku besar, jurnal, saldo akun, baris laporan, alokasi
     * pembayaran, kurs, konfigurasi posting, versi aturan pajak, catatan parity) memilih ikut serta lewat
     * `lookupRequiresSelectPermission()` agar lookup tanpa izin ditolak 403. Model anak tanpa entri izin sendiri
     * mengikuti izin model induk lewat `lookupPermissionModel()` (lihat `LookupGuard::allows`). Pengguna, Pemasok, dan Cabang
     * juga dijaga (keputusan pemilik produk 21 Desember 2026, lihat `LookupGuard::PICKER_CONSUMERS`).
     */
    private function enforceSelectForGuardedLookup(Request $request, string $model): void {
        $this->rejectLogModel($model);
        if (! LookupGuard::isPicker($model) && (! \class_exists($model) || ! \method_exists($model, 'lookupRequiresSelectPermission') || ! $model::lookupRequiresSelectPermission())) {
            return;
        }

        abort_unless(LookupGuard::allows($request, $model), 403);
    }

    /**
     * `model.datatable` mengirim semua kolom tampil tanpa penyaringan kolom lookup, jadi SEMUA model (data keuangan,
     * sumber laporan, maupun model non-keuangan) wajib izin `select` penuh: macro `dataTable` di sini tidak menerapkan
     * batas `only_creator`. Keputusan pemilik produk 11 Desember 2026 (butir E(2)): hanya endpoint ini yang diketatkan;
     * `model` dan `model.selectData` tetap opt-in (Q-P2-17, kecuali Pengguna, Pemasok, dan Cabang). Frontend tidak memakai endpoint ini.
     */
    private function enforceSelectForDataTable(Request $request, string $model): void {
        $permissionModel = \method_exists($model, 'lookupPermissionModel') ? $model::lookupPermissionModel() : $model;

        abort_unless(ReportAccess::canRead($request, $permissionModel), 403);
    }
}
