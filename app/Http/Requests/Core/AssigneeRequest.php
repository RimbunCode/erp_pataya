<?php

namespace App\Http\Requests\Core;

use App\Enums\TodoType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Validation\Rule;

class AssigneeRequest extends BaseFormRequest {
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        // Ditolak di sini, sebelum controller membuka transaksi (galat yang dilempar di dalamnya kehilangan pesannya).
        OwnImageGuard::assert('description', $this->input('description'), $this->input('description'));
    }

    public function rules(): array {
        return [
            'allocated_to'         => ['nullable', 'array'],
            'allocated_to.id'      => ['required_with:allocated_to', 'string', new ExistsExcludingTrashed('assignables'), new NotInactiveUser],
            'allocated_to.type'    => ['nullable', 'string', 'in:user,role'],
            'type'                 => ['nullable', 'string', Rule::in(TodoType::values())],
            'reminder_lead_days'   => ['nullable', 'array'],
            'reminder_lead_days.*' => ['integer', 'min:1', 'max:36500'],
            'description'          => ['nullable', 'string', 'max:16000'],
            'priority'             => ['nullable', 'string', 'in:low,medium,high'],
            'date'                 => ['nullable', 'date', ...InputBounds::DATE],
            'due_date'             => ['nullable', 'date', 'after_or_equal:date', ...InputBounds::DATE],
        ];
    }
}
