<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Requests\Core\FormatingSeriesRequest;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\FormatingSeries;
use App\Models\Helpdesk\Ticket;
use App\Models\Inventory\Category;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\Assignable;
use App\Models\User\User;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Paket G: V-04, V-06, V-11, V-28, T-SETTINGS-1/2/10/19, T-PURCHASE2-3 lewat HTTP nyata. */
class QaValidationTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $this->actingAs(User::factory()->create());

        $permissions = [];
        foreach ([Branch::class, Country::class, Currency::class, Supplier::class, Ticket::class, Category::class, CoreSetting::class] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys(['select', 'read', 'write', 'create'], true)]]];
        }
        // Cabang aktif di sesi: tanpa ini `branch`/`branch_id` tidak disisipkan dan V-04 tidak teruji.
        $active = Branch::create(['name' => 'Aktif', 'code' => 'AKT']);
        $this->withSession(['permissions' => $permissions, 'currentBranch' => $active->id]);

        // Kolom pohon dan bank pemasok ditambahkan runtime di database nyata, tidak ada di migration.
        if (! Schema::hasColumn('suppliers', 'lft')) {
            Schema::table('suppliers', function ($table): void {
                foreach (['lft', 'rgt', 'depth'] as $column) {
                    $table->unsignedInteger($column)->default(0);
                }
            });
        }
    }

    /** @return array<string, mixed> */
    private function branch(array $extra = []): array {
        return [
            'code'              => 'CBU', 'name' => 'Cabang', 'shipping_street' => 'Jl. A', 'shipping_city' => 'Kota', 'shipping_state' => 'Prov',
            'shipping_zip_code' => '123', 'shipping_country' => ['code' => 'ID'], ...$extra,
        ];
    }

    public function test_country_and_currency_save_and_reject_duplicate_codes(): void {
        foreach ([
            'countries'  => ['code' => 'ZZ', 'name' => 'Negara'],
            'currencies' => ['code' => 'ZZZ', 'name' => 'Mata Uang'],
        ] as $resource => $payload) {
            $this->post(route("{$resource}.store"), $payload)->assertSessionHasNoErrors()->assertRedirect();
            $this->post(route("{$resource}.store"), $payload)->assertSessionHasErrors('code');
            $this->put(route("{$resource}.update", $payload['code']), [...$payload, 'name' => 'Baru'])->assertSessionHasNoErrors();
        }
    }

    public function test_branch_code_is_unique_only_between_company_branches(): void {
        Country::factory()->create(['code' => 'ID']);
        $this->post(route('branches.store'), $this->branch())->assertSessionHasNoErrors();
        $this->post(route('branches.store'), $this->branch(['name' => 'Lain']))->assertSessionHasErrors('code');

        $customer = Customer::create(['name' => 'Pelanggan']);
        $this->post(route('branches.store'), $this->branch([
            'name'            => 'Alamat Pelanggan', 'branchable_type' => Customer::class, 'branchable_id' => $customer->id,
            'billing_address' => 'same_shipping',
        ]))->assertSessionHasNoErrors();

        $branch = Branch::whereNull('branchable_id')->where('code', 'CBU')->sole();
        $this->put(route('branches.update', $branch), $this->branch())->assertSessionHasNoErrors();
        // Kepemilikan dari klien tidak melonggarkan keunikan saat mengubah.
        $other = Branch::create(['name' => 'Dua', 'code' => 'DUA']);
        $this->put(route('branches.update', $other), $this->branch(['branchable_id' => $customer->id, 'billing_address' => 'same_shipping']))
            ->assertSessionHasErrors('code');
    }

    public function test_supplier_duplicate_name_is_rejected_and_self_update_passes(): void {
        Country::factory()->create(['code' => 'ID']);
        $payload = [
            'name'     => 'Pemasok Uji', 'phone' => '(031) 555-1234', 'email' => 'p@example.com', 'street' => 'Jalan', 'city' => 'Kota',
            'province' => 'Prov', 'zip_code' => '60111', 'country' => ['code' => 'ID'],
            'banks'    => [['bank' => 'BCA', 'no_acc' => '12345678', 'account' => 'Pemasok']],
        ];
        $this->post(route('suppliers.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('suppliers.store'), $payload)->assertSessionHasErrors('name');
        $this->assertSame(1, Supplier::count());

        $supplier = Supplier::sole();
        $this->put(route('suppliers.update', $supplier), $payload)->assertSessionHasNoErrors();
        $this->put(route('suppliers.update', $supplier), [...$payload, 'phone' => 'asdas'])->assertSessionHasErrors('phone');
    }

    public function test_category_name_is_unique_per_type_and_self_update_passes(): void {
        $payload = ['name' => 'Sparepart', 'type' => 'inventory'];
        $this->post(route('categories.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('categories.store'), $payload)->assertSessionHasErrors('name');
        $this->put(route('categories.update', Category::sole()), $payload)->assertSessionHasNoErrors();
        $this->put(route('categories.update', Category::sole()), ['name' => 'Suku Cadang', 'type' => 'inventory'])->assertSessionHasNoErrors();
        $this->assertSame('Suku Cadang', Category::sole()->name);
    }

    public function test_company_phone_and_sender_address_are_validated(): void {
        $this->put(route('companies.update'), ['phone' => 'asdas'])->assertSessionHasErrors('phone');
        $this->put(route('companies.update'), ['mail_from_address' => 'bukan-email'])->assertSessionHasErrors('mail_from_address');
    }

    public function test_phone_rule_accepts_real_numbers_and_rejects_letters(): void {
        $passes = fn (string $phone): bool => Validator::make(['phone' => $phone], ['phone' => [new PhoneNumber]])->passes();

        foreach (['081234567890', '(+62) 812 3456 789', '021-12345678', '+1.555.123.4567', '1-555-123-4567 x123', fake()->phoneNumber()] as $phone) {
            $this->assertTrue($passes($phone), $phone);
        }
        foreach (['asdas', '0812abc', '---', '<script>'] as $phone) {
            $this->assertFalse($passes($phone), $phone);
        }
    }

    public function test_formating_series_rejects_markup_and_overlong_format(): void {
        $rules  = (new FormatingSeriesRequest)->rules();
        $passes = fn (string $format): bool => Validator::make(['format' => $format], $rules)->passes();

        $this->assertTrue($passes('@[branch_code]/SO-@[iiii]/@[yy]'));
        $this->assertFalse($passes('<script>x</script> @[iiii]'));
        $this->assertFalse($passes(str_repeat('A', 280) . '@[iiii]'));
    }

    public function test_todo_delete_dialog_keys_are_translated(): void {
        foreach (['id', 'en'] as $locale) {
            foreach (['delete', 'delete.description', 'delete.confirm'] as $key) {
                $this->assertNotSame("core/todo.{$key}", __("core/todo.{$key}", [], $locale));
            }
        }
    }

    public function test_ticket_content_is_stored_sanitized_on_create_and_update(): void {
        // Seri kode tiket dibuat `initPermissions()` di aplikasi nyata, bukan oleh migration.
        FormatingSeries::create(['model' => Ticket::class, 'name' => 'Ticket', 'format' => '#@[yy]/@[iiii]', 'logs' => ['iy' => []]]);
        $assignee = Assignable::query()->where('type', 'user')->firstOrFail();
        $payload  = [
            'type'         => 'task', 'priority' => 'low', 'subject' => 'Judul', 'status' => 'new', 'progress' => 0, 'start_date' => '2026-12-23',
            'assign_to'    => ['id' => $assignee->id, 'type' => 'user'],
            'content'      => '<p>Isi tiket<script>alert(1)</script><img src=x onerror="alert(2)"></p>',
            'content_json' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Isi tiket', 'marks' => [['type' => 'link', 'attrs' => ['href' => "java\tscript:alert(3)"]]]]]]]],
        ];
        $this->post(route('tickets.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $response = Ticket::sole()->responses()->sole();
        $this->assertStringContainsString('Isi tiket', $response->content);
        $this->assertStringNotContainsString('<script', $response->content);
        $this->assertStringNotContainsString('onerror', $response->content);
        $this->assertSame('', $response->content_json['content'][0]['content'][0]['marks'][0]['attrs']['href']);

        $this->put(route('tickets.update', Ticket::sole()), [...$payload, 'subject' => 'Judul baru'])->assertSessionHasNoErrors();
        $this->assertSame('Judul baru', Ticket::sole()->subject);
    }
}
