<?php

namespace App\Services\Core;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Validator aplikasi: field tanpa label di `validation.attributes` memakai label segmen terakhirnya
 * (mis. `items.0.unit.id` memakai label `unit`), sehingga pesan tidak memuat nama field mentah. Batas tanggal yang
 * memuat jam ditulis menurut zona waktu perusahaan, bukan cap waktu mentah.
 */
class LabelledValidator extends Validator {
    /** Dipakai semua aturan `before*` dan `after*`. */
    protected function replaceBefore($message, $attribute, $rule, $parameters): string {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', (string) $parameters[0]) === 1 && strtotime((string) $parameters[0]) !== false) {
            $limit = CarbonImmutable::parse($parameters[0], (string) config('app.timezone'))
                ->setTimezone(app(FiscalPeriodService::class)->companyTimezone());

            return str_replace(':date', $limit->format('d-m-Y H:i'), $message);
        }

        return parent::replaceBefore($message, $attribute, $rule, $parameters);
    }

    /**
     * @param  string  $attribute
     */
    public function getDisplayableAttribute($attribute): string {
        $label = parent::getDisplayableAttribute($attribute);

        // Laravel juga mengirim angka batas (`gt:0`, `lt:100`) lewat metode ini.
        if (is_numeric($attribute) || ($label !== $attribute && $label !== str_replace('_', ' ', Str::snake($attribute)))) {
            return $label;
        }

        $segments = array_values(array_filter(explode('.', $attribute), fn (string $segment): bool => ! is_numeric($segment)));

        while (\count($segments) > 1 && \in_array(end($segments), ['id', 'code', 'type'], true)) {
            array_pop($segments);
        }

        $name = Str::snake((string) end($segments));
        $base = Str::replaceEnd('_id', '', $name);

        return $this->getAttributeFromTranslations($name)
            ?? $this->getAttributeFromTranslations($base)
            ?? str_replace('_', ' ', $base);
    }
}
