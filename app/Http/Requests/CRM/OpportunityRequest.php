<?php

namespace App\Http\Requests\CRM;

use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class OpportunityRequest extends FormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'title'               => ['required', 'string', 'min:3', 'max:255'],
            'lead.id'             => ['nullable', 'string', new ExistsExcludingTrashed('leads')],
            'customer.id'         => ['nullable', 'string', new ExistsExcludingTrashed('customers')],
            'stage'               => ['required', 'string', 'in:identified,qualified,negotiation,won,lost'],
            'expected_value'      => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'probability'         => ['nullable', 'integer', 'min:0', 'max:100'],
            'expected_close_date' => ['nullable', 'date', ...InputBounds::DATE],
            'assigned_to.id'      => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser([$this->route('opportunity')?->assigned_to_id])],
            'notes'               => ['nullable', 'string', 'max:16000'],
        ];
    }
}
