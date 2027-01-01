<?php

namespace App\Services\Finances\Tax;

use App\Services\Core\EffectiveLines;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Retur yang menghabiskan sisa qty sebuah baris faktur asal memakai pajak asal dikurangi pajak retur sebelumnya, supaya
 * jumlah seluruh retur sama persis dengan faktur asal (pembulatan tiap retur bisa selisih satu sen).
 */
final class ReturnTaxResidual {
    /**
     * Menulis ulang baris pajak dan agregat item retur terakhir. Hanya retur yang sudah berlaku yang dihitung.
     *
     * @param  Collection<int, Model>  $items  item retur yang sudah tersimpan dan sudah dihitung `InvoiceItemTaxCalculator`
     * @param  string  $parent  relasi header item, `salesInvoice` atau `purchaseInvoice`
     * @param  string  $documentColumn  kolom header pada item, mis. `sales_invoice_id`
     * @return array{tax: float, withholding: float} selisih yang ditambahkan ke total dokumen
     */
    public static function apply(Collection $items, string $parent, string $documentColumn, int $minorUnit): array {
        $delta = ['tax' => 0.0, 'withholding' => 0.0];

        foreach ($items->whereNotNull('return_against_item_id')->groupBy('return_against_item_id') as $sourceId => $rows) {
            $source = $rows->first()->newQuery()->with('taxLines')->find($sourceId);
            if ($source === null) {
                continue;
            }

            $others = $source->newQuery()
                ->where('return_against_item_id', $sourceId)
                ->where($documentColumn, '!=', $rows->first()->{$documentColumn})
                ->with([$parent, 'taxLines'])
                ->get()
                ->filter(fn (Model $row): bool => EffectiveLines::inEffect($row->{$parent}));

            $returned = $others->concat($rows)->sum(
                fn (Model $row): float => (float) $row->quantity * (float) ($row->conversion_factor ?: 1) / (float) ($source->conversion_factor ?: 1),
            );
            if ($returned < (float) $source->quantity - 0.000001) {
                continue;
            }

            // Selisih lebih besar dari pembulatan (harga atau diskon retur diubah) tidak dipaksakan.
            $tolerance = ($others->count() + $rows->count()) * 10 ** -$minorUnit + 0.000001;
            $last      = $rows->last();
            $last->load('taxLines');
            $earlier = $others->concat($rows->slice(0, -1)->each->load('taxLines'));

            foreach ($last->taxLines as $line) {
                $origin = $source->taxLines->firstWhere('tax_id', $line->tax_id);
                if ($origin === null) {
                    continue;
                }
                foreach (['tax' => 'tax_amount', 'withholding' => 'withholding_amount'] as $key => $column) {
                    $used = $earlier->sum(fn (Model $row): float => (float) $row->taxLines->firstWhere('tax_id', $line->tax_id)?->{$column});
                    $diff = round((float) $origin->{$column} - $used - (float) $line->{$column}, $minorUnit);
                    if (abs($diff) < 10 ** -$minorUnit / 2 || abs($diff) > $tolerance) {
                        continue;
                    }
                    $line->{$column} = round((float) $line->{$column} + $diff, $minorUnit);
                    $last->{$column} = round((float) $last->{$column} + $diff, 6);
                    if ($column === 'tax_amount' && \array_key_exists('amount', $last->getAttributes())) {
                        $last->amount = round((float) $last->amount + $diff, 6);
                    }
                    $delta[$key] += $diff;
                }
                $line->save();
            }

            if (method_exists($last, 'markAmountsComputed')) {
                $last->markAmountsComputed();
            }
            $last->save();
        }

        return $delta;
    }
}
