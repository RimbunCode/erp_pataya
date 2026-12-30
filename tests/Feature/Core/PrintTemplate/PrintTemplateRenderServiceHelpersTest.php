<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Enums\FormStatus;
use App\Models\Core\PrintTemplate;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LightnCandy\LightnCandy;
use Tests\Support\CreatesModuleSettingTables;
use Tests\TestCase;

/**
 * Menjaga agar setiap helper Handlebars sisi server tetap dapat dikompilasi
 * lightncandy.
 *
 * lightncandy tidak memanggil closure helper secara langsung: ia menyalin KODE
 * SUMBER closure itu ke dalam PHP yang ia hasilkan, lalu kode gabungan tersebut
 * di-eval. Closure berbentuk `fn () => ...` tidak terbaca utuh oleh pembacanya,
 * menyisakan `=>` menggantung sehingga eval gagal dengan
 * "ParseError: syntax error, unexpected token \"=>\"". Closure berbentuk
 * `function () { ... }` terbaca.
 *
 * Keduanya callable yang setara bagi PHP, jadi tidak ada analisis statis yang
 * dapat menangkap perbedaan ini — hanya menjalankan kompilasi yang membuktikan.
 * Itulah sebabnya cacat ini sempat lolos: test render yang ada hanya menguji
 * formatData(), bukan jalur kompilasi.
 */
class PrintTemplateRenderServiceHelpersTest extends TestCase {
    use CreatesModuleSettingTables;

    protected PrintTemplateRenderService $service;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table): void {
                $table->string('code', 10)->primary();
                $table->string('name');
                $table->string('symbol')->nullable();
                $table->string('number_format')->nullable();
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('preferences')) {
            Schema::create('preferences', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->text('value');
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        if (DB::table('currencies')->where('code', 'IDR')->doesntExist()) {
            DB::table('currencies')->insert([
                'code'       => 'IDR',
                'name'       => 'Indonesian Rupiah',
                'symbol'     => 'Rp',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->createModuleSettingTables();
        $this->service = app(PrintTemplateRenderService::class);
    }

    /**
     * @return array<string, callable>
     */
    protected function helpers(): array {
        $method = new \ReflectionMethod($this->service, 'helpers');

        return $method->invoke($this->service);
    }

    public function test_render_includes_scoped_styles_and_preserves_table_body(): void {
        $template = new PrintTemplate([
            'model'              => 'TestDocument',
            'html'               => '<body><table class="items"><tbody><tr><td>body</td></tr></tbody></table></body>',
            'css'                => 'body .items { border: 1px solid #000; }',
            'unit'               => 'cm',
            'font_family'        => 'Arial',
            'width'              => 21,
            'height'             => 29.7,
            'margin_top'         => 1,
            'margin_right'       => 1,
            'margin_bottom'      => 1,
            'margin_left'        => 1,
            'page_number'        => 'bottom_center',
            'page_number_format' => ':page / :total',
        ]);
        $document = new class extends Model
        {
            protected $guarded = [];
        };
        $document->id = 1;

        $html = $this->service->render($document, $template, []);

        $this->assertStringContainsString('<style>', $html);
        $this->assertStringContainsString('.pt-scope--template .items', $html);
        $this->assertStringContainsString('<tbody>', $html);
        $this->assertStringContainsString('<td>body</td>', $html);
        $this->assertStringContainsString("font-family: 'Arial', sans-serif", $html);
        $this->assertStringContainsString('@bottom-center', $html);
    }

    public function test_render_formats_enum_cast_values(): void {
        $document = new class extends Model
        {
            protected $guarded = [];
            protected $casts   = ['status' => FormStatus::class];
        };
        $document->id     = 1;
        $document->status = FormStatus::cases()[0];
        $template         = new PrintTemplate(['model' => $document::class, 'html' => '<p>{{doc.status}}</p>']);

        $html = $this->service->render($document, $template, [$document::class => ['status' => ['type' => 'formStatus']]]);

        $this->assertStringContainsString('<p>' . __('status.' . FormStatus::cases()[0]->value) . '</p>', $html);
    }

    /**
     * Mengompilasi template yang memanggil satu helper, lalu meng-eval hasilnya
     * persis seperti renderTemplate() melakukannya.
     *
     * @param  array<string, callable>  $helpers
     */
    protected function compileAndEval(string $templateSource, array $helpers): callable {
        $phpCode = LightnCandy::compile($templateSource, [
            'flags'   => LightnCandy::FLAG_HANDLEBARSJS | LightnCandy::FLAG_ERROR_LOG,
            'helpers' => $helpers,
        ]);

        $this->assertNotFalse($phpCode, 'lightncandy gagal mengompilasi template.');

        $renderer = eval($phpCode);

        $this->assertIsCallable($renderer, 'Hasil eval bukan callable.');

        return $renderer;
    }

    /**
     * @return array<int, array{0: string}>
     */
    public static function helperNameProvider(): array {
        return [
            'relation'       => ['relation'],
            'label'          => ['label'],
            'trans'          => ['trans'],
            'companyDetail'  => ['companyDetail'],
            'infoColumns'    => ['infoColumns'],
            'formatDate'     => ['formatDate'],
            'formatCurrency' => ['formatCurrency'],
            'formatNumber'   => ['formatNumber'],
            'uppercase'      => ['uppercase'],
            'multiply'       => ['multiply'],
            'subtract'       => ['subtract'],
            'add'            => ['add'],
            'divide'         => ['divide'],
        ];
    }

    /**
     * Tiap helper diuji sendiri-sendiri supaya kegagalan menyebut helper mana
     * yang bermasalah, bukan sekadar "kompilasi gagal".
     *
     * `infoColumns` adalah block helper, jadi dipanggil dengan `{{#...}}`;
     * memanggilnya sebagai helper biasa membuatnya mengeluh soal `$options['fn']`
     * yang tidak ada.
     *
     * @dataProvider helperNameProvider
     */
    public function test_each_registered_helper_compiles(string $name): void {
        $helpers = $this->helpers();

        $this->assertArrayHasKey($name, $helpers, "Helper '{$name}' tidak terdaftar lagi.");

        $template = $name === 'infoColumns'
            ? '{{#infoColumns value}}x{{/infoColumns}}'
            : '{{' . $name . ' "x"}}';

        $renderer = $this->compileAndEval($template, [$name => $helpers[$name]]);

        $this->assertIsString($renderer([]));
    }

    public function test_all_helpers_compile_together(): void {
        $renderer = $this->compileAndEval('{{uppercase "x"}}', $this->helpers());

        $this->assertSame('X', $renderer([]));
    }

    /**
     * Dengan FLAG_ERROR_LOG (yang dipakai renderTemplate), lightncandy MENELAN
     * kegagalan di dalam helper — kelas tak ditemukan, variabel tak
     * terdefinisi — menjadi string kosong dan hanya mencatatnya ke error_log.
     * Pemeriksaan hasil saja karena itu tidak cukup: helper yang rusak tetap
     * "mengembalikan string".
     *
     * Di sini dipakai FLAG_ERROR_EXCEPTION supaya kegagalan yang sama MELEMPAR,
     * sehingga terlihat sebagai test merah. Tanpa test ini, sebuah merge yang
     * menimpa nama kelas lengkap dengan nama pendek lolos tanpa satu pun test
     * memerah — persis yang terjadi saat branch approval-signature
     * digabungkan: `\App\Utils` kembali menjadi `Utils`.
     *
     * @dataProvider helperNameProvider
     */
    public function test_helper_does_not_fail_at_runtime(string $name): void {
        $helpers = $this->helpers();

        $template = $name === 'infoColumns'
            ? '{{#infoColumns value}}x{{/infoColumns}}'
            : '{{' . $name . ' "x" "y"}}';

        $phpCode = LightnCandy::compile($template, [
            'flags'   => LightnCandy::FLAG_HANDLEBARSJS,
            'helpers' => [$name => $helpers[$name]],
        ]);

        $this->assertNotFalse($phpCode, "lightncandy gagal mengompilasi helper '{$name}'.");

        $renderer = eval($phpCode);

        try {
            // Mode debug dibaca dari argumen kedua saat render, bukan dari flag
            // kompilasi: kode ter-compile menuliskannya sebagai
            // `isset($options['debug']) ? $options['debug'] : 1`. Nilai 2
            // (Runtime::DEBUG_ERROR_EXCEPTION) membuat kegagalan helper
            // dilempar alih-alih ditelan menjadi string kosong.
            $renderer(['value' => []], ['debug' => 2]);
        } catch (\Throwable $e) {
            $this->fail(
                "Helper '{$name}' gagal saat dijalankan: {$e->getMessage()}\n"
                . 'Penyebab lazimnya nama kelas pendek (harus string literal lengkap, '
                . "mis. app('App\\Services\\Handlebar\\FormatHelperService')) "
                . 'atau variabel yang ditangkap lewat `use`.',
            );
        }

        $this->addToAssertionCount(1);
    }

    /**
     * companyDetail dipakai kop surat, sehingga kegagalannya berdampak pada
     * hampir seluruh template cetak. Diuji dengan data sungguhan, bukan hanya
     * kompilasinya.
     */
    public function test_company_detail_helper_reads_root_company(): void {
        $renderer = $this->compileAndEval('{{companyDetail "name"}}', $this->helpers());

        $this->assertSame('PATAYA', $renderer(['company' => ['name' => 'PATAYA']]));
    }

    public function test_uppercase_helper_returns_uppercased_value(): void {
        $renderer = $this->compileAndEval('{{uppercase value}}', $this->helpers());

        $this->assertSame('QUOTATION', $renderer(['value' => 'quotation']));
    }

    /**
     * Helper yang memanggil service lain hanya dapat meresolusinya lewat `app()`
     * dengan nama kelas lengkap, karena konteks namespace tidak ikut tersalin.
     * Nama pendek menghasilkan "Target class [X] does not exist", dan
     * lightncandy MENELAN kegagalan itu menjadi string kosong alih-alih
     * melempar — sehingga test yang hanya memeriksa "hasilnya string" tetap
     * lolos. Karena itu hasilnya harus diperiksa nilainya.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function serviceBackedHelperProvider(): array {
        return [
            'multiply' => ['{{multiply a b}}', ['a' => 6, 'b' => 7], '42'],
            'add'      => ['{{add a b}}', ['a' => 20, 'b' => 22], '42'],
            'subtract' => ['{{subtract a b}}', ['a' => 50, 'b' => 8], '42'],
            'divide'   => ['{{divide a b}}', ['a' => 84, 'b' => 2], '42'],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     *
     * @dataProvider serviceBackedHelperProvider
     */
    public function test_service_backed_helper_resolves_its_dependency(
        string $template,
        array $context,
        string $expected,
    ): void {
        $renderer = $this->compileAndEval($template, $this->helpers());
        $result   = $renderer($context);

        $this->assertNotSame(
            '',
            $result,
            'Helper mengembalikan string kosong: kebergantungannya kemungkinan gagal diresolusi '
            . '(nama kelas harus lengkap, mis. \\App\\Services\\Handlebar\\ArithmeticHelperService).',
        );
        $this->assertSame($expected, $result);
    }

    /**
     * Penjaga langsung terhadap penyebabnya: closure arrow tidak boleh dipakai
     * sebagai helper, berapa pun jumlah helper yang ada. Tanpa test ini, helper
     * baru yang ditulis dengan `fn () =>` akan lolos review dan baru ketahuan
     * saat lampiran PDF gagal di produksi.
     */
    public function test_no_helper_is_defined_as_arrow_function(): void {
        $offenders = [];

        foreach ($this->helpers() as $name => $helper) {
            $reflection = new \ReflectionFunction($helper);
            $file       = $reflection->getFileName();
            $start      = $reflection->getStartLine();

            if ($file === false || $start === false) {
                continue;
            }

            $line = file($file)[$start - 1] ?? '';

            if (preg_match('/\bfn\s*\(/', $line)) {
                $offenders[] = "{$name} (baris {$start})";
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Helper berikut memakai arrow function dan akan menggagalkan eval lightncandy: \n- "
            . implode("\n- ", $offenders)
            . "\nGunakan function () { return ...; } sebagai gantinya.",
        );
    }

    /**
     * Penjaga terhadap penyebab kedua: closure helper tersalin tanpa konteks
     * asalnya, sehingga variabel `use` tidak ikut terbawa dan pemanggilannya
     * gagal dengan "Undefined variable". Kebergantungan diambil lewat `app()`
     * di dalam badan closure.
     *
     * Yang diperiksa adalah variabel `use` dan PEMAKAIAN `$this` di dalam badan,
     * bukan keterikatan `$this` itu sendiri: closure yang ditulis di dalam
     * sebuah method selalu terikat otomatis, dan ikatan yang tidak dipakai
     * tidak menimbulkan masalah apa pun saat kodenya disalin.
     */
    public function test_no_helper_closure_captures_outer_context(): void {
        $offenders = [];

        foreach ($this->helpers() as $name => $helper) {
            $reflection = new \ReflectionFunction($helper);
            $captured   = $reflection->getStaticVariables();

            if ($captured !== []) {
                $offenders[] = $name . ' (use: ' . implode(', ', array_keys($captured)) . ')';
            }

            $file  = $reflection->getFileName();
            $start = $reflection->getStartLine();
            $end   = $reflection->getEndLine();

            if ($file === false || $start === false || $end === false) {
                continue;
            }

            $body = implode('', array_slice(file($file), $start - 1, $end - $start + 1));

            if (preg_match('/\$this\s*->/', $body)) {
                $offenders[] = $name . ' (memakai $this)';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Helper berikut membawa konteks dari luar dan akan gagal saat dieval lightncandy: \n- "
            . implode("\n- ", $offenders)
            . "\nAmbil kebergantungan lewat app(\\Nama\\Kelas\\Lengkap::class) di dalam closure.",
        );
    }
}
