<?php

namespace App\Services\Core;

use Carbon\Carbon;

/**
 * Membersihkan & memvalidasi filter tree (mini-DSL FilterBuilder) SEBELUM
 * disimpan ke saved_filters. Mirror aturan kolom/operator/value-shape yang
 * dipakai App\Services\Core\FilterEvaluator (sumber kebenaran query) dan
 * resources/js/Components/Table/Filter/operators.js (frontend).
 *
 * Tugas:
 *   - Drop item dengan kolom/operator/value tidak valid (mirror evaluator).
 *   - Collapse/drop grup kosong (mirror collapseSingleChildGroups frontend).
 *   - Tidak mengubah/normalisasi nilai item yang valid (di luar scope).
 *
 * Grammar:
 *   tree  = { root: group } | group
 *   group = { k: "and"|"or", c: { <id>: group|item } }
 *   item  = { k: <column>, o: <operator>, v: <value> }
 *
 * @phpstan-type Node array<string,mixed>
 */
class FilterTreeCleaner {
    /**
     * Batas jumlah periode dalam satu filter `in`/`!in` date/datetime.
     */
    public const MAX_PERIOD_VALUES = 20;

    /**
     * Operator valid per type kolom (mirror FilterEvaluator::$operatorsByType
     * dan operators.js). set/!set universal ditambahkan di isOperatorValid().
     *
     * @var array<string,list<string>>
     */
    private array $operatorsByType = [
        'string'       => ['=', '!=', 'matches', '!matches', 'starts_with', 'ends_with', 'in', '!in'],
        'number'       => ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'],
        'currency'     => ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'],
        'numeric'      => ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'],
        'time'         => ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'],
        'date'         => ['in_period', '!in_period'],
        'datetime'     => ['in_period', '!in_period'],
        'boolean'      => ['=', '!='],
        'relation'     => ['=', '!=', 'in', '!in'],
        'formStatus'   => ['=', '!=', 'in', '!in'],
        'enum'         => ['=', '!=', 'in', '!in'],
        'relations'    => ['has', '!has', 'in', '!in', 'matches', '!matches'],
        'formStatuses' => ['has', '!has', 'in', '!in'],
        'progress'     => ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'],
        'attribute'    => ['matches', '!matches'],
    ];

    private FilterColumnResolver $resolver;

    /** @param array<string,array<string,mixed>> $columns hasil Model::getColumns(), keyed by name */
    public function __construct(private array $columns) {
        $this->resolver = new FilterColumnResolver($columns);
    }

    /**
     * Bersihkan tree: drop item invalid, collapse/drop grup kosong.
     * Mengembalikan tree bersih dengan bentuk { root: group }.
     *
     * @param  array<string,mixed>  $tree
     * @return array<string,mixed>
     */
    public function clean(array $tree): array {
        $root  = $tree['root'] ?? $tree;
        $clean = $this->isGroup($root)
            ? $this->cleanGroup($root)
            : ['k' => 'and', 'c' => []];

        return ['root' => $clean];
    }

    /**
     * Apakah ada minimal satu item valid tersisa setelah clean.
     *
     * @param  array<string,mixed>  $cleanedTree
     */
    public function hasValidItems(array $cleanedTree): bool {
        $root = $cleanedTree['root'] ?? $cleanedTree;

        return $this->countItems($root) > 0;
    }

    /**
     * Bersihkan group secara rekursif. Item gagal validasi di-drop; child
     * group yang kosong setelah clean di-drop; group single-child group
     * di-collapse (anak menggantikan dirinya).
     *
     * @param  array<string,mixed>  $group
     * @return array<string,mixed>
     */
    private function cleanGroup(array $group): array {
        $children   = (array) ($group['c'] ?? $group['children'] ?? []);
        $groupKey   = ($group['k'] ?? 'and') === 'or' ? 'or' : 'and';
        $cleanChild = [];

        foreach ($children as $id => $node) {
            if (! is_array($node)) {
                continue;
            }

            if ($this->isGroup($node)) {
                $cleaned = $this->cleanGroup($node);
                $entries = $cleaned['c'];

                if (count($entries) === 0) {
                    continue; // grup kosong → drop
                }

                if (count($entries) === 1) {
                    // collapse: pindahkan satu-satunya anak naik satu level
                    $cleanChild[(string) array_key_first($entries)] = reset($entries);

                    continue;
                }

                $cleanChild[(string) $id] = $cleaned;
            } elseif ($this->isValidItem($node)) {
                $cleanChild[(string) $id] = $node;
            }
        }

        return ['k' => $groupKey, 'c' => $cleanChild];
    }

    /**
     * Hitung jumlah item (non-group) dalam subtree.
     *
     * @param  array<string,mixed>  $node
     */
    private function countItems(array $node): int {
        if (! $this->isGroup($node)) {
            return 1;
        }

        $children = $node['c'] ?? $node['children'] ?? [];
        if (! is_array($children)) {
            return 0;
        }

        $count = 0;
        foreach ($children as $child) {
            if (is_array($child)) {
                $count += $this->countItems($child);
            }
        }

        return $count;
    }

    /**
     * Validasi satu item: kolom (whitelist + searchable), operator (whitelist),
     * dan value-shape (structural + type-check).
     *
     * @param  array<string,mixed>  $item
     */
    private function isValidItem(array $item): bool {
        $key = $item['k'] ?? null;
        $op  = $item['o'] ?? null;

        if (! is_string($key) || ! is_string($op) || $key === '' || $op === '') {
            return false;
        }

        $column = $this->resolveColumn($key, $item['v'] ?? null);
        if ($column === null || ($column['searchable'] ?? true) === false) {
            return false;
        }
        if (! $this->isOperatorValid($column, $op, $item['v'] ?? null)) {
            return false;
        }

        return $this->isValueShapeValid($column, $op, $item['v'] ?? null);
    }

    /**
     * Validasi bentuk value sesuai (type kolom, operator). Mirror valueInput
     * di operators.js / ValueField.
     *
     * @param  array<string,mixed>  $column
     */
    private function isValueShapeValid(array $column, string $op, mixed $value): bool {
        // set/!set: tidak butuh value.
        if (in_array($op, ['set', '!set'], true)) {
            return true;
        }

        $type   = $column['type'] ?? 'string';
        $negate = $op !== '!=' && str_starts_with($op, '!');
        $base   = $negate ? substr($op, 1) : $op;

        // Column-ref mode (paling awal): value = { kind: "column", ref: ... }
        if (is_array($value) && ($value['kind'] ?? null) === 'column') {
            // in_period/set/!set tidak valid di mode column
            if (in_array($base, ['in_period', 'set'], true)) {
                return false;
            }
            $refs = $value['ref'] ?? null;
            $refs = is_array($refs) ? $refs : ($refs !== null ? [$refs] : []);
            if (empty($refs)) {
                return false;
            }
            // Resolve & type-compat tiap ref
            $validRefs = $this->resolveRefsForColumnMode($refs, $type);
            if (empty($validRefs)) {
                return false;
            }
            // Jumlah ref sesuai operator
            $required = match ($base) {
                'in'      => null, // ≥1
                'between' => 2,
                default   => 1,
            };
            if ($required !== null) {
                return count($validRefs) === $required;
            }

            return count($validRefs) >= 1;
        }

        // Relasi
        if ($type === 'relation') {
            return $base === 'in'
                ? count($this->idList($value)) >= 1
                : $this->hasId($value);
        }
        if ($type === 'relations') {
            // matches/!matches = teks bebas (cocok ke kolom template anak), bukan daftar id.
            return $base === 'matches'
                ? $this->isFilled($value)
                : count($this->idList($value)) >= 1;
        }

        // Period (date/datetime): SATU objek periode (Kondisi apa pun) ATAU
        // DAFTAR periode "Pada" -- bentuk `v` yang membedakan (Revisi 16).
        if ($base === 'in_period') {
            return is_array($value) && array_is_list($value)
                ? $this->isPeriodListValid($value)
                : $this->isPeriodValid($value);
        }

        // Between (number/currency/time)
        if ($base === 'between') {
            if (! is_array($value) || count($value) !== 2) {
                return false;
            }
            [$a, $b] = array_values($value);
            if (! $this->isFilled($a) || ! $this->isFilled($b)) {
                return false;
            }

            return $type === 'time'
                ? $this->isTime($a) && $this->isTime($b)
                : $this->isNumeric($a) && $this->isNumeric($b);
        }

        // has (formStatuses: validasi sebagai list ≥1)
        if ($base === 'has') {
            return count($this->scalarList($value)) >= 1;
        }

        // In (semua type list)
        if ($base === 'in') {
            return count($this->scalarList($value)) >= 1;
        }

        // has (relations) sudah ditangani di atas; sisanya skalar.
        if ($type === 'boolean') {
            return true; // checkbox; default false valid
        }

        return match ($type) {
            'number', 'currency', 'numeric', 'progress' => $this->isNumeric($value),
            'time'                                      => $this->isTime($value),
            default                                     => $this->isFilled($value),
        };
    }

    // ---- Value-shape helpers --------------------------------------------

    private function isFilled(mixed $v): bool {
        if ($v === null) {
            return false;
        }
        if (is_array($v)) {
            return count($v) > 0;
        }

        return trim((string) $v) !== '';
    }

    private function isNumeric(mixed $v): bool {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return false;
        }

        return is_numeric($v);
    }

    private function isTime(mixed $v): bool {
        return is_string($v) && preg_match('/^\d{2}:\d{2}$/', $v) === 1;
    }

    private function hasId(mixed $v): bool {
        return is_array($v) && isset($v['id']) && $v['id'] !== null && $v['id'] !== '';
    }

    /**
     * Daftar value objek ber-id yang terisi.
     *
     * @return list<mixed>
     */
    private function idList(mixed $value): array {
        if (! is_array($value)) {
            return [];
        }
        // single { id }
        if ($this->hasId($value)) {
            return [$value];
        }

        return array_values(array_filter(
            $value,
            fn ($v) => is_array($v) && isset($v['id']) && $v['id'] !== null && $v['id'] !== '',
        ));
    }

    /**
     * Daftar nilai skalar non-kosong (mirror FilterEvaluator::toList).
     *
     * @return list<mixed>
     */
    private function scalarList(mixed $value): array {
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($v) => $v !== null && $v !== ''));
        }
        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
        }

        return $value === null ? [] : [$value];
    }

    /**
     * Validasi struktur period (mirror filterValidation.js dateselector &
     * FilterEvaluator::applyPeriod).
     */
    private function isPeriodValid(mixed $value): bool {
        if (! is_array($value) || empty($value['period']) || empty($value['operator'])) {
            return false;
        }

        $operator = (string) $value['operator'];
        $isRange  = $operator === 'between' || $operator === 'not-between';

        if ($value['period'] === 'day') {
            if (empty($value['startDate']) || ! $this->isDate($value['startDate'])) {
                return false;
            }

            return ! $isRange || (! empty($value['endDate']) && $this->isDate($value['endDate']));
        }

        // Non-day: butuh year (single atau rangeStart/rangeEnd).
        $startYear = $value['rangeStart']['year'] ?? $value['year'] ?? null;
        if ($startYear === null) {
            return false;
        }
        if ($isRange && ($value['rangeEnd']['year'] ?? $value['year'] ?? null) === null) {
            return false;
        }

        return true;
    }

    /**
     * Daftar periode untuk `in_period`/`!in_period`: list 1..MAX_PERIOD_VALUES,
     * tiap elemen periode valid dengan sub-operator SELALU `is` (multi-select
     * hanya untuk kondisi "Pada").
     */
    private function isPeriodListValid(mixed $value): bool {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        $count = count($value);
        if ($count < 1 || $count > self::MAX_PERIOD_VALUES) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_array($item) || ($item['operator'] ?? null) !== 'is' || ! $this->isPeriodValid($item)) {
                return false;
            }
        }

        return true;
    }

    private function isDate(mixed $v): bool {
        if (! is_string($v) && ! is_numeric($v)) {
            return false;
        }
        try {
            Carbon::parse((string) $v);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ---- Column / operator resolution (mirror FilterEvaluator) -----------

    private function isOperatorValid(array $column, string $op, mixed $value = null): bool {
        $isColumnMode = is_array($value) && ($value['kind'] ?? null) === 'column';

        if (! $isColumnMode && in_array($op, ['set', '!set'], true)) {
            return true;
        }

        $type    = $column['type'] ?? 'string';
        $allowed = $this->operatorsByType[$type] ?? [];

        if (in_array($op, $allowed, true)) {
            return true;
        }

        // Mode column: date/datetime menerima operator komparasi penuh
        if ($isColumnMode && in_array($type, ['date', 'datetime'], true)) {
            $columnOps = ['=', '!=', '>', '>=', '<', '<=', 'in', '!in', 'between', '!between'];

            return in_array($op, $columnOps, true);
        }

        return false;
    }

    /**
     * Resolusi kolom (dukung dot-notation relasi) dengan lazy-load kolom anak
     * relasi via FilterColumnResolver. `$value` dipakai untuk relasi morph.
     *
     * @return array<string,mixed>|null
     */
    private function resolveColumn(string $key, mixed $value = null): ?array {
        return $this->resolver->resolve($key, $value);
    }

    /**
     * Resolve kolom ref untuk mode column (dukung dot-notation).
     *
     * @return array<string,mixed>|null
     */
    private function resolveRefColumn(string $key): ?array {
        return $this->resolver->resolve($key);
    }

    /**
     * Resolve & validasi daftar ref untuk mode column.
     * Mengembalikan hanya ref yang valid (ter-resolve, searchable, type-compat).
     *
     * @param  list<mixed>  $refs
     * @return list<array<string,mixed>>
     */
    private function resolveRefsForColumnMode(array $refs, string $leftType): array {
        $validRefs = [];
        foreach ($refs as $ref) {
            if (! is_string($ref) || $ref === '') {
                continue;
            }
            $col = $this->resolveRefColumn($ref);
            if ($col === null) {
                continue;
            }
            if (($col['searchable'] ?? true) === false) {
                continue;
            }
            $rightType = $col['type'] ?? 'string';
            if (! $this->isTypeCompatible($leftType, $rightType)) {
                continue;
            }
            $validRefs[] = $col;
        }

        return $validRefs;
    }

    /**
     * Cek kompatibilitas type kolom kiri & kanan untuk mode column.
     */
    private function isTypeCompatible(string $leftType, string $rightType): bool {
        $categorize = function (string $type): string {
            return match ($type) {
                'number', 'currency', 'numeric' => 'numeric',
                'string'                        => 'string',
                'date', 'datetime'              => 'date',
                'time'                          => 'time',
                'boolean'                       => 'boolean',
                'relation', 'relations'         => 'relation',
                'formStatus', 'formStatuses'    => 'status',
                'enum'                          => 'enum',
                default                         => $type,
            };
        };

        return $categorize($leftType) === $categorize($rightType);
    }

    private function isGroup(mixed $node): bool {
        return is_array($node) && (isset($node['c']) || isset($node['children']));
    }
}
