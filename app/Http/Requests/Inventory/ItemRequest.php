<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\File;
use App\Models\Finances\Tax;
use App\Models\Inventory\Attribute;
use App\Models\Inventory\ItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\FormatVariantValidation;
use App\Services\Core\FileAccess;
use App\Services\Finances\Tax\ItemTaxSelection;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class ItemRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * `{Item Code}` atau `{Atribut}` yang diketik sebagai teks diubah ke bentuk mention `@[..](..)`, satu-satunya yang
     * diganti saat membuat SKU (V-25).
     */
    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_disabled', 'allow_alternative_item', 'is_fixed_asset']);
        // Foto punya endpoint sendiri; form ubah mengirim balik id-nya sebagai string.
        if (\is_string($this->input('image'))) {
            $this->replace($this->except('image'));
        }

        $format = $this->input('format_variant');
        if (! \is_string($format)) {
            return;
        }

        $ids        = ['Item Code' => 'item'];
        $attributes = $this->input('attributes');
        if (\is_array($attributes)) {
            foreach ($attributes as $row) {
                if (\is_array($row) && \is_array($row['attribute'] ?? null) && \is_string($row['attribute']['name'] ?? null) && \is_string($row['attribute']['id'] ?? null)) {
                    $ids[$row['attribute']['name']] = $row['attribute']['id'];
                }
            }
        }

        $this->merge(['format_variant' => preg_replace_callback(
            '/(?<!@\[)\{([^}]+)\}/',
            static fn (array $found): string => isset($ids[$found[1]]) ? "@[{$found[1]}]({$ids[$found[1]]})" : $found[0],
            $format,
        )]);
    }

    /** Nilai varian wajib ada di atribut induk; nilai yang sudah tersimpan pada barang ini tetap diterima. */
    private function assertAttributeValues(Validator $validator): void {
        $rows = (array) $this->input('attributes');
        if ($rows === []) {
            return;
        }

        $ids        = array_map(static fn (array $row): string => (string) data_get($row, 'attribute.id'), $rows);
        $attributes = Attribute::query()->whereKey($ids)->get()->keyBy('id');
        $stored     = $this->route('item')?->attributes()->get()->keyBy('attribute_id');
        foreach ($rows as $index => $row) {
            $id      = (string) data_get($row, 'attribute.id');
            $allowed = [
                ...array_column((array) $attributes->get($id)?->values, 'value'),
                ...(array) $stored?->get($id)?->values,
            ];
            $allowed = array_map(strval(...), array_filter($allowed, is_scalar(...)));
            foreach ((array) $row['values'] as $value) {
                if (! is_scalar($value) || ! \in_array((string) $value, $allowed, true)) {
                    $validator->errors()->add("attributes.{$index}.values", __('validation.in', ['attribute' => __('inventory/item.columns.attribute_values')]));

                    break;
                }
            }
        }
    }

    /** Apakah dua kombinasi nilai atribut menghasilkan SKU yang sama. */
    private function producesDuplicateSku(): bool {
        $codes = [(string) $this->input('format_variant')];
        foreach ((array) $this->input('attributes') as $row) {
            $token = "@[{$row['attribute']['name']}]({$row['attribute']['id']})";
            $next  = [];
            foreach ($codes as $code) {
                foreach (array_filter((array) $row['values'], 'is_scalar') as $value) {
                    $next[] = str_replace($token, (string) $value, $code);
                }
            }
            $codes = $next;
        }

        return \count($codes) !== \count(array_unique(array_map('mb_strtolower', $codes)));
    }

    /**
     * Aturan kombinasi pajak (duplikat, lebih dari satu PPN standar, maksimal 5) pada pajak default penjualan dan
     * pembelian (spek finance-multi-tax-per-item, Requirement 15.2); galat pada `default_sales_taxes` /
     * `default_purchase_taxes`.
     */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (filled($this->input('attributes')) && $this->producesDuplicateSku()) {
                $validator->errors()->add('format_variant', __('validation.distinct', ['attribute' => __('inventory/item.columns.format_variant')]));
            }

            $this->assertAttributeValues($validator);

            foreach (['default_sales_taxes', 'default_purchase_taxes'] as $field) {
                $rows  = [['taxes' => (array) $this->input($field, [])]];
                $ids   = ItemTaxSelection::rowTaxIds($rows[0]);
                $taxes = $ids === [] ? [] : Tax::query()->whereIn('id', $ids)->get()->keyBy('id')->all();

                foreach (ItemTaxSelection::errorsForRows($rows, $taxes) as $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'code' => [
                'required',
                'string',
                'min:3',
                'max:255',
                'regex:/^[\w\-\.]*$/',
                Rule::unique('items')->whereNull('deleted_at')->ignore($this->route('item')),
            ],
            'name'                          => ['required', 'string', 'min:3', 'max:255'],
            'description'                   => ['nullable', 'string', 'max:16000'],
            'category.id'                   => ['required', 'string', new ExistsExcludingTrashed('categories')],
            'default_unit.id'               => ['required', 'string', new ExistsExcludingTrashed('units')],
            'is_disabled'                   => ['nullable', 'boolean'],
            'allow_alternative_item'        => ['nullable', 'boolean'],
            'is_fixed_asset'                => ['nullable', 'boolean'],
            'uoms'                          => ['required', 'array', 'min:1'],
            'uoms.*.id'                     => ['required', 'string', new ExistsExcludingTrashed('units')],
            'uoms.*.conversion_factor'      => ['nullable', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'uoms.*.isCustom'               => ['nullable', 'boolean'],
            'uoms.*.readOnly'               => ['nullable', 'boolean'],
            'uoms.*.isManual'               => ['nullable', 'boolean'],
            'uoms.*.generatedByDefaultUnit' => ['nullable', 'boolean'],
            ...(\is_array($this->input('attributes')) && $this->input('attributes') !== [] ?
                ['format_variant' => ['bail', 'required', 'string', 'min:3', 'max:255', new FormatVariantValidation($this->input('attributes'))]] :
                []),
            'attributes'                  => ['nullable', 'array'],
            'attributes.*'                => ['required', 'array'],
            'attributes.*.attribute'      => ['required', 'array'],
            'attributes.*.attribute.id'   => ['required', 'string', new ExistsExcludingTrashed('attributes')],
            'attributes.*.attribute.name' => [
                'required',
                'string',
                'min:3',
                'max:255',
            ],
            'attributes.*.values' => ['required', 'array', 'min:1'],
            'barcodes'            => ['nullable', 'array'],
            'barcodes.*.barcode'  => ['required', 'string', 'min:3', 'max:255', 'distinct:ignore_case', Rule::unique('item_barcodes', 'barcode')->whereNull('deleted_at')->where(
                fn ($query) => $query->whereNotIn('item_variant_id', ItemVariant::query()->where('item_id', $this->route('item')?->id)->whereNull('format_variant')->pluck('id')->all()),
            )],
            'barcodes.*.basic_unit.id' => ['required', 'string', new ExistsExcludingTrashed('units')],
            'image'                    => ['nullable', 'array'],
            'image.*.id'               => ['required', 'string', new ExistsExcludingTrashed('files'), Rule::exists(File::class, 'id')->whereIn('mime_type', File::IMAGE_MIME_TYPES), function (string $attribute, mixed $value, Closure $fail): void {
                $file = File::find($value);
                if ($file !== null && (FileAccess::isSignature($file) || ! FileAccess::allows($file, $this->user(), session('currentBranch')))) {
                    $fail(__('validation.exists', ['attribute' => $attribute]));
                }
            }],
            'default_sales_taxes'         => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'default_sales_taxes.*.id'    => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'default_sales_taxes.*.*'     => ['nullable'],
            'default_purchase_taxes'      => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'default_purchase_taxes.*.id' => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'default_purchase_taxes.*.*'  => ['nullable'],
        ];
    }
}
