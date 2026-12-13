<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 13 Desember 2026: faktur yang sudah diposting tidak boleh diubah lewat update biasa.
 * Hanya faktur berstatus draft yang boleh diubah; selain itu ditolak 422 sebelum data apa pun berubah.
 */
class InvoiceUpdateDraftGuardTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();
        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class]);

        $this->app->bind(SalesInvoiceRequest::class, GuardPermissiveSalesInvoiceRequest::class);
        $this->app->bind(PurchaseInvoiceRequest::class, GuardPermissivePurchaseInvoiceRequest::class);
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function nonDraftStatuses(): array {
        return [
            'submitted'     => [[FormStatus::SUBMITTED->value]],
            'approved'      => [[FormStatus::APPROVED->value]],
            'canceled'      => [[FormStatus::CANCELED->value]],
            'need approval' => [[FormStatus::NEED_APPROVAL->value]],
            'rejected'      => [[FormStatus::REJECTED->value]],
            'unpaid'        => [[FormStatus::SUBMITTED->value, FormStatus::UNPAID->value]],
            'paid'          => [[FormStatus::SUBMITTED->value, FormStatus::PAID->value]],
        ];
    }

    /**
     * @param  list<string>  $status
     */
    private function invoice(string $table, array $status, string $partyColumn, string $partyId): string {
        $id = (string) Str::ulid();
        DB::table($table)->insert([
            'id'            => $id,
            'code'          => $id,
            'date'          => '2026-01-15',
            'status'        => json_encode($status),
            $partyColumn    => $partyId,
            'created_by_id' => $this->user->id,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendPut(string $route, string $id, array $payload): TestResponse {
        return $this->sendRequest($route, $id, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendRequest(string $route, string $id, array $payload): TestResponse {
        $models      = [SalesInvoice::class, PurchaseInvoice::class];
        $permissions = [];
        foreach ($models as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true]]]];
        }
        foreach (Route::getRoutes() as $r) {
            $r->flushController();
        }

        return $this->withCredentials()
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($this->user)
            ->json('PUT', route($route, $id), $payload);
    }

    private function customer(): string {
        return $this->makeCustomerId();
    }

    private function supplier(): string {
        return $this->makeSupplierId();
    }

    /**
     * @param  list<string>  $status
     */
    #[DataProvider('nonDraftStatuses')]
    public function test_a_non_draft_sales_invoice_cannot_be_changed_through_the_regular_update(array $status): void {
        $original = $this->customer();
        $other    = $this->customer();
        $id       = $this->invoice('sales_invoices', $status, 'customer_id', $original);

        $response = $this->sendPut('salesInvoices.update', $id, ['date' => '2026-02-20', 'customer' => ['id' => $other], 'items' => [], 'payment_schedules' => []]);

        $response->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('A Sales Invoice that has been submitted cannot be changed.', $response->json('errors.status.0'));
        $row = DB::table('sales_invoices')->where('id', $id)->first();
        $this->assertSame($original, $row->customer_id);
        $this->assertStringStartsWith('2026-01-15', (string) $row->date);
        $this->assertSame($status, json_decode($row->status, true));
    }

    /**
     * @param  list<string>  $status
     */
    #[DataProvider('nonDraftStatuses')]
    public function test_a_non_draft_purchase_invoice_cannot_be_changed_through_the_regular_update(array $status): void {
        $original = $this->supplier();
        $other    = $this->supplier();
        $id       = $this->invoice('purchase_invoices', $status, 'supplier_id', $original);

        $response = $this->sendPut('purchaseInvoices.update', $id, ['date' => '2026-02-20', 'supplier' => ['id' => $other], 'purchase_order' => ['id' => null], 'items' => [], 'payment_schedules' => []]);

        $response->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('A Purchase Invoice that has been submitted cannot be changed.', $response->json('errors.status.0'));
        $row = DB::table('purchase_invoices')->where('id', $id)->first();
        $this->assertSame($original, $row->supplier_id);
        $this->assertStringStartsWith('2026-01-15', (string) $row->date);
        $this->assertSame($status, json_decode($row->status, true));
    }

    public function test_a_draft_sales_invoice_is_actually_changed_by_the_update(): void {
        $original = $this->customer();
        $other    = $this->customer();
        $id       = $this->invoice('sales_invoices', [FormStatus::DRAFT->value], 'customer_id', $original);

        $response = $this->sendPut('salesInvoices.update', $id, ['date' => '2026-02-20', 'customer' => ['id' => $other], 'customer_branch' => ['id' => null], 'items' => [], 'payment_schedules' => []]);

        $response->assertRedirect();
        $row = DB::table('sales_invoices')->where('id', $id)->first();
        $this->assertSame($other, $row->customer_id);
        $this->assertStringStartsWith('2026-02-20', (string) $row->date);
    }

    public function test_a_draft_purchase_invoice_is_actually_changed_by_the_update(): void {
        $original = $this->supplier();
        $other    = $this->supplier();
        $id       = $this->invoice('purchase_invoices', [FormStatus::DRAFT->value], 'supplier_id', $original);

        $response = $this->sendPut('purchaseInvoices.update', $id, ['date' => '2026-02-20', 'supplier' => ['id' => $other], 'purchase_order' => ['id' => null], 'items' => [], 'payment_schedules' => []]);

        $response->assertRedirect();
        $row = DB::table('purchase_invoices')->where('id', $id)->first();
        $this->assertSame($other, $row->supplier_id);
        $this->assertStringStartsWith('2026-02-20', (string) $row->date);
    }

    /**
     * @param  list<string>  $status
     */
    #[DataProvider('nonDraftStatuses')]
    public function test_a_non_draft_sales_invoice_cannot_be_submitted_again(array $status): void {
        $id = $this->invoice('sales_invoices', $status, 'customer_id', $this->customer());

        $response = $this->sendRequest('salesInvoices.submit', $id, []);

        $response->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('A Sales Invoice that has been submitted cannot be submitted again.', $response->json('errors.status.0'));
        $row = DB::table('sales_invoices')->where('id', $id)->first();
        $this->assertSame($status, json_decode($row->status, true));
        $this->assertSame($id, $row->code, 'kode seri tidak dibuat ulang');
    }

    /**
     * @param  list<string>  $status
     */
    #[DataProvider('nonDraftStatuses')]
    public function test_a_non_draft_purchase_invoice_cannot_be_submitted_again(array $status): void {
        $id = $this->invoice('purchase_invoices', $status, 'supplier_id', $this->supplier());

        $response = $this->sendRequest('purchaseInvoices.submit', $id, []);

        $response->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('A Purchase Invoice that has been submitted cannot be submitted again.', $response->json('errors.status.0'));
        $row = DB::table('purchase_invoices')->where('id', $id)->first();
        $this->assertSame($status, json_decode($row->status, true));
        $this->assertSame($id, $row->code, 'kode seri tidak dibuat ulang');
    }
}

trait GuardPermissiveRequest {
    public function authorize(): bool {
        return true;
    }

    public function rules(): array {
        return [];
    }

    public function after(): array {
        return [];
    }

    public function withValidator($validator): void {}

    public function validated($key = null, $default = null): mixed {
        return $this->all();
    }
}

class GuardPermissiveSalesInvoiceRequest extends SalesInvoiceRequest {
    use GuardPermissiveRequest;
}

class GuardPermissivePurchaseInvoiceRequest extends PurchaseInvoiceRequest {
    use GuardPermissiveRequest;
}
