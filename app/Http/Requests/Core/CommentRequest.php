<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Contracts\Validation\ValidationRule;

class CommentRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        parent::prepareForValidation();

        OwnImageGuard::assert('comment', $this->input('comment'), $this->input('comment_json'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'comment' => ['required', 'string', 'min:3', function (string $attribute, mixed $value, \Closure $fail): void {
                // Dinilai tanpa tag dan isi skrip: komentar harus berisi teks atau gambar.
                $visible = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', (string) $value);
                $text    = str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags((string) $visible, '<img>')));
                if (trim($text) === '') {
                    $fail(__('validation.required', ['attribute' => $attribute]));
                }
            }],
            'comment_json' => ['nullable', 'array'],
        ];
    }

    public function messages(): array {
        return [
            'comment.required' => 'Comment is required',
            'comment.min'      => 'Comment must be at least 3 characters',
        ];
    }
}
