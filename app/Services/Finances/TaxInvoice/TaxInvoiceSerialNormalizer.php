<?php

namespace App\Services\Finances\TaxInvoice;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Merapikan nomor Faktur Pajak lama yang tersimpan dengan titik, strip, atau spasi menjadi angka saja (keputusan pemilik
 * produk 18 Desember 2026), sama dengan hasil `TaxInvoiceRules::normalizeSerial`.
 *
 * Idempoten. Baris yang bila dirapikan akan bentrok dengan nomor lain pada dokumen yang berbeda atau pada tabel yang sama
 * (kunci unik) TIDAK diubah dan dilaporkan; tidak ada nomor yang ditimpa. Baris tanpa satu pun angka juga dilewati.
 * Ditulis lewat query builder (tanpa event model, `updated_at` tidak berubah).
 */
class TaxInvoiceSerialNormalizer {
    /**
     * Tabel dan kolom nomor (kolom harus termasuk `TaxInvoiceRules::SERIAL_COLUMNS`), kolom pemilik dokumen, dan ruang
     * nama keunikan (Faktur Pajak keluaran: kolom faktur dan riwayat sekaligus).
     *
     * @var list<array{table: string, column: string, owner: string, scope: string}>
     */
    public const TARGETS = [
        ['table' => 'sales_invoices', 'column' => 'tax_invoice_serial_number', 'owner' => 'id', 'scope' => 'sales'],
        ['table' => 'sales_invoice_tax_invoices', 'column' => 'serial_number', 'owner' => 'sales_invoice_id', 'scope' => 'sales'],
        ['table' => 'purchase_invoices', 'column' => 'tax_invoice_serial_number', 'owner' => 'id', 'scope' => 'purchase'],
    ];

    /**
     * @return array{changes: list<array{table: string, column: string, id: string, from: string, to: string}>, conflicts: list<array{table: string, id: string, from: string, to: string, reason: string}>, empty: list<array{table: string, id: string, from: string}>, invalid: list<array{table: string, id: string, from: string}>}
     */
    public function analyze(): array {
        /** @var array<string, list<array{table: string, id: string, owner: string, from: string, to: string}>> $groups */
        $groups  = [];
        $empty   = [];
        $invalid = [];

        foreach (self::TARGETS as $target) {
            foreach (DB::table($target['table'])->whereNotNull($target['column'])->get(['id', $target['column'] . ' as serial', $target['owner'] . ' as owner']) as $row) {
                $from = (string) $row->serial;
                // Hanya titik, strip, dan spasi yang dibuang; karakter lain (huruf dll.) dilaporkan, bukan dibuang diam-diam.
                if (preg_match('/[^\d.\-\s]/', $from) === 1) {
                    $invalid[] = ['table' => $target['table'], 'id' => (string) $row->id, 'from' => $from];

                    continue;
                }
                $to = (string) preg_replace('/\D/', '', $from);
                if ($to === '') {
                    $empty[] = ['table' => $target['table'], 'id' => (string) $row->id, 'from' => $from];

                    continue;
                }
                $groups[$target['scope'] . '|' . $to][] = ['table' => $target['table'], 'column' => $target['column'], 'id' => (string) $row->id, 'owner' => (string) $row->owner, 'from' => $from, 'to' => $to];
            }
        }

        $changes   = [];
        $conflicts = [];
        foreach ($groups as $rows) {
            $owners     = array_unique(array_column($rows, 'owner'));
            $perTable   = array_count_values(array_column($rows, 'table'));
            $conflicted = \count($owners) > 1 || max($perTable) > 1;

            foreach ($rows as $row) {
                if ($row['from'] === $row['to']) {
                    continue;
                }
                if ($conflicted) {
                    $conflicts[] = ['table' => $row['table'], 'id' => $row['id'], 'from' => $row['from'], 'to' => $row['to'], 'reason' => \count($owners) > 1 ? 'nomor yang sama dimiliki dokumen lain' : 'nomor yang sama ada pada baris lain di tabel yang sama'];

                    continue;
                }
                $changes[] = ['table' => $row['table'], 'column' => $row['column'], 'id' => $row['id'], 'from' => $row['from'], 'to' => $row['to']];
            }
        }

        return ['changes' => $changes, 'conflicts' => $conflicts, 'empty' => $empty, 'invalid' => $invalid];
    }

    /**
     * @param  list<array{table: string, column: string, id: string, from: string, to: string}>  $changes
     */
    public function apply(array $changes): ?int {
        $written = 0;

        try {
            DB::transaction(function () use ($changes, &$written): void {
                foreach ($changes as $change) {
                    $written += DB::table($change['table'])->where('id', $change['id'])->where($change['column'], $change['from'])->update([$change['column'] => $change['to']]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Ada nomor yang diterbitkan di sela analisis dan penulisan: seluruh transaksi dibatalkan, perintah diulang.
            return null;
        }

        return $written;
    }
}
