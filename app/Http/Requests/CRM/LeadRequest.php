<?php

namespace App\Http\Requests\CRM;

use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeadRequest extends FormRequest {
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
            'company_name'     => ['required', 'string', 'min:3', 'max:255'],
            'contact_name'     => ['nullable', 'string', 'max:255'],
            'email'            => ['nullable', 'string', 'max:255', 'email:rfc'],
            'phone'            => ['nullable', 'string', 'max:255', new PhoneNumber],
            'lead_source.code' => ['nullable', 'string', 'exists:lead_sources,code'],
            // `converted` hanya dihasilkan tombol Convert; lead yang sudah punya customer tidak bisa kembali.
            'status' => ['required', 'string', Rule::in($this->route('lead')?->converted_customer_id
                ? ['converted']
                : ['new', 'contacted', 'qualified', 'unqualified'])],
            'notes'                       => ['nullable', 'string', 'max:16000'],
            'assigned_to.id'              => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser([$this->route('lead')?->assigned_to_id])],
            'street'                      => ['nullable', 'string', 'max:255'],
            'city'                        => ['nullable', 'string', 'max:255'],
            'province'                    => ['nullable', 'string', 'max:255'],
            'zip_code'                    => ['nullable', 'string', 'max:255'],
            'country.code'                => ['nullable', 'string', 'exists:countries,code'],
            'activities'                  => ['nullable', 'array'],
            'activities.*.id'             => ['nullable', 'string'],
            'activities.*.type'           => ['required_with:activities', 'string', 'in:task,call,meeting,email'],
            'activities.*.subject'        => ['required_with:activities', 'string', 'max:255'],
            'activities.*.description'    => ['nullable', 'string', 'max:16000'],
            'activities.*.scheduled_at'   => ['nullable', 'date', ...InputBounds::DATE],
            'activities.*.status'         => ['required_with:activities', 'string', 'in:open,closed'],
            'activities.*.assigned_to.id' => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser($this->route('lead')?->activities()->pluck('assigned_to_id')->all() ?? [])],
        ];
    }
}
