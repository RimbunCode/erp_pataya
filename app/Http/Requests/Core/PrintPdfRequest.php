<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\PrintTemplate;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Pengaturan tampilan dari panel halaman cetak. Isi dokumen tidak pernah diterima dari browser.
 */
class PrintPdfRequest extends BaseFormRequest {
    public function authorize(): bool {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array {
        $length = ['sometimes', 'nullable', 'numeric', 'min:0', 'max:5000'];

        return [
            // Ketiga kolom teks sama longgarnya dengan `PrintTemplateRequest`: nilai tersimpan harus tetap bisa dicetak.
            // Karakter berbahaya di-escape saat dipakai (`PrintTemplateSourceScoper`).
            'default_language'     => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:/[\/\\\\]/'],
            'letter_head_id'       => ['sometimes', 'nullable', 'string', Rule::exists('print_templates', 'id')->where('is_letter_head', true)->whereNull('deleted_at')],
            'show_absolute_values' => ['sometimes', 'boolean'],
            'orientation'          => ['sometimes', Rule::in(['portrait', 'landscape'])],
            'unit'                 => ['sometimes', 'nullable', Rule::in(['in', 'cm', 'mm'])],
            'width'                => $length,
            'height'               => $length,
            'margin_top'           => $length,
            'margin_bottom'        => $length,
            'margin_left'          => $length,
            'margin_right'         => $length,
            'font_family'          => ['sometimes', 'nullable', 'string', 'max:255'],
            'page_number'          => ['sometimes', 'nullable', Rule::in(['hide', 'top_left', 'top_center', 'top_right', 'bottom_left', 'bottom_center', 'bottom_right'])],
            'page_number_format'   => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** Terapkan ke template di memori saja; template tersimpan tidak berubah. */
    public function applyTo(PrintTemplate $template): void {
        $settings = $this->validated();
        $template->forceFill(Arr::except($settings, 'letter_head_id'));
        if (\array_key_exists('letter_head_id', $settings)) {
            $template->setRelation('letterHead', $settings['letter_head_id'] === null ? null : PrintTemplate::find($settings['letter_head_id']));
        }
    }
}
