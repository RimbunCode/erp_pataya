<?php

namespace App\Services\Core\PrintTemplate;

use App\Models\Core\Currency;
use App\Models\Core\PrintTemplate;
use App\Models\Inventory\StockEntry;
use App\Services\Asset\MovedAssetNames;
use App\Services\Core\Approval\SignatureResolverService;
use App\Services\Core\Setting\LegacyPreferenceMap;
use App\Services\Handlebar\ArithmeticHelperService;
use App\Services\Handlebar\FormatHelperService;
use App\Services\Handlebar\LabelHelperService;
use App\Utils;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use LightnCandy\LightnCandy;

/**
 * Renders a print-template document into HTML entirely server-side (PHP),
 * without a browser. This is the PHP counterpart of
 * `resources/js/Pages/Core/Components/PrintPreview.jsx` +
 * `resources/js/lib/initHandlebar.js` — used where a browser/iframe is not
 * available (e.g. auto-attaching a PDF when a document finishes approval).
 *
 * Deliberately not guaranteed to be byte-identical to the JS render; see
 * design.md "Keputusan yang Sudah Dikonfirmasi" for why a formal parity
 * check between the two implementations is out of scope.
 */
class PrintTemplateRenderService {
    public function __construct(
        protected LabelHelperService $labelHelper,
        protected FormatHelperService $formatHelper,
        protected ArithmeticHelperService $arithmeticHelper,
        protected PrintTemplateSourceScoper $sourceScoper,
        protected RelationTrackerService $relationTracker,
    ) {}

    /**
     * Render dokumen seperti yang tampil di halaman cetak: relasi yang dipakai template dimuat lebih dulu, dan label
     * mengikuti bahasa template. Dipakai unduhan PDF, surel, dan lampiran otomatis saat disetujui.
     *
     * @param  \Closure(Model): void|null  $beforeRender  dijalankan sesudah relasi dimuat (mis. membuang kolom terbatas)
     */
    public function renderDocument(Model $doc, PrintTemplate $template, ?\Closure $beforeRender = null): string {
        // Metadata kolom berkunci kelas, sama dengan yang dikirim `Controller::print()` ke pratinjau.
        // `$template->columns` berbentuk list untuk editor dan tidak bisa dipakai memformat data.
        ['relations' => $relations, 'modelColumns' => $columns] = $this->relationTracker->validateRelations($doc::class, $template->getUsedRelations(), true);
        $doc->load($relations);
        if ($doc instanceof StockEntry) {
            $doc->reloadTargetWarehouses();
        }
        MovedAssetNames::apply($doc);
        MovedAssetNames::fillAssetLineItems($doc);
        // Tanpa ini penanda tangan memicu satu kueri per langkah. `loadMissing()` melempar untuk relasi yang tidak ada.
        if (method_exists($doc, 'approvalable')) {
            $doc->loadMissing('approvalable.steps.actedBy.signatureFile');
        }
        if (method_exists($doc, 'createdBy')) {
            $doc->loadMissing('createdBy.signatureFile');
        }
        $beforeRender?->__invoke($doc);

        $locale = app()->getLocale();
        app()->setLocale($template->default_language ?: 'en');

        try {
            return $this->render($doc, $template, collect($columns)->toArray(), ['doc_name' => Utils::documentName($doc->translateKey)]);
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * Render a document + its print template into a full HTML string,
     * including the letter head when configured, mirroring the `html`
     * produced by `PrintPreview.jsx`.
     *
     * @param  array<string, mixed>  $columns  `modelColumns` dari `RelationTrackerService`: [kelas => [nama => kolom]].
     */
    public function render(Model $doc, PrintTemplate $template, array $columns, array $docInfo = []): string {
        $preferences         = $this->resolvePreferences();
        $defaultCurrencyCode = $preferences['default_currency_id'] ?? null;

        // Bentuk JSON, sama dengan yang diterima pratinjau di browser: enum jadi nilainya, bukan objek.
        $raw  = json_decode($doc->toJson(), true);
        $data = $this->formatData($raw, $columns, [
            'model'               => $template->model,
            'lang'                => $template->default_language ?? 'en',
            'absoluteNumber'      => (bool) $template->show_absolute_values,
            'defaultCurrencyCode' => $defaultCurrencyCode,
            'currencySymbols'     => $this->resolveCurrencySymbols($columns, $defaultCurrencyCode, $raw),
        ]);

        $context = [
            'lang'     => $template->default_language ?? 'en',
            'modelDoc' => $template->model,
            'columns'  => $columns,
            'company'  => $preferences,
            'docInfo'  => $docInfo,
            // Bukan objek model: template membaca lewat ArrayAccess, yang melewati `makeHidden()`.
            'document'    => $raw,
            'documentRef' => new PrintDocumentRef($doc),
            'doc'         => $data,
        ];

        $html = '';
        $css  = '';

        if (! $template->is_letter_head && $template->letterHead) {
            $letterHead = $template->letterHead;
            $html .= $this->compileHandlebars(
                $this->sourceScoper->scopeHtml($letterHead->html, PrintTemplateSourceScoper::LETTER_HEAD_SCOPE),
                $context,
            );
            $css .= $this->sourceScoper->scopeCss($letterHead->css, PrintTemplateSourceScoper::LETTER_HEAD_SCOPE);
        }

        $html .= $this->compileHandlebars(
            $this->sourceScoper->scopeHtml($template->html, PrintTemplateSourceScoper::TEMPLATE_SCOPE),
            $context,
        );
        $css .= $this->sourceScoper->scopeCss($template->css, PrintTemplateSourceScoper::TEMPLATE_SCOPE);

        return '<style>' . $css . $this->sourceScoper->layoutCss($template) . '</style>' . $html;
    }

    /**
     * Compile a Handlebars template source with this service's helper set
     * and render it against the given context.
     *
     * lightncandy compiles Handlebars into a PHP source string rather than
     * rendering directly — eval() turns that source into a callable
     * renderer, which is then invoked with the context.
     *
     * @param  array<string, mixed>  $context
     */
    protected function compileHandlebars(string $templateSource, array $context): string {
        if (trim($templateSource) === '') {
            return '';
        }

        $phpCode = LightnCandy::compile($templateSource, [
            'flags'   => LightnCandy::FLAG_HANDLEBARSJS | LightnCandy::FLAG_ERROR_LOG,
            'helpers' => $this->helpers(),
        ]);

        if ($phpCode === false) {
            return '';
        }

        // eval() here runs PHP source *generated by lightncandy's own
        // compiler* from the Handlebars template — this is how lightncandy
        // is designed to be used (compile() returns source, not a callable;
        // see its README). It is not evaluating arbitrary user input: the
        // Handlebars source (`PrintTemplate.html`/`letterHead.html`) is
        // authored through the internal print-template editor by
        // authenticated staff with template-edit permission, not by
        // arbitrary end users — the same trust boundary that already
        // applies to the existing client-side `Handlebars.compile()` call
        // in PrintPreview.jsx, which this method mirrors server-side.
        $renderer = eval($phpCode);

        if (! is_callable($renderer)) {
            return '';
        }

        return $renderer($context);
    }

    /**
     * Helper Handlebars untuk render sisi server.
     *
     * PENTING: lightncandy tidak memanggil closure ini secara langsung,
     * melainkan menyalin KODE SUMBER-nya ke dalam PHP yang ia hasilkan, lalu
     * kode gabungan itu di-eval. Dua akibatnya, dan keduanya pernah menggagalkan
     * seluruh render sisi server:
     *
     * 1. Setiap helper WAJIB ditulis sebagai `function () { ... }`, tidak boleh
     *    `fn () => ...`. Pembaca lightncandy tidak mengenali sintaks arrow
     *    function sehingga menyisakan `=>` menggantung, dan eval gagal dengan
     *    "ParseError: syntax error, unexpected token \"=>\"".
     *
     * 2. Setiap helper harus BERDIRI SENDIRI: tidak boleh memakai `$this`
     *    maupun variabel `use`, karena konteks asalnya tidak ikut tersalin.
     *    Memakai `use` menghasilkan "ErrorException: Undefined variable".
     *    Kebergantungan diambil lewat `app()` di dalam closure.
     *
     * 3. Nama kelas pada `app()` ditulis sebagai STRING LITERAL, bukan
     *    `NamaKelas::class`. Konteks `use` berkas ini tidak ikut tersalin, jadi
     *    nama pendek gagal diresolusi ("Target class [X] does not exist") — dan
     *    lightncandy menelan kegagalan itu menjadi string kosong alih-alih
     *    melempar, sehingga tidak terlihat. Nama lengkap dengan `::class` pun
     *    tidak bertahan: fixer `fully_qualified_strict_types` milik Pint
     *    memendekkannya kembali pada format berikutnya. String literal tidak
     *    disentuh Pint.
     *
     * Semua bentuk di atas sama-sama callable yang sah bagi PHP, jadi tidak ada
     * analisis statis yang dapat menangkap perbedaannya. Penjaganya adalah
     * PrintTemplateRenderServiceHelpersTest.
     *
     * @return array<string, callable>
     */
    protected function helpers(): array {
        return [
            'relation' => function ($payload) {
                // Nama kelas sebagai string, bukan `Utils::` maupun
                // `\App\Utils::`: keduanya dipendekkan kembali oleh fixer
                // fully_qualified_strict_types milik Pint pada format
                // berikutnya, dan nama pendek tidak dapat diresolusi di
                // konteks tersalin.
                return \call_user_func(['App\Utils', 'convertTemplateLink'], $payload);
            },
            'label' => function ($path, $options) {
                return app('App\Services\Handlebar\LabelHelperService')->getLabel(
                    (string) $path,
                    $options['data']['root']['columns'] ?? [],
                    $options['data']['root']['lang'] ?? 'en',
                    $options['data']['root']['modelDoc'] ?? null,
                );
            },
            'trans' => function ($payload) {
                return is_string($payload)
                    ? \call_user_func(['App\Utils', 'translate'], $payload)
                    : ($payload['title'] ?? \call_user_func(['App\Utils', 'translate'], $payload['titleTrans'] ?? '') ?? $payload['name'] ?? '');
            },
            'companyDetail' => function ($key, $options) {
                return $options['data']['root']['company'][$key] ?? '';
            },
            // No custom `each` override here (unlike initHandlebar.js, which
            // overrides {{#each}} solely to inject a 1-based `idx` onto each
            // item). lightncandy compiles {{#each}} as a builtin block
            // construct rather than a plain registered helper, so redefining
            // it under `helpers` risks silently not taking effect or
            // conflicting with the compiled builtin. `idx` is instead
            // injected directly onto array items during formatData() (see
            // below), so templates using {{this.idx}} inside {{#each}}
            // still work without needing to override the block helper.
            'infoColumns' => function ($context, $options) {
                if (! $context) {
                    return $options['fn']($context);
                }
                $type   = $options['hash']['type'] ?? 'data';
                $oriKey = $options['hash']['key'] ?? '';
                $data   = collect($context)->firstWhere('type', $type)['columns'] ?? null;

                foreach (array_filter(explode('.', $oriKey)) as $key) {
                    $data = collect($data ?? [])->firstWhere('name', $key)['columns'] ?? null;
                }

                $extract = $options['hash']['extract'] ?? null;
                $reduced = collect($data ?? [])->mapWithKeys(function ($col) use ($extract) {
                    return [
                        $col['name'] => $extract ? ($col[$extract] ?? null) : $col,
                    ];
                })->all();

                return $options['fn']($reduced);
            },
            'formatDate' => function ($value, $format, $options = null) {
                $lang = is_array($options) ? ($options['data']['root']['lang'] ?? null) : null;

                return app('App\Services\Handlebar\FormatHelperService')->formatDate($value, $format, $lang);
            },
            'formatCurrency' => function ($value, $currency, $options = null) {
                return app('App\Services\Handlebar\FormatHelperService')->formatCurrency($value, $currency, $options['data']['root']['lang'] ?? null);
            },
            'formatNumber' => function ($value, $decimals, $options = null) {
                return app('App\Services\Handlebar\FormatHelperService')->formatNumber($value, (int) $decimals, $options['data']['root']['lang'] ?? null);
            },
            'uppercase' => function ($value) {
                return is_string($value) ? mb_strtoupper($value) : '';
            },
            'multiply' => function ($a, $b, $options = null) {
                return app('App\Services\Handlebar\ArithmeticHelperService')->multiply($a, $b, $options['data']['root']['lang'] ?? null);
            },
            'subtract' => function ($a, $b, $options = null) {
                return app('App\Services\Handlebar\ArithmeticHelperService')->subtract($a, $b, $options['data']['root']['lang'] ?? null);
            },
            'add' => function ($a, $b, $options = null) {
                return app('App\Services\Handlebar\ArithmeticHelperService')->add($a, $b, $options['data']['root']['lang'] ?? null);
            },
            'divide' => function ($a, $b, $options = null) {
                return app('App\Services\Handlebar\ArithmeticHelperService')->divide($a, $b, $options['data']['root']['lang'] ?? null);
            },
            // Kode closure ini disalin apa adanya ke keluaran ter-compile yang
            // dijalankan lewat eval() di luar konteks objek ini, sehingga
            // `$this` tidak tersedia dan nama kelas pendek tidak dapat
            // diresolusi. Service-nya diambil lewat container dengan nama
            // lengkap berbentuk string, sama seperti helper di atas.
            'approvalSignature' => function () {
                return app('App\Services\Core\PrintTemplate\PrintTemplateRenderService')
                    ->renderSignatureSlot(...func_get_args());
            },
        ];
    }

    /**
     * Render slot tanda tangan penandatangan final (FR8, FR9).
     *
     * Menerima `$options` Handlebars apa adanya supaya closure helper-nya
     * tetap satu baris. Helper ini TIDAK punya argumen posisional: yang
     * tercetak selalu penandatangan final, sehingga step tidak dapat
     * dipilih dari template (FR8a). Argumen posisional pada template lama
     * diabaikan, bukan digagalkan.
     */
    /**
     * Dipanggil dari closure helper `approvalSignature` lewat container, bukan
     * lewat `$this`: kode closure itu disalin ke keluaran ter-compile
     * lightncandy dan dieval di luar konteks objek ini. Karena itu method ini
     * harus publik.
     */
    public function renderSignatureSlot(mixed $options = null): string {
        // lightncandy menggeser $options ke argumen berikutnya bila template
        // sempat menuliskan argumen posisional. Ambil elemen terakhir yang
        // berbentuk options, jadi `{{approvalSignature}}` dan
        // `{{approvalSignature 2}}` sama-sama bekerja.
        if (! \is_array($options) || ! isset($options['data'])) {
            $options = \func_num_args() > 0 ? (\func_get_args()[\func_num_args() - 1] ?? []) : [];
        }

        if (! \is_array($options)) {
            return '';
        }

        $ref      = $options['data']['root']['documentRef'] ?? null;
        $document = $ref instanceof PrintDocumentRef ? $ref->model() : null;

        if ($document === null) {
            return '';
        }

        // role="creator" memilih pembuat dokumen; nilai lain, termasuk tidak
        // diisi, tetap memakai penandatangan final seperti sebelumnya.
        $resolver  = app(SignatureResolverService::class);
        $signature = ($options['hash']['role'] ?? null) === 'creator'
            ? $resolver->resolveCreatorSignature($document)
            : $resolver->resolveFinalSignature($document);

        if ($signature === null) {
            return '';
        }

        $showName = (bool) ($options['hash']['showName'] ?? false);
        $showDate = (bool) ($options['hash']['showDate'] ?? false);

        return $this->buildSignatureHtml($signature, $showName, $showDate);
    }

    /**
     * Susun HTML slot tanda tangan. Dipakai bersama oleh helper dan
     * pratinjau, sehingga tata letaknya tidak bercabang.
     *
     * @param  array{image: string|null, name: string|null, date: string|null, hasSignature: bool}  $signature
     */
    protected function buildSignatureHtml(array $signature, bool $showName, bool $showDate): string {
        $parts = [];

        if ($signature['hasSignature']) {
            $parts[] = sprintf(
                '<img src="%s" alt="%s" style="max-height:58px;display:block;margin:0 auto;" />',
                e($signature['image']),
                e(__('user/signature.preview_alt')),
            );
        } elseif ($signature['name'] !== null) {
            // Fallback FR9: nama DAN tanggal dalam bentuk teks, bukan slot
            // kosong menggantung. Keduanya ikut tanpa memandang showName /
            // showDate, karena tanpa gambar tidak ada apa pun yang menandai
            // siapa yang menyetujui dan kapan.
            $parts[] = sprintf('<span style="display:block;">%s</span>', e($signature['name']));

            if ($signature['date'] !== null) {
                $parts[] = sprintf('<span style="display:block;">%s</span>', e($signature['date']));
            }

            return '<div class="approval-signature">' . implode('', $parts) . '</div>';
        }

        if ($showName && $signature['name'] !== null) {
            $parts[] = sprintf('<span style="display:block;">%s</span>', e($signature['name']));
        }

        if ($showDate && $signature['date'] !== null) {
            $parts[] = sprintf('<span style="display:block;">%s</span>', e($signature['date']));
        }

        if ($parts === []) {
            return '';
        }

        return '<div class="approval-signature">' . implode('', $parts) . '</div>';
    }

    /**
     * PHP port of formatData() in PrintPreview.jsx — formats a document's
     * raw field values per column type (relation, date/time/datetime,
     * boolean, formStatus, string, currency/number) so they render the same
     * way the client-side preview does.
     *
     * Also injects a 1-based `idx` onto items of any `relations` (array)
     * field, since this render path does not override the Handlebars
     * `{{#each}}` block helper (see helpers() for why) — this is the PHP
     * equivalent of `context[i].idx = i + 1` in the JS `each` override.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $columns
     * @param  array{model?: string, lang?: string, absoluteNumber?: bool, defaultCurrencyCode?: mixed, currencySymbols?: array<string, string>}  $opts
     * @return array<string, mixed>
     */
    protected function formatData(array $data, array $columns, array $opts = []): array {
        $cols = $columns[$opts['model'] ?? ''] ?? null;
        if ($cols === null) {
            return $data;
        }

        $newData = [];

        foreach ($data as $key => $value) {
            if ($key === 'templateLink') {
                $newData[$key] = $value;

                continue;
            }

            $col = $cols[$key] ?? null;
            if ($col === null) {
                $newData[$key] = $value;

                continue;
            }

            // Nilai gabungan (mis. rentang `rent_date`) dan relasi kosong dibiarkan, seperti di pratinjau.
            $type = $col['type'] ?? null;
            if ($type === 'relation' ? ! is_array($value) : ($type !== 'relations' && is_array($value))) {
                $newData[$key] = $value;

                continue;
            }

            $newData[$key] = match ($type) {
                'relation'  => $this->formatData($value, $columns, [...$opts, 'model' => $col['related']]),
                'relations' => array_values(array_map(
                    fn ($item, $index) => [
                        ...$this->formatData((array) $item, $columns, [...$opts, 'model' => $col['related']]),
                        'idx' => $index + 1,
                    ],
                    (array) $value,
                    array_keys((array) $value),
                )),
                'date', 'time', 'datetime' => $this->formatDateTimeValue($value, $col['type'], $opts['lang'] ?? 'en'),
                'boolean'                  => "<input type='checkbox' " . ($value ? 'checked' : '') . '>',
                'formStatus'               => __("status.{$value}"),
                'string'                   => $this->formatStringValue($value, $col),
                'currency', 'number'       => $this->formatNumericValue($value, $col, $data, $opts),
                // Kuantitas berkolom desimal; nol dibiarkan angka supaya `{{#if}}` tetap membacanya kosong. Kembaran JS: `formatData`.
                'numeric' => str_ends_with((string) $key, 'quantity') && (float) $value !== 0.0
                    ? $this->formatNumericValue($value, $col, $data, $opts)
                    : $value,
                default                    => $value,
            };
        }

        return $newData;
    }

    protected function formatDateTimeValue(mixed $value, string $type, string $lang): string {
        if ($value === null || $value === '') {
            return '';
        }

        $date = Carbon::parse((string) $value, 'UTC')->locale($lang);

        return match ($type) {
            'date'  => $date->translatedFormat('d F Y'),
            'time'  => $date->translatedFormat('H:i'),
            default => $date->translatedFormat('d F Y H:i'),
        };
    }

    /**
     * @param  array<string, mixed>  $col
     */
    protected function formatStringValue(mixed $value, array $col): mixed {
        // Isian kosong tetap kosong, bukan kunci bahasa (dan baris bersyarat di template tetap tersembunyi).
        if (isset($col['valueTrans']) && $value !== null && $value !== '') {
            return Utils::translate("{$col['valueTrans']}.{$value}");
        }
        if (isset($col['parse'])) {
            return $col['parse'][(string) $value] ?? '';
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $col
     * @param  array<string, mixed>  $rowData
     * @param  array<string, mixed>  $opts
     */
    protected function formatNumericValue(mixed $value, array $col, array $rowData, array $opts): mixed {
        if (! is_numeric($value)) {
            return $value;
        }

        $number = (float) $value;
        if ($opts['absoluteNumber'] ?? false) {
            $number = abs($number);
        }

        $prefix = '';
        if (($col['type'] ?? null) === 'currency') {
            $symbol = $this->resolveCurrencySymbol($col, $rowData, $opts);
            $prefix = $symbol !== '' ? "{$symbol} " : '';
        }

        $scale = (int) ($col['decimalScale'] ?? $this->naturalScale($number, ($col['type'] ?? null) === 'currency'));

        return $prefix . $this->formatHelper->formatForLanguage($number, $scale, $opts['lang'] ?? null);
    }

    /**
     * Desimal bila kolom tidak menetapkannya: sesuai nilainya (maks. 6), uang berpecahan selalu 2. Membulatkan ke 0
     * mencetak jumlah barang dan harga yang salah. Kembaran JS: `naturalScale` di printTemplateRender.js.
     */
    private function naturalScale(float $number, bool $money): int {
        $fraction = explode('.', rtrim(rtrim(number_format(abs($number), 6, '.', ''), '0'), '.'))[1] ?? '';

        return $money && $fraction !== '' ? 2 : strlen($fraction);
    }

    /**
     * PHP port of resolveCurrencySymbol() in PrintPreview.jsx — resolution
     * precedence: column's own currencyCode → row's `currency` field →
     * row's `currency_code` field → the document's default currency.
     *
     * @param  array<string, mixed>  $col
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $opts
     */
    protected function resolveCurrencySymbol(array $col, array $data, array $opts): string {
        $symbols = $opts['currencySymbols'] ?? [];

        $colCurrency = $col['currencyCode'] ?? null;
        if ($colCurrency) {
            return is_array($colCurrency)
                ? ($colCurrency['symbol'] ?? $symbols[$colCurrency['code']] ?? '')
                : ($symbols[$colCurrency] ?? '');
        }

        $rowCurrency = $data['currency'] ?? null;
        if ($rowCurrency) {
            return is_array($rowCurrency)
                ? ($rowCurrency['symbol'] ?? $symbols[$rowCurrency['code']] ?? '')
                : ($symbols[$rowCurrency] ?? '');
        }

        $rowCurrencyCode = $data['currency_code'] ?? null;
        if (is_string($rowCurrencyCode) && $rowCurrencyCode !== '') {
            return $symbols[strtoupper($rowCurrencyCode)] ?? '';
        }

        return $symbols[$opts['defaultCurrencyCode'] ?? ''] ?? '';
    }

    /**
     * PHP port of collectCurrencyCodes() + the synchronous symbol lookup
     * that replaces PrintPreview.jsx's async getCurrencyConfig() call —
     * server-side rendering has no equivalent of a React effect, so symbols
     * are resolved with one query up front instead.
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, string>
     */
    protected function resolveCurrencySymbols(array $columns, mixed $defaultCurrencyCode, array $data = []): array {
        $codes = [];

        foreach ($columns as $modelColumns) {
            if (! is_array($modelColumns)) {
                continue;
            }
            foreach ($modelColumns as $col) {
                if (($col['type'] ?? null) !== 'currency') {
                    continue;
                }
                $cc = $col['currencyCode'] ?? null;
                if (is_string($cc) && $cc !== '') {
                    $codes[] = $cc;
                } elseif (is_array($cc) && ! empty($cc['code']) && empty($cc['symbol'])) {
                    $codes[] = $cc['code'];
                }
            }
        }

        if ($defaultCurrencyCode) {
            $codes[] = $defaultCurrencyCode;
        }

        $collectDataCodes = function (array $values) use (&$collectDataCodes, &$codes): void {
            if (isset($values['currency_code']) && is_string($values['currency_code']) && $values['currency_code'] !== '') {
                $codes[] = strtoupper($values['currency_code']);
            }

            foreach ($values as $value) {
                if (is_array($value)) {
                    $collectDataCodes($value);
                }
            }
        };
        $collectDataCodes($data);

        if (empty($codes)) {
            return [];
        }

        return Currency::query()->whereIn('code', array_unique(array_map('strtoupper', $codes)))->pluck('symbol', 'code')->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolvePreferences(): array {
        return LegacyPreferenceMap::build();
    }
}
