<?php

namespace App\Http\Requests\Core;

use App\Enums\TodoType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Models\Model;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Closure;
use Illuminate\Validation\Rule;

class TodoRequest extends BaseFormRequest {
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        // Ditolak di sini, sebelum controller membuka transaksi (galat yang dilempar di dalamnya kehilangan pesannya).
        OwnImageGuard::assert('description', $this->input('description'), $this->input('description'));
    }

    public function rules(): array {
        return [
            'reference_type' => ['bail', 'nullable', 'string', 'required_with:reference_id', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_subclass_of($value, Model::class)) {
                    $fail(__('validation.in', ['attribute' => $attribute]));
                }
            }],
            'reference_id'         => ['nullable', 'string', 'required_with:reference_type'],
            'allocated_to'         => ['nullable', 'array'],
            'allocated_to.id'      => ['required_with:allocated_to', 'string', new ExistsExcludingTrashed('assignables'), new NotInactiveUser([$this->route('todo')?->allocated_to_id])],
            'allocated_to.type'    => ['nullable', 'string', 'in:user,role'],
            'type'                 => ['required', 'string', Rule::in(TodoType::values())],
            'reminder_lead_days'   => ['nullable', 'array'],
            'reminder_lead_days.*' => ['integer', 'min:1', 'max:36500'],
            'confirm_reassign'     => ['nullable', 'boolean'],
            'description'          => ['nullable', 'string', 'max:16000'],
            'priority'             => ['required', 'string', 'in:low,medium,high'],
            'status'               => ['required', 'string', 'in:open,closed,canceled'],
            'date'                 => ['nullable', 'date', ...InputBounds::DATE],
            'due_date'             => ['nullable', 'date', ...InputBounds::DATE, 'after_or_equal:date'],
        ];
    }
}
