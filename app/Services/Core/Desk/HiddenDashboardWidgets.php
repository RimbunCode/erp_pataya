<?php

namespace App\Services\Core\Desk;

use App\Models\DashboardWidget;
use Illuminate\Support\Collection;

/**
 * Letak widget yang disembunyikan dari pengguna yang menyimpan dasbor (kartu/chart atas model sumber yang tidak boleh
 * dipakainya, SEC-18).
 *
 * Penyimpanan dasbor menghapus lalu membuat ulang semua widget yang terlihat, sehingga section lama mendapat id baru.
 * Widget tersembunyi tidak dihapus; di sini letaknya direkam sebelum penghapusan lalu dipasang lagi ke section hasil
 * pembuatan ulang (dipetakan lewat `ref`, yang untuk widget lama sama dengan id lamanya) pada urutan yang sama
 * terhadap widget di sekitarnya. Bila section lamanya dibuang pengguna, widget itu dipindah ke tingkat atas.
 */
final class HiddenDashboardWidgets {
    /**
     * Rekam letak widget tersembunyi sebelum widget lain dihapus. Penanda letak ("jangkar") adalah saudara terlihat
     * di depannya, dari yang terdekat; kosong bila widget itu yang pertama di antara saudaranya.
     *
     * @param  Collection<int, DashboardWidget>  $existing  semua widget dasbor saat ini
     * @param  list<string>  $hiddenIds
     * @return list<array{id: string, parent_id: ?string, anchors: list<string>}>
     */
    public static function snapshot(Collection $existing, array $hiddenIds): array {
        $hidden     = \array_flip($hiddenIds);
        $placements = [];

        foreach ($existing->groupBy(fn (DashboardWidget $widget) => $widget->parent_id ?? '') as $siblings) {
            $anchors = [];
            foreach ($siblings->sortBy('order') as $widget) {
                if (isset($hidden[$widget->id])) {
                    $placements[] = ['id' => $widget->id, 'parent_id' => $widget->parent_id, 'anchors' => $anchors];

                    continue;
                }
                \array_unshift($anchors, $widget->id);
            }
        }

        return $placements;
    }

    /**
     * Pasang kembali widget tersembunyi setelah widget terlihat dibuat ulang, lalu normalkan urutan tiap kelompok
     * saudara yang menerima widget tersembunyi.
     *
     * @param  list<array{id: string, parent_id: ?string, anchors: list<string>}>  $placements  hasil `snapshot`
     * @param  list<array{id: string, ref: ?string, type: string, parent_id: ?string, order: int}>  $created  widget baru
     */
    public static function restore(array $placements, array $created): void {
        if ($placements === []) {
            return;
        }

        $byRef = [];
        foreach ($created as $row) {
            if (! empty($row['ref'])) {
                $byRef[$row['ref']] = $row;
            }
        }

        // Per kelompok saudara (kunci '' = tingkat atas): di awal, setelah jangkar tertentu, atau di akhir
        // (di akhir hanya untuk widget yang section lamanya dibuang pengguna).
        $groups   = [];
        $parentOf = [];
        foreach ($placements as $placement) {
            $parent = $placement['parent_id'] === null ? null : self::mappedSection($byRef, $placement['parent_id']);
            $intact = $placement['parent_id'] === null || $parent !== null;
            $key    = $parent ?? '';

            $parentOf[$placement['id']] = $parent;
            $groups[$key]['head'] ??= [];
            $groups[$key]['after'] ??= [];
            $groups[$key]['tail'] ??= [];

            // Jangkar terdekat yang masih ada di kelompok yang sama; bila semuanya sudah tidak ada, widget ini menjadi
            // yang pertama (semua yang di depannya sudah dibuang pengguna).
            $anchorRow = null;
            foreach ($intact ? $placement['anchors'] : [] as $anchorId) {
                $candidate = $byRef[$anchorId] ?? null;
                if ($candidate !== null && $candidate['parent_id'] === $parent) {
                    $anchorRow = $candidate;

                    break;
                }
            }

            if (! $intact) {
                $groups[$key]['tail'][] = $placement['id'];
            } elseif ($anchorRow === null) {
                $groups[$key]['head'][] = $placement['id'];
            } else {
                $groups[$key]['after'][$anchorRow['id']][] = $placement['id'];
            }
        }

        foreach ($groups as $key => $group) {
            $siblings = \collect($created)
                ->filter(fn (array $row) => ($row['parent_id'] ?? '') === (string) $key)
                ->sortBy('order');

            $ids = $group['head'];
            foreach ($siblings as $row) {
                $ids[] = $row['id'];
                \array_push($ids, ...($group['after'][$row['id']] ?? []));
            }
            \array_push($ids, ...$group['tail']);

            foreach ($ids as $position => $id) {
                $attributes = ['order' => $position];
                if (\array_key_exists($id, $parentOf)) {
                    $attributes['parent_id'] = $parentOf[$id];
                }
                DashboardWidget::query()->whereKey($id)->update($attributes);
            }
        }
    }

    /**
     * Id section baru untuk section lama `$oldParentId`; null bila section itu tidak dikirim ulang, atau barisnya
     * bukan section di tingkat atas.
     *
     * @param  array<string, array{id: string, ref: ?string, type: string, parent_id: ?string, order: int}>  $byRef
     */
    private static function mappedSection(array $byRef, string $oldParentId): ?string {
        $row = $byRef[$oldParentId] ?? null;

        return $row !== null && $row['type'] === 'section' && $row['parent_id'] === null ? $row['id'] : null;
    }
}
