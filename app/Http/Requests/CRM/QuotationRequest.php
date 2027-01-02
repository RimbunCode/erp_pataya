<?php

namespace App\Http\Requests\CRM;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\NormalizesRowTaxes;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\RowUnitRules;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use App\Services\Finances\Tax\ItemTaxSelection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Memakai BaseFormRequest supaya `branch` aktif ikut di data tervalidasi:
 * format kode Quotation (`@[branch_code]/QTN-@[iiii]/@[yy]`) membutuhkannya.
 */
class QuotationRequest extends BaseFormRequest {
    use NormalizesRowTaxes;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $this->normalizeRowTaxes();

        $sections = $this->input('sections');
        if (\is_array($sections)) {
            $sanitizer = QuotationSectionContent::sanitizer();

            foreach ($sections as $index => $section) {
                // Elemen bukan array ditolak aturan `sections.*`.
                if (! \is_array($section)) {
                    continue;
                }
                // `style` profil ini sudah disaring `InlineStyleFilter`.
                OwnImageGuard::assert("sections.{$index}.content", $section['content'] ?? null, $section['content_json'] ?? null, checkStyle: false);

                if (\is_array($section['content_json'] ?? null)) {
                    $sections[$index]['content_json'] = $sanitizer->sanitizeEditorJson($section['content_json']);
                }
                if (isset($section['content']) && \is_string($section['content'])) {
                    $sections[$index]['content'] = QuotationSectionContent::clean(
                        $section['content'],
                        $sanitizer,
                    );
                }
            }
            $this->merge(['sections' => $sections]);
        }
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items'), 'item_unit'), 'item_unit');
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateRowTaxCombinations($validator, (array) $this->input('items', []));
        });
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        $requiredForLetterTypes = fn () => in_array($this->input('type'), ['new_unit', 'rental'], true);

        return [
            'type'         => ['required', Rule::in(['spare_part', 'new_unit', 'rental'])],
            'attn'         => ['required', 'string', 'max:255'],
            'subject'      => [Rule::requiredIf($requiredForLetterTypes), 'nullable', 'string', 'max:255'],
            'issued_city'  => ['nullable', 'string', 'max:255'],
            'introduction' => ['required', 'string', 'max:16000'],
            'date'         => ['required', 'date', ...InputBounds::DATE],
            'valid_until'  => [Rule::requiredIf($requiredForLetterTypes), 'nullable', 'date', ...InputBounds::DATE, 'after_or_equal:date'],
            'customer.id'  => ['required', 'string', new ExistsExcludingTrashed('customers')],
            // Sumber header; jenis yang disimpan ditentukan `QuotationController`.
            'referenceable_type'      => ['nullable', 'required_with:referenceable_id', 'string'],
            'referenceable_id'        => ['nullable', 'required_with:referenceable_type', 'string'],
            'opportunity.id'          => ['nullable', 'string', new ExistsExcludingTrashed('opportunities')],
            'items'                   => ['required', 'array', 'min:1', InputBounds::total('price')],
            'items.*.id'              => ['required', 'string'],
            'items.*.item.id'         => ['required', 'string', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('quotation')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item_unit.id'    => ['nullable', 'string', new ExistsExcludingTrashed('item_units')],
            'items.*.description'     => ['nullable', 'string', 'max:16000'],
            'items.*.remark'          => ['nullable', 'string', 'max:255'],
            'items.*.quantity'        => ['required', 'numeric', 'min:0.01', InputBounds::QUANTITY],
            'items.*.price'           => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.taxes'           => ['required', 'array', 'min:1', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'      => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'       => ['nullable'],
            'sections'                => ['nullable', 'array'],
            'sections.*'              => ['array'],
            'sections.*.id'           => ['nullable', 'string'],
            'sections.*.title'        => ['required', 'string', 'max:255'],
            'sections.*.content'      => ['required', 'string'],
            'sections.*.content_json' => ['nullable', 'array'],
            'sections.*.order'        => ['nullable', 'integer', 'min:0'],
        ];
    }
}
