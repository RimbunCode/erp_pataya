<?php

namespace Tests\Feature\Core;

use App\Http\Requests\Core\CountryRequest;
use App\Http\Requests\Core\CurrencyRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SettingInputRulesTest extends TestCase {
    use RefreshDatabase;

    public function test_country_and_currency_codes_and_number_format_are_checked(): void {
        $country  = (new CountryRequest)->rules();
        $currency = (new CurrencyRequest)->rules();

        $this->assertTrue(Validator::make(['code' => 'I1', 'name' => 'x'], $country)->errors()->has('code'));
        $this->assertTrue(Validator::make(['code' => 'ID', 'name' => 'x'], $country)->passes());
        foreach (['#,###.##', '#.###,##', '#.###', "#'###.##"] as $format) {
            $this->assertTrue(Validator::make(['code' => 'IDR', 'name' => 'x', 'number_format' => $format], $currency)->passes(), $format);
        }
        $this->assertTrue(Validator::make(['code' => 'IDR', 'name' => 'x', 'number_format' => 'abc'], $currency)->errors()->has('number_format'));
    }
}
