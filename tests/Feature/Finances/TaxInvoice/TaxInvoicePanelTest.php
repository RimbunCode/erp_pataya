<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoicePanel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue (hasil review I-1 dan M-1): prop `taxInvoice` menampilkan hari yang dicatat (zona perusahaan
 * Asia/Jakarta, zona simpan UTC) dan tidak menawarkan "Catat pengganti" bila faktur sasarannya di cabang yang tidak terjangkau.
 */
class TaxInvoicePanelTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_the_purchase_panel_shows_the_recorded_day_and_resaving_it_does_not_shift_the_date(): void {
        $invoice = $this->taxPurchaseInvoice();
        $url     = route('purchaseInvoices.taxInvoice.record', $invoice);
        $payload = ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => '010.000-26.00000101', 'tax_invoice_date' => '2026-11-20'];

        $this->taxHttp(PurchaseInvoice::class, ['record_tax_invoice'])->postJson($url, $payload)->assertRedirect();
        $stored = $this->taxColumns('purchase_invoices', $invoice->id)['tax_invoice_date'];
        $this->assertSame('2026-11-19 17:00:00', $stored, 'Awal hari 20 November Asia/Jakarta dalam UTC.');

        $panel = app(TaxInvoicePanel::class)->forPurchase($invoice->fresh());
        $this->assertSame('2026-11-20', $panel['active']['tax_invoice_date']);

        // Dialog mengisi awal dengan tanggal panel; menyimpan ulang dengan nomor baru tidak boleh menggeser tanggal.
        $again = [...$payload, 'tax_invoice_serial_number' => '010.000-26.00000102', 'tax_invoice_date' => $panel['active']['tax_invoice_date']];
        $this->taxHttp(PurchaseInvoice::class, ['record_tax_invoice'])->postJson($url, $again)->assertRedirect();

        $this->assertSame($stored, $this->taxColumns('purchase_invoices', $invoice->id)['tax_invoice_date']);
        $this->assertSame('2026-11-20', app(TaxInvoicePanel::class)->forPurchase($invoice->fresh())['active']['tax_invoice_date']);
    }

    public function test_the_sales_panel_shows_the_recorded_day_from_the_history(): void {
        $invoice = $this->taxSalesInvoice();
        $this->actingAs($this->user);
        app(SalesInvoiceTaxInvoiceService::class)->record($invoice, '01', '010.000-26.00000001', '2026-12-05');

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice']);
        $panel = app(TaxInvoicePanel::class)->forSales($invoice->fresh());

        $this->assertSame('2026-12-05', $panel['active']['tax_invoice_date']);
        $this->assertSame('2026-12-05', $panel['history'][0]['tax_invoice_date']);
    }

    public function test_replace_is_not_offered_when_the_amend_source_is_in_an_unreachable_branch(): void {
        [$limited, $own, $other] = $this->limitedTaxUser();
        $original                = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $this->seedActiveTaxInvoice($original, '010.000-26.00000001');
        $original->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $original->fresh()->amend();
        DB::table('sales_invoices')->where('id', $revision->id)->update([
            'branch_id' => $own->id, 'status' => json_encode([FormStatus::UNPAID->value]), 'submitted_at' => '2026-12-02 09:00:00',
        ]);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id);
        $panel = app(TaxInvoicePanel::class)->forSales(SalesInvoice::query()->findOrFail($revision->id));

        $this->assertTrue($panel['can_record'], 'Faktur sendiri tetap boleh dicatat normal.');
        $this->assertFalse($panel['can_replace']);
        $this->assertNull($panel['replace_target']);
    }

    public function test_replace_is_offered_to_a_branch_limited_user_when_source_and_revision_are_in_their_branch(): void {
        [$limited, $own] = $this->limitedTaxUser();
        $original        = $this->taxSalesInvoice(['branch_id' => $own->id]);
        $this->seedActiveTaxInvoice($original, '010.000-26.00000001');
        $original->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $original->fresh()->amend();
        DB::table('sales_invoices')->where('id', $revision->id)->update([
            'branch_id' => $own->id, 'status' => json_encode([FormStatus::UNPAID->value]), 'submitted_at' => '2026-12-02 09:00:00',
        ]);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id);
        $panel = app(TaxInvoicePanel::class)->forSales(SalesInvoice::query()->findOrFail($revision->id));

        $this->assertTrue($panel['can_replace']);
        $this->assertSame('010.000-26.00000001', $panel['replace_target']['serial_number']);
    }

    public function test_the_panel_gives_the_replace_date_bounds_from_the_replaced_tax_invoice(): void {
        $invoice = $this->taxSalesInvoice();
        $this->seedActiveTaxInvoice($invoice, '010.000-26.00000001');

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice']);
        $panel = app(TaxInvoicePanel::class)->forSales($invoice->fresh());

        $this->assertTrue($panel['can_replace']);
        $this->assertSame('2026-12-05', $panel['replace_min_date']);
        $this->assertSame($panel['max_date'], $panel['replace_default_date']);
    }

    public function test_replace_is_offered_when_the_amend_source_is_reachable(): void {
        $original = $this->taxSalesInvoice();
        $this->seedActiveTaxInvoice($original, '010.000-26.00000001');
        $original->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $original->fresh()->amend();
        DB::table('sales_invoices')->where('id', $revision->id)->update(['status' => json_encode([FormStatus::UNPAID->value]), 'submitted_at' => '2026-12-02 09:00:00']);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice']);
        $panel = app(TaxInvoicePanel::class)->forSales(SalesInvoice::query()->findOrFail($revision->id));

        $this->assertTrue($panel['can_replace']);
        $this->assertSame('010.000-26.00000001', $panel['replace_target']['serial_number']);
        $this->assertSame('2026-12-05', $panel['replace_min_date']);
    }
}
