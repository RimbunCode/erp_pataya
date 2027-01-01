<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Models\Inventory\ItemAlternative;
use App\Models\Inventory\ItemVariant;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class ItemAlternativeRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['two_way']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'two_way'        => ['nullable', 'boolean'],
            'item.id'        => ['required', 'string', new ExistsExcludingTrashed('item_variants')],
            'alternative.id' => ['required', 'string', 'different:item.id', new ExistsExcludingTrashed('item_variants')],
        ];
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $itemId        = $this->input('item.id');
            $alternativeId = $this->input('alternative.id');
            $isTwoWay      = $this->boolean('two_way');

            if (! \is_string($itemId) || ! \is_string($alternativeId)) {
                return;
            }

            $exists = ItemAlternative::query()
                ->when($this->route('itemAlternative'), fn ($query, ItemAlternative $current) => $query->whereKeyNot($current->id))
                ->where(fn ($query) => $query
                    ->where(fn ($pair) => $pair->where('item_id', $itemId)->where('alternative_item_id', $alternativeId))
                    ->orWhere(fn ($pair) => $pair->where('item_id', $alternativeId)->where('alternative_item_id', $itemId)))
                ->exists();
            if ($exists) {
                $validator->errors()->add('alternative.id', __('validation.unique', ['attribute' => __('inventory/itemAlternative.columns.alternative')]));

                return;
            }

            $variants = ItemVariant::query()
                ->select([
                    'item_variants.id',
                    'item_variants.allow_alternative_item',
                    'items.allow_alternative_item as item_allow_alternative_item',
                ])
                ->join('items', 'items.id', '=', 'item_variants.item_id')
                ->whereIn('item_variants.id', [$itemId, $alternativeId])
                ->get()
                ->keyBy('id');

            $item = $variants->get($itemId);
            if (! $item || ! $this->variantAllowsAlternative($item)) {
                $validator->errors()->add('item.id', 'Selected item must allow alternative items.');
            }

            if (! $isTwoWay) {
                return;
            }

            $alternative = $variants->get($alternativeId);
            if (! $alternative || ! $this->variantAllowsAlternative($alternative)) {
                $validator->errors()->add('alternative.id', 'Selected alternative item must allow alternative items when two way is enabled.');
            }
        });
    }

    private function variantAllowsAlternative(ItemVariant $variant): bool {
        return (bool) $variant->allow_alternative_item || (bool) $variant->item_allow_alternative_item;
    }
}
