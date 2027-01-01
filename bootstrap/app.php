<?php
use App\Console\Commands\Feature;
use App\Console\Commands\ModelCacheCommand;
use App\Exceptions\Core\BusinessRuleException;
use App\Exceptions\Core\NoUsableBranchException;
use App\Exceptions\Finances\TaxPeriodLockedException;
use App\Exceptions\Finances\UnmappedWithholdingRoleException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnsureUserHasUsableBranch;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleTheme;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Middleware\PreserveFlashOnBackgroundRequests;
use App\Http\Middleware\ResolveActiveDesk;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tighten\Ziggy\BladeRouteGenerator;

$temporaryPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'temp';

if (! is_dir($temporaryPath)) {
    mkdir($temporaryPath, 0755, true);
}

if (is_writable($temporaryPath)) {
    ini_set('sys_temp_dir', $temporaryPath);
    ini_set('upload_tmp_dir', $temporaryPath);
    putenv("TMP={$temporaryPath}");
    putenv("TEMP={$temporaryPath}");
}

return Application::configure(dirname(__DIR__))
    ->withEvents(discover: false)
    ->withRouting(
        channels: __DIR__ . '/../routes/channels.php',
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Cookie JS (plaintext) dikecualikan dari enkripsi via custom EncryptCookies
        // yang override isDisabled() — karena encryptCookies(except:[]) tidak support
        // prefix/glob, hanya exact match.
        $middleware->replaceInGroup('web', Illuminate\Cookie\Middleware\EncryptCookies::class, EncryptCookies::class);

        $middleware->web(append: [
            HandleTheme::class,
            PreserveFlashOnBackgroundRequests::class,
            SecurityHeaders::class,
            AddLinkHeadersForPreloadedAssets::class,
            HandleInertiaRequests::class,
            EnsureUserIsActive::class,
        ]);
        $middleware->alias([
            'app'           => AppMiddleware::class,
            'branch.active' => EnsureUserHasUsableBranch::class,
            'lang'          => LanguageMiddleware::class,
            'onboarded'     => EnsureUserIsOnboarded::class,
            'desk'          => ResolveActiveDesk::class,
        ]);

        // Pilihan cabang aktif (`BranchAccess::activate`) harus beres SEBELUM route-model binding: binding membaca model
        // ber-`HasBranch`, yang disaring menurut cabang aktif di sesi (SEC-10). Tanpa urutan ini, request pertama dengan
        // nilai sesi lama atau kosong memuat dokumen memakai nilai sebelum diperbaiki. `AppMiddleware` juga mengirim
        // halaman konfirmasi pindah cabang untuk GET rincian dan menolak tab basi (`X-Branch-Id`). Akibat pengurutan
        // prioritas, middleware ini berjalan sebelum `lang` dan `onboarded`: untuk GET dokumen, 403/404 atau halaman konfirmasi dari
        // konstruktor `Controller` dilempar sebelum kedua middleware itu (halaman galat memakai bahasa dari cookie `lang`
        // yang dibaca langsung, bukan dari middleware, dan pengguna yang belum onboarding mendapat galat itu, bukan
        // pengalihan). Selain itu tidak ada ketergantungan.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: AppMiddleware::class,
        );
        // `HandleInertiaRequests` harus sudah berjalan sebelum `AppMiddleware` melempar halaman konfirmasi/galat dari konstruktor
        // `Controller`: tanpa itu respons Inertia tersebut tidak membawa prop bersama (pengguna, ziggy, bahasa) dan layout gagal.
        $middleware->prependToPriorityList(
            before: AppMiddleware::class,
            prepend: HandleInertiaRequests::class,
        );
        // Pengguna nonaktif dikeluarkan sebelum cabang, izin, dan dokumennya dibaca.
        $middleware->prependToPriorityList(
            before: AppMiddleware::class,
            prepend: EnsureUserIsActive::class,
        );

        // Isi editor Tiptap disimpan sebagai JSON; memangkas tiap potongan teksnya menghilangkan spasi di sekitar teks tebal
        // dan placeholder (QA W11C-9). HTML pasangannya tetap dipangkas ujungnya.
        $middleware->trimStrings(except: ['*_json.*']);

        // Legacy SSO POST datang dari domain aplikasi lama (cross-origin) —
        // tidak mungkin membawa CSRF token app ini. Diamankan lewat HMAC
        // signature + TTL + one-time jti di LegacySsoController, bukan CSRF.
        $middleware->validateCsrfTokens(except: [
            'auth/legacy-sso',
        ]);
        //
    })
    ->withCommands([
        Feature::class,
        ModelCacheCommand::class,
    ])
    ->withExceptions(function (Exceptions $exceptions) {
        // Kunci masa pajak PPN (Finance Fase 6, Requirement 11.7): penolakan posting jurnal berakun PPN yang keluar dari approve
        // atau pembatalan dokumen menjadi galat validasi dengan pesan jelas, bukan halaman 500. Hanya exception ini; penolakan
        // periode lain (`ClosedPeriodException`) tidak berubah.
        $exceptions->map(TaxPeriodLockedException::class, fn (TaxPeriodLockedException $e): ValidationException => ValidationException::withMessages(['date' => $e->getMessage()]));
        $exceptions->map(BusinessRuleException::class, fn (BusinessRuleException $e): ValidationException => ValidationException::withMessages(['status' => $e->getMessage()]));
        // Akun peran yang belum dipetakan saat posting inline: 422 dengan pesan yang bisa ditindaklanjuti (W7-A1).
        $exceptions->map(UnresolvedAccountRoleException::class, fn (UnresolvedAccountRoleException $e): ValidationException => $e->toValidationException());
        $exceptions->map(UnmappedWithholdingRoleException::class, fn (UnmappedWithholdingRoleException $e): ValidationException => ValidationException::withMessages(['status' => $e->getMessage()]));
        // Dua simpan bersamaan lolos aturan `unique` pada request; indeks DB yang menang dijawab 422, bukan 500.
        $exceptions->map(UniqueConstraintViolationException::class, function (UniqueConstraintViolationException $e): Throwable {
            foreach ([
                'taxes_name_unique'                     => ['name', 'finances/taxes.columns.name'],
                'asset_categories_category_name_unique' => ['category_name', 'asset/category.columns.category_name'],
            ] as $index => [$field, $label]) {
                // MariaDB menyebut nama indeks, SQLite menyebut kolomnya.
                if (str_contains($e->getMessage(), $index) || str_contains($e->getMessage(), str_replace("_{$field}_unique", ".{$field}", $index))) {
                    return ValidationException::withMessages([$field => __('validation.unique', ['attribute' => __($label)])]);
                }
            }

            return $e;
        });
        // Dua simpan bersamaan (deadlock, lock timeout, atau galat 1020 MariaDB) sudah dibatalkan utuh oleh database: jawab 409
        // dengan ajakan mencoba lagi, bukan 500 berisi pesan SQL (QA V-27).
        // `render`, bukan `map`: exception aslinya tetap tercatat di log.
        // `PDOException` mencakup `QueryException`, `DeadlockException` (transaksi bersarang), dan galat mentah
        // `SAVEPOINT ... does not exist`: rollback bersarang sesudah deadlock yang menutupi galat aslinya (QA PUR-7, CLS-11).
        $exceptions->render(fn (PDOException $e, Request $request): ?Response => (new ConcurrencyErrorDetector)->causedByConcurrencyError($e) || preg_match('/SAVEPOINT \w+ does not exist/', $e->getMessage())
            ? ($request->expectsJson() || $request->hasHeader('X-Inertia')
                ? response()->json(['message' => __('core/errors.http.409')], 409)
                : response(__('core/errors.http.409'), 409))
            : null);
        // Jawaban 404 JSON seragam: tanpa pesan asli yang bisa menyebut kelas atau id.
        $exceptions->render(fn (NotFoundHttpException $e, Request $request): ?Response => $request->expectsJson()
            ? response()->json(['message' => __('core/errors.http.404')], 404)
            : null);
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if (
                config('app.debug')
                || $request->expectsJson()
                || ! $request->user()
                || $exception instanceof NoUsableBranchException
                || ! \in_array($response->getStatusCode(), [403, 404, 500, 503], true)
            ) {
                return $response;
            }

            // `@routes` sesudah render pertama hanya menulis tambahan rute tanpa `const Ziggy`: halaman galat tampil putih (QA UIX-1).
            BladeRouteGenerator::$generated = false;

            return Inertia::render('Error', [
                'status'       => $response->getStatusCode(),
                'useAppLayout' => true,
            ])->toResponse($request)->setStatusCode($response->getStatusCode());
        });
    })->create();
