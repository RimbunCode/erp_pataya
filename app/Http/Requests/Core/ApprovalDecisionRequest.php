<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class ApprovalDecisionRequest extends BaseFormRequest {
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
            'decision' => ['required', 'string', 'in:approve,reject'],
            // Alasan penolakan wajib (keputusan pemilik produk 24 Desember 2026, T-APPR3-8).
            'notes' => ['nullable', 'required_if:decision,reject', 'string', 'max:16000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array {
        return ['notes.required_if' => __('core/form.approvalDecision.notes_required')];
    }
}
