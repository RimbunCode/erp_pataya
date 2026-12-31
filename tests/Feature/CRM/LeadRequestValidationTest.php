<?php

namespace Tests\Feature\CRM;

use App\Models\Core\Country;
use App\Models\CRM\Lead;
use App\Models\CRM\LeadActivity;
use App\Models\User\User;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LeadRequestValidationTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // Kolom is_example ditambah via initPermissions() di prod (bukan migration).
        // Tambahkan manual agar global scope HasExampleData tidak error di SQLite.
        // roles/users/branches ikut kena karena AppMiddleware & _checkPermission() query relasi ini.
        // lead_activities ikut kena karena Lead::loadRelationsOnShow() eager-load relasi activities.
        // opportunities ikut kena karena Lead::loadRelationsOnShow() eager-load relasi opportunities.
        foreach (['leads', 'lead_activities', 'roles', 'users', 'branches', 'opportunities', 'customers', 'countries'] as $tbl) {
            if (Schema::hasTable($tbl) && ! Schema::hasColumn($tbl, 'is_example')) {
                Schema::table($tbl, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
    }

    private function leadPermissions(): array {
        return [
            Lead::class => [
                0 => [
                    ['only_creator' => false, 'permissions' => ['create' => true, 'select' => true, 'read' => true, 'write' => true, 'delete' => true]],
                ],
            ],
        ];
    }

    private function sessionWithLeadPermissions(): array {
        return [
            'permissions'         => $this->leadPermissions(),
            'permissions_version' => '0|0|0|0',
        ];
    }

    public function test_lead_cannot_be_created_without_company_name(): void {
        $user = User::factory()->create();

        $this
            ->actingAs($user)
            ->withCookie('lang', 'en')
            ->withSession($this->sessionWithLeadPermissions())
            ->post('/leads', [
                'status' => 'new',
            ]);

        $this->assertSame(0, Lead::count());
    }

    public function test_lead_is_created_with_default_status_new(): void {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->withCookie('lang', 'en')
            ->withSession($this->sessionWithLeadPermissions())
            ->post('/leads', [
                'company_name' => 'PT Contoh Sejahtera',
                'status'       => 'new',
            ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame(1, Lead::count());
        $this->assertSame('new', Lead::first()->status);
        $this->assertSame('PT Contoh Sejahtera', Lead::first()->company_name);
    }

    public function test_lead_activity_with_iso_datetime_from_frontend_is_saved(): void {
        $user = User::factory()->create();

        // Format ISO 8601 dengan milidetik & suffix Z, persis seperti yang dikirim
        // DatetimePicker.jsx (hasil Date.prototype.toISOString() di browser).
        $isoDatetime = '2026-07-15T14:54:23.886Z';

        $response = $this
            ->actingAs($user)
            ->withCookie('lang', 'en')
            ->withSession($this->sessionWithLeadPermissions())
            ->post('/leads', [
                'company_name' => 'PT Aktivitas Terjadwal',
                'status'       => 'new',
                'activities'   => [
                    [
                        'type'         => 'task',
                        'subject'      => 'Besok ke Club bareng calon Customer',
                        'status'       => 'open',
                        'scheduled_at' => $isoDatetime,
                    ],
                ],
            ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame(1, LeadActivity::count());
        $activity = LeadActivity::first();
        $this->assertSame('Besok ke Club bareng calon Customer', $activity->subject);
        $this->assertNotNull($activity->scheduled_at);
        $this->assertSame('2026-07-15 14:54:23', $activity->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_converted_status_is_only_set_by_convert_and_cannot_be_reverted(): void {
        $user    = User::factory()->create();
        $request = $this
            ->actingAs($user)
            ->withCookie('lang', 'en')
            ->withSession($this->sessionWithLeadPermissions());

        $request->post('/leads', ['company_name' => 'PT Pintas', 'status' => 'converted'])->assertSessionHasErrors('status');
        $this->assertSame(0, Lead::count());

        Country::query()->firstOrCreate(['code' => 'IDN'], ['name' => 'Indonesia']);
        $customer = CustomerFactory::new()->create();
        $lead     = Lead::create(['company_name' => 'PT Jadi', 'status' => 'converted', 'converted_customer_id' => $customer->id]);

        $request->put("/leads/{$lead->id}", ['company_name' => 'PT Jadi', 'status' => 'new'])->assertSessionHasErrors('status');
        $this->assertSame('converted', $lead->fresh()->status);
        $request->put("/leads/{$lead->id}", ['company_name' => 'PT Jadi Baru', 'status' => 'converted'])->assertSessionHasNoErrors();
        $this->assertSame('PT Jadi Baru', $lead->fresh()->company_name);
    }
}
