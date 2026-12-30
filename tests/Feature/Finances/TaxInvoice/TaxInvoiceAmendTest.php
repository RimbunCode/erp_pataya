<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Core\Log;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue, Requirement 4 dan 8 (Task 1.5, 1.6): amend Sales Invoice tidak membawa Faktur Pajak
 * dan tidak mengganti otomatis; pengganti dicatat manual pada revisi dan menunjuk Faktur Pajak aktif faktur asal.
 */
class TaxInvoiceAmendTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    private function serial(int $n): string {
        return sprintf('01000026%08d', $n);
    }

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    private function recorded(SalesInvoice $invoice, int $n): SalesInvoice {
        app(SalesInvoiceTaxInvoiceService::class)->record($invoice, '01', $this->serial($n), '2026-12-05');

        return $invoice->fresh();
    }

    /**
     * Revisi hasil amend yang sudah disetujui (draft hasil amend dinaikkan ke UNPAID seperti faktur terbit).
     */
    private function approvedRevision(SalesInvoice $source): SalesInvoice {
        $source->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $source->amend();
        DB::table('sales_invoices')->where('id', $revision->id)->update(['status' => json_encode([FormStatus::UNPAID->value]), 'submitted_at' => '2026-12-02 09:00:00']);

        return $revision->fresh();
    }

    private function replace(SalesInvoice $invoice, int $n): TestResponse {
        return $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.replace', $invoice), [
            'tax_invoice_transaction_code' => '01',
            'tax_invoice_serial_number'    => $this->serial($n),
            'tax_invoice_date'             => '2026-12-08',
            'reason'                       => 'Amend di Coretax',
        ]);
    }

    public function test_amending_does_not_carry_the_tax_invoice_columns_or_the_history_and_does_not_replace_anything(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $before   = $this->taxColumns('sales_invoices', $original->id);

        $original->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $original->amend();

        $this->assertTaxColumnsEmpty('sales_invoices', $revision->id);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $revision->id)->count());
        $this->assertSame($before, $this->taxColumns('sales_invoices', $original->id), 'Faktur asal tidak berubah.');
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status, 'Tidak ada penggantian otomatis.');
        $this->assertSame(1, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_a_replacement_recorded_on_the_revision_replaces_the_active_tax_invoice_of_the_original(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $revision = $this->approvedRevision($original);

        $this->replace($revision, 2)->assertRedirect();

        $old = SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole();
        $new = SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $revision->id)->sole();
        $this->assertSame('replaced', $old->status);
        $this->assertSame('replacement', $new->kind);
        $this->assertSame($old->id, $new->replaces_id);
        $this->assertSame($this->serial(2), $revision->fresh()->tax_invoice_serial_number);
        $this->assertNull($original->fresh()->tax_invoice_serial_number, 'Kolom faktur asal dikosongkan: satu Faktur Pajak aktif per rantai.');
        $this->assertSame($this->serial(1), $old->serial_number, 'Nomor lama tetap di riwayat.');

        $this->assertSame(1, Log::query()->where('loggable_id', $original->id)->where('action', 'tax_invoice_replaced')->count());
        $this->assertSame(1, Log::query()->where('loggable_id', $revision->id)->where('action', 'tax_invoice_replaced')->count());
    }

    public function test_the_replacement_date_on_a_revision_is_bounded_by_the_tax_invoice_of_the_original(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $revision = $this->approvedRevision($original);
        $payload  = fn (string $day) => [
            'tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => $this->serial(2), 'tax_invoice_date' => $day,
        ];

        $response = $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.replace', $revision), $payload('2026-12-04'))
            ->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
        $this->assertSame(__('finances/taxInvoice.errors.date_before_replaced', ['date' => '2026-12-05']), $response->json('errors.tax_invoice_date.0'));
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.replace', $revision), $payload('2026-12-05'))->assertRedirect();
        $this->assertSame('replaced', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
    }

    public function test_the_chain_original_then_revision_one_then_revision_two_follows_the_latest_active_tax_invoice(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $first    = $this->approvedRevision($original);
        $this->replace($first, 2)->assertRedirect();

        $second = $this->approvedRevision($first);
        $this->assertSame($original->id, $second->amended_from_id, 'Rantai amend datar: selalu menunjuk akar.');
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $second->id)->count());
        $this->replace($second, 3)->assertRedirect();

        $byInvoice = fn (SalesInvoice $invoice) => SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $invoice->id)->sole();
        $this->assertSame('replaced', $byInvoice($original)->status);
        $this->assertSame('replaced', $byInvoice($first)->status);
        $this->assertSame('active', $byInvoice($second)->status);
        $this->assertSame($byInvoice($first)->id, $byInvoice($second)->replaces_id);
        $this->assertNull($original->fresh()->tax_invoice_serial_number);
        $this->assertNull($first->fresh()->tax_invoice_serial_number);
        $this->assertSame($this->serial(3), $second->fresh()->tax_invoice_serial_number);
        $this->assertSame(1, SalesInvoice::query()->whereIn('id', [$original->id, $first->id, $second->id])->whereNotNull('tax_invoice_serial_number')->count());
    }

    public function test_a_revision_without_any_active_tax_invoice_in_its_chain_has_nothing_to_replace(): void {
        $original = $this->taxSalesInvoice();
        $revision = $this->approvedRevision($original);

        $this->replace($revision, 2)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_when_the_chain_holds_more_than_one_active_tax_invoice_the_replacement_is_refused(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $first    = $this->approvedRevision($original);
        // Keadaan tidak wajar (dua revisi lebih awal sama-sama aktif): tidak boleh menebak yang mana yang diganti.
        DB::table('sales_invoice_tax_invoices')->insert([
            'id'               => (string) Str::ulid(), 'sales_invoice_id' => $first->id, 'serial_number' => $this->serial(9), 'transaction_code' => '01',
            'tax_invoice_date' => '2026-12-05', 'kind' => 'normal', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $second = $this->approvedRevision($first);

        $this->replace($second, 3)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $second->id)->count());
        $this->assertSame(2, SalesInvoiceTaxInvoice::query()->where('status', 'active')->count());
    }

    public function test_a_revision_may_also_record_a_normal_tax_invoice_without_touching_the_original(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $revision = $this->approvedRevision($original);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.record', $revision), [
            'tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => $this->serial(2), 'tax_invoice_date' => '2026-12-08',
        ])->assertRedirect();

        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
        $this->assertSame($this->serial(1), $original->fresh()->tax_invoice_serial_number);
    }

    public function test_the_panel_prop_offers_the_replacement_target_on_the_revision(): void {
        $original = $this->recorded($this->taxSalesInvoice(), 1);
        $revision = $this->approvedRevision($original);

        $this->actingAs($this->user);
        $target = app(SalesInvoiceTaxInvoiceService::class)->replacementTarget($revision);

        $this->assertSame($this->serial(1), $target['entry']->serial_number);
        $this->assertSame($original->id, $target['invoice']->id);
        $this->assertFalse($target['ambiguous']);
    }
}
