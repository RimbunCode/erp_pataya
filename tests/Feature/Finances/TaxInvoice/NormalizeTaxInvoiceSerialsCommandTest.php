<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoice\TaxInvoiceSerialNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Perintah satu kali `finance:normalize-tax-invoice-serials`: nomor lama bertitik/strip/spasi menjadi angka saja,
 * idempoten, bawaan hanya laporan, dan baris yang bentrok dilewati serta dilaporkan.
 */
class NormalizeTaxInvoiceSerialsCommandTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    private function serialOf(string $table, string $id, string $column = 'tax_invoice_serial_number'): ?string {
        return DB::table($table)->where('id', $id)->value($column);
    }

    private function history(string $invoiceId, string $serial): string {
        $id = (string) Str::ulid();
        DB::table('sales_invoice_tax_invoices')->insert([
            'id'               => $id, 'sales_invoice_id' => $invoiceId, 'serial_number' => $serial, 'transaction_code' => '01',
            'tax_invoice_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_bawaan_hanya_melaporkan_dan_force_menulis_secara_idempoten(): void {
        $sales    = $this->taxSalesInvoice();
        $purchase = $this->taxPurchaseInvoice();
        DB::table('sales_invoices')->where('id', $sales->id)->update(['tax_invoice_serial_number' => '010.000-26.00000201']);
        DB::table('purchase_invoices')->where('id', $purchase->id)->update(['tax_invoice_serial_number' => '010 000-26 00000202']);
        $historyId = $this->history($sales->id, '010.000-26.00000201');

        $this->artisan('finance:normalize-tax-invoice-serials')->expectsOutputToContain('akan dirapikan: 3')->assertSuccessful();
        $this->assertSame('010.000-26.00000201', $this->serialOf('sales_invoices', $sales->id));

        $this->artisan('finance:normalize-tax-invoice-serials', ['--force' => true])->assertSuccessful();
        $this->assertSame('0100002600000201', $this->serialOf('sales_invoices', $sales->id));
        $this->assertSame('0100002600000201', $this->serialOf('sales_invoice_tax_invoices', $historyId, 'serial_number'));
        $this->assertSame('0100002600000202', $this->serialOf('purchase_invoices', $purchase->id));

        $this->artisan('finance:normalize-tax-invoice-serials', ['--force' => true])->expectsOutputToContain('akan dirapikan: 0')->assertSuccessful();
    }

    public function test_baris_yang_bentrok_dilewati_dan_dilaporkan_tanpa_menimpa(): void {
        $first  = $this->taxSalesInvoice();
        $second = $this->taxSalesInvoice();
        $third  = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $first->id)->update(['tax_invoice_serial_number' => '010.000-26.00000301']);
        DB::table('sales_invoices')->where('id', $second->id)->update(['tax_invoice_serial_number' => '0100002600000301']);
        DB::table('sales_invoices')->where('id', $third->id)->update(['tax_invoice_serial_number' => '010.000-26.00000302']);

        $this->artisan('finance:normalize-tax-invoice-serials', ['--force' => true])
            ->expectsOutputToContain('dilewati karena bentrok: 1')
            ->expectsOutputToContain('nomor yang sama dimiliki dokumen lain')
            ->assertSuccessful();

        $this->assertSame('010.000-26.00000301', $this->serialOf('sales_invoices', $first->id));
        $this->assertSame('0100002600000301', $this->serialOf('sales_invoices', $second->id));
        $this->assertSame('0100002600000302', $this->serialOf('sales_invoices', $third->id));
    }

    public function test_nomor_tanpa_angka_dilewati_dan_dilaporkan(): void {
        $sales = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $sales->id)->update(['tax_invoice_serial_number' => '..--']);

        $this->artisan('finance:normalize-tax-invoice-serials', ['--force' => true])->expectsOutputToContain('tanpa angka (dilewati): 1')->assertSuccessful();

        $this->assertSame('..--', $this->serialOf('sales_invoices', $sales->id));
    }

    public function test_nomor_berisi_karakter_lain_dilewati_dan_dilaporkan(): void {
        $sales = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $sales->id)->update(['tax_invoice_serial_number' => '010.000-26.0000A401']);

        $this->artisan('finance:normalize-tax-invoice-serials', ['--force' => true])->expectsOutputToContain('(dilewati): 1')->assertSuccessful();

        $this->assertSame('010.000-26.0000A401', $this->serialOf('sales_invoices', $sales->id));
    }

    public function test_pelanggaran_kunci_unik_saat_menulis_membatalkan_transaksi_dan_meminta_ulang(): void {
        $first  = $this->taxSalesInvoice();
        $second = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $first->id)->update(['tax_invoice_serial_number' => '010.000']);
        DB::table('sales_invoices')->where('id', $second->id)->update(['tax_invoice_serial_number' => '010000']);

        $result = app(TaxInvoiceSerialNormalizer::class)->apply([
            ['table' => 'sales_invoices', 'column' => 'tax_invoice_serial_number', 'id' => $first->id, 'from' => '010.000', 'to' => '010000'],
        ]);

        $this->assertNull($result);
        $this->assertSame('010.000', $this->serialOf('sales_invoices', $first->id));
    }

    public function test_pembanding_nomor_ikut_membuang_spasi(): void {
        $sales = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $sales->id)->update(['tax_invoice_serial_number' => '010 000-26.0000']);

        $query = DB::table('sales_invoices');
        TaxInvoiceRules::whereSerialIs($query, 'tax_invoice_serial_number', '010000260000');

        $this->assertSame(1, $query->count());
    }
}
