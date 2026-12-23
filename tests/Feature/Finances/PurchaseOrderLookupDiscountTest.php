<?php

namespace Tests\Feature\Finances;

use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** V-16: lookup PO pada form Purchase Invoice harus benar-benar mengembalikan diskon, kurs, dan catatan PO. */
class PurchaseOrderLookupDiscountTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    public function test_lookup_po_membawa_diskon_dan_kurs(): void {
        $this->setUpFinanceFixtures([PurchaseOrder::class]);
        // Tanpa factory: pemasok (tree) tidak bisa disiapkan bersama akun di SQLite, dan tidak dibutuhkan di sini.
        // FK ditunda sampai commit; transaksi test selalu di-rollback (disableForeignKeyConstraints tak berlaku dalam transaksi).
        DB::statement('PRAGMA defer_foreign_keys = ON');
        PurchaseOrder::withoutEvents(fn () => PurchaseOrder::forceCreate([
            'id'              => (string) Str::ulid(),
            'code'            => 'PO-0001',
            'date'            => now(),
            'supplier_id'     => (string) Str::ulid(),
            'created_by_id'   => $this->user->id,
            'discount_on'     => 'net_total',
            'discount_rate'   => 10,
            'discount_amount' => 150,
            'exchange_rate'   => 16000,
            'external_note'   => 'Catatan PO',
        ]));

        // `fields` diambil dari form asli, bukan disalin.
        preg_match('/<PurchaseOrderLinkModel.*?fields=\{\[(.*?)\]\}/s', file_get_contents(resource_path('js/Pages/Finances/PurchaseInvoice/Form.jsx')), $match);
        preg_match_all('/"([^"]+)"/', $match[1] ?? '', $fields);

        $response = $this->actingAs($this->user)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson('/model', [
            'model'  => PurchaseOrder::class,
            'fields' => $fields[1],
        ])->assertOk();

        $row = $response->json('data.0') ?? $response->json('0');

        $this->assertNotNull($row['id'] ?? null, 'Baris PO harus kembali.');
        $this->assertSame('net_total', $row['discount_on'] ?? null);
        $this->assertEquals(10, $row['discount_rate'] ?? null);
        $this->assertEquals(150, $row['discount_amount'] ?? null);
        $this->assertEquals(16000, $row['exchange_rate'] ?? null);
        $this->assertSame('Catatan PO', $row['external_note'] ?? null);
    }

    /** Sales Invoice memakai mekanisme yang sama: semua kolom header yang dibaca form harus boleh keluar dari lookup. */
    public function test_kolom_header_so_yang_dibaca_form_faktur_linkable(): void {
        $columns = collect(SalesOrder::getColumns())->keyBy('name');

        foreach (['discount_on', 'discount_rate', 'discount_amount', 'exchange_rate', 'external_note', 'is_rent'] as $field) {
            $this->assertTrue($columns[$field]['linkable'] ?? false, $field);
        }
    }
}
