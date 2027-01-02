<?php

namespace App\Http\Requests\Finances\Rules;

use App\Enums\FormStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Core\Setting\CurrencyMatcher;
use App\Services\Finances\Tax\InvoiceItemTaxLines;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validasi retur invoice (Sales/Purchase):
 * - invoice yang diretur harus sudah di-approve (bukan draft/pending/dibatalkan/retur);
 * - tiap baris retur wajib menunjuk baris asal (`return_against_item_id`) milik invoice itu;
 * - sumber baris (SO/PO item, item, asset, satuan) harus sama dengan baris asal;
 * - total kuantitas retur per baris asal tidak boleh melebihi `quantity − returned_quantity`;
 * - pelanggan/pemasok dan mata uang retur sama dengan faktur asal (`validateOrigin`, `assertBoundToOrigin`);
 * - harga baris tidak melebihi harga baris asal, dan nilai bersih (sesudah diskon) per unit saat submit/approve juga
 *   tidak (QA SAL-3, PUR-11). Lebih rendah tetap boleh.
 *
 * Pengecekan sisa diulang saat approve (`assertRemainingOnApprove`) di bawah lock.
 */
final class ReturnAgainstItemRules {
    /** Status invoice yang sudah di-approve dan boleh diretur. */
    private const array RETURNABLE_STATUSES = [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID];

    /** Kolom tautan baris faktur ke pesanan; tautan penerimaan dibalik dari baris asal (`reverseReceiptBilling`). */
    private const array SOURCE_LINKS = ['sales_order_item_id', 'purchase_order_item_id'];

    /**
     * Baris retur mewarisi tautan baris asal yang tidak dikirim klien, supaya angka pesanan dan penerimaan asal tetap
     * dibalik. Nilai yang terkirim dibiarkan; `validate()` yang menolak bila berbeda.
     *
     * @param  array<int|string,mixed>  $rows  payload `items`
     * @param  array<string,string>  $links  path field baris payload => kolom baris asal
     * @return array<int|string,mixed>
     */
    public static function inheritLinks(array $rows, mixed $returnAgainstId, string $itemsTable, string $documentKey, array $links): array {
        $sourceIds = array_filter(array_map(static fn (mixed $row): mixed => data_get($row, 'return_against_item_id'), $rows), is_string(...));
        if (! \is_string($returnAgainstId) || $sourceIds === []) {
            return $rows;
        }

        $sources = DB::table($itemsTable)
            ->where($documentKey, $returnAgainstId)
            ->whereIn('id', array_unique($sourceIds))
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('id');
        foreach ($sourceIds as $index => $sourceId) {
            $source = $sources->get($sourceId);
            foreach ($links as $path => $column) {
                if (isset($source->{$column}) && blank(data_get($rows[$index], $path))) {
                    data_set($rows[$index], $path, $source->{$column});
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<int|string,mixed>  $rows  payload `items`
     * @param  string  $itemsTable  mis. `sales_invoice_items`
     * @param  string  $documentKey  FK baris ke invoice, mis. `sales_invoice_id`
     * @param  string  $documentsTable  mis. `sales_invoices`
     * @param  array<string,string>  $bind  path field baris payload => kolom baris asal yang harus sama
     */
    public static function validate(Validator $validator, array $rows, ?string $returnAgainstId, string $itemsTable, string $documentKey, string $documentsTable = '', array $bind = []): void {
        $sourceIds = [];
        foreach ($rows as $index => $row) {
            $sourceId = $row['return_against_item_id'] ?? null;
            if (blank($returnAgainstId)) {
                if (filled($sourceId)) {
                    $validator->errors()->add("items.{$index}.return_against_item_id", __('finances/returnAgainst.not_a_return'));
                }

                continue;
            }
            if (blank($sourceId)) {
                $validator->errors()->add("items.{$index}.return_against_item_id", __('finances/returnAgainst.source_required'));

                continue;
            }
            $sourceIds[$index] = $sourceId;
        }

        if ($returnAgainstId !== null && $returnAgainstId !== '' && $documentsTable !== '' && ! self::isReturnable($documentsTable, $returnAgainstId)) {
            $validator->errors()->add('return_against.id', __('finances/returnAgainst.invoice_not_returnable'));
        }

        if ($sourceIds === []) {
            return;
        }

        $sources = DB::table($itemsTable)
            ->whereIn('id', array_unique($sourceIds))
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('id');

        $requested = [];
        foreach ($sourceIds as $index => $sourceId) {
            $source = $sources->get($sourceId);
            if (! $source || $source->{$documentKey} !== $returnAgainstId) {
                $validator->errors()->add("items.{$index}.return_against_item_id", __('finances/returnAgainst.item_not_in_invoice'));

                continue;
            }

            foreach ($bind as $path => $column) {
                $value = data_get($rows[$index], $path);
                if (filled($value) && $value !== ($source->{$column} ?? null)) {
                    $validator->errors()->add("items.{$index}.{$path}", __('finances/returnAgainst.row_mismatch'));
                }
            }

            $requested[$sourceId] = ($requested[$sourceId] ?? 0) + (float) ($rows[$index]['quantity'] ?? 0);
            $remaining            = (float) $source->quantity - (float) $source->returned_quantity;
            if ($requested[$sourceId] > $remaining + 0.0001) {
                $validator->errors()->add("items.{$index}.quantity", __('finances/returnAgainst.quantity_exceeds_remaining', ['max' => $remaining]));
            }
        }
    }

    /**
     * Retur terikat faktur asal, pada payload: pihak, mata uang, dan harga per baris.
     *
     * @param  array<int|string,mixed>  $rows  payload `items`
     * @param  string  $partyColumn  `customer_id` atau `supplier_id`
     * @param  string  $partyField  nama field payload, mis. `customer`
     * @param  string  $priceColumn  `price` atau `rate`
     */
    public static function validateOrigin(Validator $validator, ?string $originId, string $documentsTable, string $itemsTable, array $rows, string $partyColumn, string $partyField, ?string $partyId, ?string $currency, string $priceColumn): void {
        if (blank($originId)) {
            return;
        }
        $origin = DB::table($documentsTable)->where('id', $originId)->first([$partyColumn, 'currency_code']);
        if ($origin === null) {
            return;
        }

        if (self::otherParty($origin->{$partyColumn}, $partyId)) {
            $validator->errors()->add("{$partyField}.id", __('finances/returnAgainst.party_mismatch'));
        }
        if (! app(CurrencyMatcher::class)->same($origin->currency_code, $currency)) {
            $validator->errors()->add('currency.code', __('finances/returnAgainst.currency_mismatch'));
        }

        $prices = DB::table($itemsTable)
            ->whereIn('id', array_filter(array_column($rows, 'return_against_item_id')))
            ->pluck($priceColumn, 'id');
        foreach ($rows as $index => $row) {
            $source = $prices[$row['return_against_item_id'] ?? ''] ?? null;
            if ($source !== null && (float) ($row[$priceColumn] ?? 0) > (float) $source + 0.0001) {
                $validator->errors()->add("items.{$index}.{$priceColumn}", __('finances/returnAgainst.price_exceeds_source', ['max' => (float) $source]));
            }
        }
    }

    /**
     * Sama, atas baris tersimpan saat submit dan approve: draft lama tidak melewati aturan request, dan diskon atau pajak
     * asal yang diubah di retur baru terlihat di sini. Pajak dibandingkan menurut jenisnya, bukan nilainya, karena tarif
     * retur mengikuti tanggal retur.
     *
     * @param  SalesInvoice|PurchaseInvoice  $return
     *
     * @throws ValidationException
     */
    public static function assertBoundToOrigin(Model $return, string $partyColumn): void {
        $originId = $return->getAttribute('return_against_id');
        if ($originId === null) {
            return;
        }
        $origin = DB::table($return->getTable())->where('id', $originId)->first([$partyColumn, 'currency_code']);
        if ($origin === null) {
            return;
        }

        if (self::otherParty($origin->{$partyColumn}, $return->getAttribute($partyColumn))) {
            throw ValidationException::withMessages(['status' => __('finances/returnAgainst.party_mismatch')]);
        }
        if (! app(CurrencyMatcher::class)->same($origin->currency_code, $return->getAttribute('currency_code'))) {
            throw ValidationException::withMessages(['status' => __('finances/returnAgainst.currency_mismatch')]);
        }

        $rows = $return->items()->with('taxLines')->whereNotNull('return_against_item_id')->get();
        if ($rows->isEmpty()) {
            return;
        }
        $sources = $rows->first()->newQuery()->with('taxLines')->whereKey($rows->pluck('return_against_item_id'))->get()->keyBy('id');
        // Sisa pembulatan alokasi diskon header: dua satuan terkecil mata uang.
        $minorUnit = DB::table('currencies')->where('code', $return->getAttribute('currency_code'))->value('minor_unit');
        $tolerance = 2 * 10 ** -(int) ($minorUnit ?? 2);
        $taxesOf   = static fn (object $line): array => collect(InvoiceItemTaxLines::of($line))->pluck('tax_id')->sort()->values()->all();

        foreach ($rows as $row) {
            $source = $sources->get($row->return_against_item_id);
            if ($source === null) {
                continue;
            }
            // Draft lama tanpa tautan pesanan tidak membalik angka pesanannya; simpan ulang mengisinya.
            foreach (self::SOURCE_LINKS as $link) {
                $expected = $source->getAttributes()[$link] ?? null;
                if ($expected !== null && strcasecmp((string) ($row->getAttributes()[$link] ?? ''), (string) $expected) !== 0) {
                    throw ValidationException::withMessages(['items' => __('finances/returnAgainst.row_mismatch')]);
                }
            }
            if ((float) $source->quantity <= 0) {
                continue;
            }
            if ($taxesOf($row) !== $taxesOf($source)) {
                throw ValidationException::withMessages(['items' => __('finances/returnAgainst.tax_mismatch')]);
            }
            $limit = ((float) $source->basic_amount - (float) $source->discount_amount) * (float) $row->quantity / (float) $source->quantity;
            if ((float) $row->basic_amount - (float) $row->discount_amount > $limit + $tolerance) {
                throw ValidationException::withMessages(['items' => __('finances/returnAgainst.value_exceeds_source', ['max' => round($limit, 2)])]);
            }
        }
    }

    /** Faktur asal tanpa pihak (data lama) tidak membatasi. */
    private static function otherParty(?string $originParty, ?string $party): bool {
        return $originParty !== null && strcasecmp($originParty, (string) $party) !== 0;
    }

    /**
     * Cek ulang saat approve (di dalam transaksi): kunci baris asal lalu pastikan sisa masih
     * cukup, supaya dua retur pending tidak sama-sama lolos dari batas.
     *
     * @throws ValidationException
     */
    public static function assertRemainingOnApprove(string $itemsTable, string $sourceId, float $quantity): void {
        $source    = DB::table($itemsTable)->where('id', $sourceId)->lockForUpdate()->first(['quantity', 'returned_quantity']);
        $remaining = $source ? (float) $source->quantity - (float) $source->returned_quantity : 0.0;

        if ($quantity > $remaining + 0.0001) {
            throw ValidationException::withMessages([
                'items' => __('finances/returnAgainst.quantity_exceeds_remaining', ['max' => $remaining]),
            ]);
        }
    }

    private static function isReturnable(string $documentsTable, string $id): bool {
        $query = DB::table($documentsTable)
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->whereNull('canceled_at')
            ->whereNull('return_against_id');

        return $query->where(function ($status): void {
            foreach (self::RETURNABLE_STATUSES as $allowed) {
                $status->orWhereJsonContains('status', $allowed->value);
            }
        })->exists();
    }
}
