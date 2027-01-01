<?php

namespace App\Services\Handlebar;

/**
 * PHP port of the arithmetic Handlebars helpers registered in
 * `resources/js/lib/initHandlebar.js` (multiply, subtract, add, divide),
 * used for inline expressions in calculated print-template table columns
 * (e.g. `{{multiply this.quantity this.price}}`).
 */
class ArithmeticHelperService {
    public function multiply(mixed $a, mixed $b, ?string $lang = null): float {
        $numA = $this->toFloat($a, $lang);
        $numB = $this->toFloat($b, $lang);

        if ($numA === null || $numB === null) {
            return 0;
        }

        return $numA * $numB;
    }

    public function subtract(mixed $a, mixed $b, ?string $lang = null): float {
        $numA = $this->toFloat($a, $lang);
        $numB = $this->toFloat($b, $lang);

        if ($numA === null) {
            return 0;
        }
        if ($numB === null) {
            return $numA;
        }

        return $numA - $numB;
    }

    public function add(mixed $a, mixed $b, ?string $lang = null): float {
        $numA = $this->toFloat($a, $lang);
        $numB = $this->toFloat($b, $lang);

        if ($numA === null) {
            return $numB ?? 0;
        }
        if ($numB === null) {
            return $numA;
        }

        return $numA + $numB;
    }

    public function divide(mixed $a, mixed $b, ?string $lang = null): float {
        $numA = $this->toFloat($a, $lang);
        $numB = $this->toFloat($b, $lang);

        if ($numA === null) {
            return 0;
        }
        if ($numB === null || $numB === 0.0) {
            return 0;
        }

        return $numA / $numB;
    }

    /** Nilai dokumen sudah diformat `formatData()` (mis. "2,5", "Rp 10.000"), jadi dibaca dengan pembaca angka yang sama. */
    protected function toFloat(mixed $value, ?string $lang): ?float {
        return FormatHelperService::normalizeNumericValue($value, $lang);
    }
}
