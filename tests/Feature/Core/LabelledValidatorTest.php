<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LabelledValidatorTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function fields(): array {
        return [
            'relasi bersarang'        => ['items.*.asset.id', ['items' => [[]]], 'Isian aset wajib diisi.'],
            'cabang pelanggan'        => ['customer_branch.id', [], 'Isian cabang pelanggan wajib diisi.'],
            'kunci asing'             => ['asset_category_id', [], 'Isian kategori aset wajib diisi.'],
            'camelCase'               => ['isPublic', [], 'Isian akses publik wajib diisi.'],
            'label khusus dipakai'    => ['items.*.quantity', ['items' => [[]]], 'Isian kuantitas barang wajib diisi.'],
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

    public function test_numeric_limit_stays_in_the_message(): void {
        app()->setLocale('id');

        $this->assertSame('Isian kurs harus lebih besar dari 0.', Validator::make(['exchange_rate' => -1], ['exchange_rate' => 'numeric|gt:0'])->errors()->first());
        $this->assertSame('Isian kurs harus kurang dari 100.5.', Validator::make(['exchange_rate' => 200], ['exchange_rate' => 'numeric|lt:100.5'])->errors()->first());
    }

    /** Zona bawaan perusahaan: Asia/Jakarta. */
    public function test_date_limit_with_time_uses_the_company_timezone(): void {
        app()->setLocale('id');

        $errors = Validator::make(['due' => '2026-01-01'], ['due' => ['date', 'after_or_equal:2027-01-01T00:19:28.136Z']])->errors();

        $this->assertStringContainsString('01-01-2027 07:19', $errors->first());
    }
}
