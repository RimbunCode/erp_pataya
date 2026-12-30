<?php

namespace App\Http\Requests\Core;

use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Validator;

/**
 * Untuk FormRequest Number Card dan Chart (SEC-18): model sumber diturunkan dari baris izin `model.id` (bukan
 * dipercaya dari `model.model`), wajib model sumber yang sah dan boleh dibaca pengguna, dan nama kolom yang tersimpan
 * hanya kolom model itu.
 */
trait ValidatesWidgetSource {
    /** @var class-string|null */
    private ?string $resolvedSourceClass = null;

    /** Kelas model sumber hasil validasi; null untuk source `custom`. */
    public function sourceModelClass(): ?string {
        return $this->resolvedSourceClass;
    }

    /**
     * @return class-string|null null bila isian model tidak sah (galat sudah ditambahkan)
     *
     * @throws AuthorizationException bila pengguna tidak boleh membaca model sumber
     */
    protected function validateSourceModel(Validator $validator): ?string {
        if ($validator->errors()->hasAny(['model', 'model.id', 'model.model'])) {
            return null;
        }

        $class = WidgetSourceAccess::fromPermissionRow($this->input('model.id'));
        if ($class === null || WidgetSourceAccess::canonical($this->input('model.model')) !== $class) {
            $validator->errors()->add('model.model', __('validation.exists', ['attribute' => 'model']));

            return null;
        }

        if (! WidgetSourceAccess::canUse($this, $class)) {
            throw new AuthorizationException;
        }

        return $this->resolvedSourceClass = $class;
    }

    /** @param  class-string  $class */
    protected function validateSourceColumn(Validator $validator, string $class, string $field): void {
        if ($this->filled($field)
            && (LookupColumns::match($class, $this->input($field)) === null || ! WidgetSourceAccess::fieldsVisible($this, $class, [$this->input($field)]))) {
            $validator->errors()->add($field, __('validation.exists', ['attribute' => $field]));
        }
    }
}
