<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use Brick\Math\BigDecimal;
use stdClass;

/**
 * Memotong pohon akun menjadi pohon per bagian laporan (Finance Fase 5, Task 5.1-5.2).
 *
 * Tiap nilai akun dihitung tepat sekali, pada bagian akun itu sendiri. Akun induk tampil pada bagiannya bila ada
 * turunannya di bagian itu; turunan yang bagiannya berbeda naik menjadi akar (atau anak leluhur yang sebagian) di
 * bagiannya sendiri. Satu pengecualian: induk tanpa nilai sendiri yang seluruh turunannya Harga Pokok Penjualan ikut
 * pindah ke bagian itu, supaya tidak tertinggal kosong di Pendapatan.
 *
 * Akun yang sudah dihapus tampil selama dirinya atau turunannya punya nilai. Bagian "belum terklasifikasi" hanya memuat
 * akun yang punya nilai.
 */
final class SectionTree {
    /** @var list<array<string, mixed>> */
    private array $roots = [];

    /**
     * @param  array<string, stdClass>  $accounts  id => akun, urut tampil
     * @param  array<string, string|null>  $sections  id => bagian; null = bukan akun laporan ini
     * @param  array<string, list<BigDecimal>>  $values  id => saldo mentah (debit - kredit) per kolom; hanya akun bernilai
     */
    public function __construct(
        private readonly array $accounts,
        private readonly array $sections,
        private readonly array $values,
        private readonly bool $onlyActive,
        private readonly int $columns,
    ) {
        $children = [];
        $rootIds  = [];
        foreach ($accounts as $id => $account) {
            if ($account->parent_id !== null && $account->parent_id !== $account->id && isset($accounts[$account->parent_id])) {
                $children[$account->parent_id][] = (string) $id;
            } else {
                $rootIds[] = (string) $id;
            }
        }

        // Akar dulu; akun yang tidak tercapai (rantai induk melingkar) tetap dimunculkan sebagai akar.
        $visited = [];
        foreach ([...$rootIds, ...array_map('strval', array_keys($accounts))] as $id) {
            if (! isset($visited[$id])) {
                $this->roots[] = $this->analyse($id, $children, $visited);
            }
        }
    }

    /**
     * @return list<array{account: stdClass, total: list<BigDecimal>, own: list<BigDecimal>|null, children: list<array<string, mixed>>}>
     */
    public function section(string $section): array {
        $nodes = [];
        foreach ($this->roots as $root) {
            array_push($nodes, ...$this->extract($root, $section));
        }

        return $nodes;
    }

    /**
     * @return list<BigDecimal> kolom bernilai nol
     */
    public function zero(): array {
        return array_fill(0, $this->columns, AccountBalanceBucket::amount(null));
    }

    /**
     * @param  array<string, list<string>>  $children
     * @param  array<string, bool>  $visited
     * @return array{id: string, member: bool, home: string|null, found: array<string, bool>, children: list<array<string, mixed>>}
     */
    private function analyse(string $id, array $children, array &$visited): array {
        $visited[$id] = true;
        $nodes        = [];
        $below        = [];
        foreach ($children[$id] ?? [] as $childId) {
            if (isset($visited[$childId])) {
                continue;
            }
            $child   = $this->analyse($childId, $children, $visited);
            $nodes[] = $child;
            $below += $child['found'];
        }

        $section  = $this->sections[$id] ?? null;
        $hasValue = isset($this->values[$id]);
        $listed   = $section !== null
            && ($hasValue || (! $this->onlyActive && $this->accounts[$id]->deleted_at === null && ! StatementSection::isUnclassified($section)));
        // Anggota: punya nilai sendiri, atau tidak membawahi apa pun dan memang didaftar. Selain itu hanya wadah.
        $member = $section !== null && ($hasValue || ($below === [] && $listed));
        $home   = $section !== null && ! $member && array_keys($below) === [StatementSection::COGS] ? StatementSection::COGS : $section;

        return [
            'id'       => $id,
            'member'   => $member,
            'home'     => $home,
            'found'    => $below + ($member ? [$section => true] : []),
            'children' => $nodes,
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<array<string, mixed>> node itu bila tampil pada bagian ini, selain itu turunannya yang tampil
     */
    private function extract(array $node, string $section): array {
        $children = [];
        foreach ($node['children'] as $child) {
            array_push($children, ...$this->extract($child, $section));
        }

        $isOwner = $node['member'] && $node['home'] === $section;
        if (! $isOwner && ! (! $node['member'] && $node['home'] === $section && isset($node['found'][$section]))) {
            return $children;
        }

        $own   = $isOwner ? ($this->values[$node['id']] ?? null) : null;
        $total = $own ?? $this->zero();
        foreach ($children as $child) {
            foreach ($child['total'] as $column => $amount) {
                $total[$column] = $total[$column]->plus($amount);
            }
        }

        return [[
            'account'  => $this->accounts[$node['id']],
            'total'    => $total,
            'own'      => $children === [] ? null : $own,
            'children' => $children,
        ]];
    }
}
