<?php

namespace Tests\Feature\Qa;

use App\Http\Middleware\PreserveFlashOnBackgroundRequests;
use App\Http\Requests\Core\BranchRequest;
use App\Http\Requests\Core\CountryRequest;
use App\Http\Requests\Finances\JournalVoucherRequest;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Models\Core\Branch;
use App\Rules\FormatVariantValidation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Perbaikan temuan uji e2e 21 Desember 2026 (V-04, V-09, V-11).
 */
class QaE2eRequestRulesTest extends TestCase {
    use RefreshDatabase;

    public function test_country_request_does_not_inject_branch_columns(): void {
        $request = CountryRequest::create('/countries', 'POST', ['code' => 'ZZ', 'name' => 'Zeta']);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $data = $request->validated();

        $this->assertArrayNotHasKey('branch', $data);
        $this->assertArrayNotHasKey('branch_id', $data);
    }

    public function test_stock_entry_transfer_requires_both_warehouses(): void {
        $rules  = (new StockEntryRequest)->rules();
        $errors = Validator::make([
            'date'  => '2026-12-21',
            'type'  => 'item_transfer',
            'items' => [['id' => 'x', 'item' => ['id' => 'a'], 'quantity' => 1, 'unit' => ['id' => 'u']]],
        ], $rules)->errors();

        $this->assertTrue($errors->has('items.0.source_warehouse.id'));
        $this->assertTrue($errors->has('items.0.target_warehouse.id'));
    }

    public function test_branch_code_must_be_unique_for_company_branches(): void {
        Branch::forceCreate(['code' => 'DUP', 'name' => 'Satu', 'is_disabled' => false]);

        $request = new BranchRequest;
        $errors  = Validator::make(['code' => 'DUP'], ['code' => $request->rules()['code']])->errors();

        $this->assertTrue($errors->has('code'));
    }

    public function test_account_number_rejects_non_numeric_formats(): void {
        $rule = ['account_number' => ['required', 'string', 'regex:/^\d+(\.\d+)*$/']];

        foreach (['-1', "' OR 1=1 --", 'abc'] as $bad) {
            $this->assertTrue(Validator::make(['account_number' => $bad], $rule)->fails(), $bad);
        }
        foreach (['1251.1', '1231', '12.5'] as $ok) {
            $this->assertFalse(Validator::make(['account_number' => $ok], $rule)->fails(), $ok);
        }
    }

    public function test_variant_format_rejects_unknown_placeholder(): void {
        $attrs = [['attribute' => ['id' => 'a1', 'name' => 'Warna']]];
        $rule  = new FormatVariantValidation($attrs);

        $this->assertTrue(Validator::make(['f' => '{Item Code}-{Warna}-{Atribut}'], ['f' => [$rule]])->fails());
        $this->assertFalse(Validator::make(['f' => '{Item Code}-{Warna}'], ['f' => [new FormatVariantValidation($attrs)]])->fails());
    }

    public function test_journal_voucher_rejects_nonexistent_calendar_date(): void {
        $request = new JournalVoucherRequest;
        $rule    = ['date' => $request->rules()['date']];

        $this->assertTrue(Validator::make(['date' => '31-02-2026'], $rule)->fails());
        $this->assertFalse(Validator::make(['date' => '2026-02-28'], $rule)->fails());
    }

    public function test_background_json_request_keeps_flash_for_next_navigation(): void {
        $session = app('session')->driver('array');
        $session->start();
        $session->put('_flash', ['old' => ['errors'], 'new' => []]);

        $request = Request::create('/notifications', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setLaravelSession($session);

        (new PreserveFlashOnBackgroundRequests)->handle($request, fn () => new Response);
        $session->ageFlashData();

        $this->assertContains('errors', $session->get('_flash.old'));
    }

    public function test_the_get_that_follows_a_partial_mutation_redirect_consumes_the_flash(): void {
        $session = app('session')->driver('array');
        $session->start();
        $send = function (string $method, string $partial, Response $response) use ($session): void {
            $request = Request::create('/document', $method, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_PARTIAL_DATA' => $partial]);
            $request->setLaravelSession($session);
            (new PreserveFlashOnBackgroundRequests)->handle($request, fn () => $response);
            $session->ageFlashData();
        };

        $session->flash('errors', 'x');
        $send('POST', 'name,logs', new Response('', 302));
        $send('GET', 'name,logs', new Response);
        $this->assertFalse($session->has('errors'));

        // Sesudahnya, reload parsial biasa dengan props yang sama kembali dianggap latar.
        $session->flash('errors', 'y');
        $session->ageFlashData();
        $send('GET', 'name,logs', new Response);
        $this->assertTrue($session->has('errors'));

        // GET lanjutan batal: GET Inertia lain menghapus penanda yang tertinggal.
        $send('POST', 'name,logs', new Response('', 302));
        $send('GET', 'assetBookValue', new Response);
        $session->flash('errors', 'z');
        $session->ageFlashData();
        $send('GET', 'name,logs', new Response);
        $this->assertTrue($session->has('errors'));
    }

    public function test_journal_voucher_digit_check_ignores_server_precision(): void {
        $rule    = ['debit' => (new JournalVoucherRequest)->rules()['items.*.debit']];
        $message = __('finances/journalVoucher.errors.too_many_digits');
        $old     = ini_get('precision');

        try {
            foreach (['6' => [1234567.5, false], '17' => [12345678901.2345, true]] as $precision => [$value, $rejected]) {
                ini_set('precision', (string) $precision);
                $errors = Validator::make(['debit' => $value], $rule)->errors()->get('debit');
                $this->assertSame($rejected, \in_array($message, $errors, true), "precision {$precision}");
            }
        } finally {
            ini_set('precision', $old);
        }
    }
}
