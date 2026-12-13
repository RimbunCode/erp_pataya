<?php

namespace App\Services\Inventory\Fifo;

/**
 * Operasi murni atas `stocks.stock_queue` (daftar layer FIFO, entri: `quantity`, `rate`, dan penanda opsional seperti
 * `is_valuated`, `sle_id`, `receipt_item_id`). Tanpa akses basis data: pemanggil memegang kunci baris stok.
 *
 * Satu layer diidentifikasi oleh semua kuncinya selain `quantity` (`sameLayer`), sehingga potongan layer yang diambil
 * dapat dikembalikan ke layer asalnya dengan menjumlahkan kuantitas (`restore`, `returnTo`).
 */
final class StockQueue {
    private const float EPSILON = 0.000001;

    /**
     * Ambil `$quantity` mulai layer paling depan (FIFO), melewati `$offset` unit pertama (kuantitas disewakan). Pengambilan
     * boleh melintasi batas layer; layer yang habis dibuang, layer yang terpotong menyisakan sisanya di tempat yang sama.
     *
     * @param  list<array<string, mixed>>  $queue
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: float} [queue sisa, layer yang diambil (urut ambil), kuantitas yang tidak ditemukan di queue]
     */
    public static function pick(array $queue, float $quantity, float $offset = 0.0): array {
        $remaining = [];
        $picked    = [];
        $need      = $quantity;

        foreach ($queue as $layer) {
            $available = (float) $layer['quantity'];
            if ($available <= self::EPSILON) {
                continue;
            }

            if ($offset > self::EPSILON) {
                $skip = min($offset, $available);
                $offset -= $skip;
                if ($skip >= $available - self::EPSILON) {
                    $remaining[] = $layer;

                    continue;
                }

                $kept             = $layer;
                $kept['quantity'] = $skip;
                $remaining[]      = $kept;
                $available -= $skip;
                $layer['quantity'] = $available;
            }

            if ($need <= self::EPSILON) {
                $remaining[] = $layer;

                continue;
            }

            $take             = min($available, $need);
            $pick             = $layer;
            $pick['quantity'] = $take;
            $picked[]         = $pick;
            $need -= $take;

            if ($available - $take > self::EPSILON) {
                $left             = $layer;
                $left['quantity'] = $available - $take;
                $remaining[]      = $left;
            }
        }

        return [$remaining, $picked, max(0.0, $need)];
    }

    /**
     * Sisipkan layer yang diambil kembali ke posisi semula (pengiriman FIFO mengambil dari depan, sesudah `$offset` unit
     * yang disewakan). Potongan di batas digabung kembali dengan layer asalnya bila identitasnya sama.
     *
     * @param  list<array<string, mixed>>  $queue
     * @param  list<array<string, mixed>>  $layers
     * @return list<array<string, mixed>>
     */
    public static function restore(array $queue, array $layers, float $offset = 0.0): array {
        $layers = self::positive($layers);
        if ($layers === []) {
            return $queue;
        }

        $head = [];
        $tail = [];
        $skip = $offset;
        foreach ($queue as $layer) {
            $quantity = (float) $layer['quantity'];
            if ($skip <= self::EPSILON) {
                $tail[] = $layer;

                continue;
            }
            if ($quantity <= $skip + self::EPSILON) {
                $head[] = $layer;
                $skip -= $quantity;

                continue;
            }

            $before             = $layer;
            $before['quantity'] = $skip;
            $head[]             = $before;
            $after              = $layer;
            $after['quantity']  = $quantity - $skip;
            $tail[]             = $after;
            $skip               = 0.0;
        }

        $last = array_key_last($layers);
        if ($tail !== [] && self::sameLayer($layers[$last], $tail[0])) {
            $layers[$last]['quantity'] = (float) $layers[$last]['quantity'] + (float) $tail[0]['quantity'];
            array_shift($tail);
        }
        if ($head !== [] && self::sameLayer($head[array_key_last($head)], $layers[0])) {
            $head[array_key_last($head)]['quantity'] = (float) $head[array_key_last($head)]['quantity'] + (float) $layers[0]['quantity'];
            array_shift($layers);
        }

        return [...$head, ...$layers, ...$tail];
    }

    /**
     * Kembalikan kuantitas ke layer yang identitasnya sama (dipakai membalik retur Purchase Receipt yang mengurangi layer di
     * tempat). Layer yang sudah tidak ada (habis dan dibuang) disisipkan lagi di depan, sesudah `$offset` unit.
     *
     * @param  list<array<string, mixed>>  $queue
     * @param  list<array<string, mixed>>  $layers
     * @return list<array<string, mixed>>
     */
    public static function returnTo(array $queue, array $layers, float $offset = 0.0): array {
        $missing = [];
        foreach (self::positive($layers) as $layer) {
            $found = false;
            for ($i = \count($queue) - 1; $i >= 0; $i--) {
                if (self::sameLayer($queue[$i], $layer)) {
                    $queue[$i]['quantity'] = (float) $queue[$i]['quantity'] + (float) $layer['quantity'];
                    $found                 = true;

                    break;
                }
            }
            if (! $found) {
                $missing[] = $layer;
            }
        }

        return $missing === [] ? $queue : self::restore($queue, $missing, $offset);
    }

    /**
     * Keluarkan layer yang pernah ditambahkan di ujung belakang (retur Delivery Note menambah layer asal di akhir queue).
     * Pencarian dari belakang; tiap layer harus ada penuh. Kuantitas yang tidak ditemukan dikembalikan sebagai sisa.
     *
     * @param  list<array<string, mixed>>  $queue
     * @param  list<array<string, mixed>>  $layers
     * @return array{0: list<array<string, mixed>>, 1: float} [queue sisa, kuantitas yang tidak dapat dikeluarkan karena layer sudah terpakai]
     */
    public static function remove(array $queue, array $layers): array {
        $short = 0.0;
        foreach (array_reverse(self::positive($layers)) as $layer) {
            $need = (float) $layer['quantity'];
            for ($i = \count($queue) - 1; $i >= 0 && $need > self::EPSILON; $i--) {
                if (! self::sameLayer($queue[$i], $layer)) {
                    continue;
                }
                $take                  = min((float) $queue[$i]['quantity'], $need);
                $queue[$i]['quantity'] = (float) $queue[$i]['quantity'] - $take;
                $need -= $take;
            }
            $short += max(0.0, $need);
        }

        return [array_values(array_filter($queue, static fn (array $layer): bool => (float) $layer['quantity'] > self::EPSILON)), $short];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function sameLayer(array $a, array $b): bool {
        unset($a['quantity'], $b['quantity'], $a['origin_index'], $b['origin_index']);
        ksort($a);
        ksort($b);

        return $a == $b;
    }

    /**
     * Nilai layer (Σ rate x kuantitas).
     *
     * @param  list<array<string, mixed>>  $layers
     */
    public static function value(array $layers): float {
        return (float) array_sum(array_map(
            static fn (array $layer): float => (float) ($layer['rate'] ?? 0) * (float) ($layer['quantity'] ?? 0),
            $layers,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $layers
     * @return list<array<string, mixed>>
     */
    private static function positive(array $layers): array {
        return array_values(array_filter($layers, static fn (array $layer): bool => (float) $layer['quantity'] > self::EPSILON));
    }
}
