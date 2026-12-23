<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Nomor telepon: angka, spasi, `+ - ( ) .`, dan ekstensi `x123`/`ext. 123` (T-SETTINGS-1). */
class PhoneNumber implements ValidationRule {
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if (! \is_string($value) || ! preg_match('/^(?=.*\d)[0-9 +\-().]+(\s*(x|ext\.?)\s*\d+)?$/i', $value)) {
            $fail('validation.regex')->translate();
        }
    }
}
