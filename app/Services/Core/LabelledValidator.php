<?php

namespace App\Services\Core;

use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Validator aplikasi: field tanpa label di `validation.attributes` memakai label segmen terakhirnya
 * (mis. `items.0.unit.id` memakai label `unit`), sehingga pesan tidak memuat nama field mentah.
 */
class LabelledValidator extends Validator {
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
