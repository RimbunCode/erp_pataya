<?php

namespace Tests\Feature\Core;

use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LabelledValidatorTest extends TestCase {
    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function fields(): array {
        return [
            'relasi bersarang'        => ['items.*.asset.id', ['items' => [[]]], 'Isian aset wajib diisi.'],
            'cabang pelanggan'        => ['customer_branch.id', [], 'Isian cabang pelanggan wajib diisi.'],
            'kunci asing'             => ['asset_category_id', [], 'Isian kategori aset wajib diisi.'],
            'camelCase'               => ['isPublic', [], 'Isian akses publik wajib diisi.'],
            'label khusus dipakai'    => ['items.*.quantity', ['items' => [[]]], 'Isian kuantitas item wajib diisi.'],
            'tanpa label sama sekali' => ['meta.zzz_yyy', [], 'Isian zzz yyy wajib diisi.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('fields')]
    public function test_message_uses_a_readable_label(string $field, array $data, string $expected): void {
        app()->setLocale('id');

        $this->assertSame($expected, Validator::make($data, [$field => 'required'])->errors()->first());
    }

    public function test_label_given_by_the_request_wins(): void {
        app()->setLocale('id');

        $this->assertSame(
            'Isian Nomor X wajib diisi.',
            Validator::make([], ['customer_branch.id' => 'required'], [], ['customer_branch.id' => 'Nomor X'])->errors()->first(),
        );
    }
}
