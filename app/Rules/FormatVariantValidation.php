<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class FormatVariantValidation implements ValidationRule {
    protected array $attributes;

    public function __construct(array $variants) {
        // Ambil semua nama atribut yang berbentuk sah dari daftar variant.
        $attributes = [];
        foreach ($variants as $row) {
            if (\is_array($row) && \is_array($row['attribute'] ?? null) && \is_string($row['attribute']['name'] ?? null) && \is_string($row['attribute']['id'] ?? null)) {
                $attributes[$row['attribute']['name']] = $row['attribute']['id'];
            }
        }
        $this->attributes = $attributes;
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if (! \is_string($value)) {
            return;
        }
        if (! (str_contains($value, '{Item Code}') || str_contains($value, '@[Item Code](item)'))) {
            $fail(':attribute must contain Item Code');

            return;
        }
        // Cek apakah semua atribut disebutkan dalam format_variant
        foreach ($this->attributes as $key => $attr) {
            if (! (str_contains($value, "{{$key}}") || str_contains($value, "@[$key]($attr)"))) {
                $fail(':attribute must contain all attributes: ' . implode(', ', \array_keys($this->attributes)));

                return;
            }
        }

        // Token `{...}` yang bukan Item Code atau nama atribut tidak diganti saat membuat SKU,
        // sehingga semua varian berkode sama (V-25).
        if (preg_match_all('/\{([^}]+)\}/', $value, $found)) {
            foreach ($found[1] as $token) {
                if ($token !== 'Item Code' && ! \array_key_exists($token, $this->attributes)) {
                    $fail(':attribute contains unknown placeholder {' . $token . '}');

                    return;
                }
            }
        }
    }
}
