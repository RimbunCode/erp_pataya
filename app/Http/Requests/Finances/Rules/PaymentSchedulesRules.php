<?php

namespace App\Http\Requests\Finances\Rules;

use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Http\Request;

class PaymentSchedulesRules {
    /**
     * Return validation rules for payment schedules fields.
     *
     * @return array<string, mixed>
     */
    public static function make(Request $request): array {
        return [
            'payment_schedules'                     => ['nullable', 'array'],
            'payment_schedules.*.id'                => ['required', 'string'],
            'payment_schedules.*.payment_method.id' => ['nullable', new ExistsExcludingTrashed('payment_methods')],
            'payment_schedules.*.payment_method.*'  => ['nullable'],
            'payment_schedules.*.due_date'          => ['required', 'date', ...InputBounds::DATE],
            'payment_schedules.*.discount_type'     => [
                'nullable',
                'in:percentage,amount',
            ],
            'payment_schedules.*.discount' => [
                'nullable',
                'numeric',
                'min:0',
                'required_with:payment_schedules.*.discount_type',
            ],
            'payment_schedules.*.discount_date' => [
                'nullable',
                'date',
                'required_with:payment_schedules.*.discount',
            ],
            'payment_schedules.*.description'     => ['nullable', 'string'],
            'payment_schedules.*.invoice_portion' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
