<?php

namespace Tests\Feature\Qa;

use App\Enums\FormStatus;
use App\Exceptions\User\SignatureProcessingException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\File;
use App\Models\User\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Number;
use Inertia\Support\SessionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QaE2eSessionFlashTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([LanguageMiddleware::class]);

        Route::middleware('web')->group(function () {
            Route::post('qa/flash', fn () => request()->validate(['name' => 'required']));
            Route::get('qa/flash', fn () => response()->json(session('errors')?->getBag('default')->keys() ?? []));
            Route::get('qa/background', fn () => response()->json([]));
            Route::get('qa/page', fn () => response('<p>halaman</p>'));
        });
    }

    private function inertiaHeaders(array $extra = []): array {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml', ...$extra];
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function backgroundRequests(): array {
        return [
            'polling JSON'     => [['Accept' => 'application/json']],
            'prefetch'         => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Purpose' => 'prefetch']],
            'deferred/parsial' => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Partial-Component' => 'X', 'X-Inertia-Partial-Data' => 'logs']],
        ];
    }

    /**
     * @dataProvider backgroundRequests
     */
    #[DataProvider('backgroundRequests')]
    public function test_validation_errors_survive_a_background_request_then_expire(array $headers): void {
        $this->post('qa/flash', [], $this->inertiaHeaders())->assertRedirect();
        // Permintaan latar membawa header Inertia yang sama versinya dengan halaman.
        $this->get('qa/background', isset($headers['X-Inertia']) ? $this->inertiaHeaders($headers) : $headers)->assertOk();

        $this->get('qa/flash', $this->inertiaHeaders())->assertExactJson(['name']);
        $this->get('qa/flash', $this->inertiaHeaders())->assertExactJson([]);
    }

    public function test_a_file_over_the_php_limit_is_rejected_with_a_clear_message(): void {
        Route::middleware('web')->post('qa/upload', fn () => File::uploadFile(request(), 'qa', fn () => null));
        $tooBig = new UploadedFile(__FILE__, 'besar.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

        $this->post('qa/upload', ['files' => [$tooBig], 'isPublic' => [0], 'name' => ['besar.pdf']])
            ->assertSessionHasErrors('files.0');

        $message = session('errors')->first('files.0');
        $this->assertStringNotContainsString('files.0', $message);
        $this->assertStringContainsString(Number::fileSize(UploadedFile::getMaxFilesize()), $message);
    }

    public function test_security_headers_are_set_and_authenticated_pages_are_not_stored(): void {
        $guest = $this->get('login');
        $guest->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeaderMissing('X-Powered-By');
        $this->assertStringNotContainsString('no-store', $guest->headers->get('Cache-Control'));

        $this->actingAs(User::factory()->create(['status' => FormStatus::ACTIVE]));
        $this->assertStringContainsString('no-store', $this->get('qa/page')->headers->get('Cache-Control'));
    }

    public function test_logout_clears_encrypted_inertia_history(): void {
        $this->actingAs(User::factory()->create(['status' => FormStatus::ACTIVE]));

        $this->post(route('logout'))->assertRedirect();

        $this->assertTrue(session(SessionKey::CLEAR_HISTORY));
    }

    public function test_history_is_encrypted_on_secure_requests_only(): void {
        $this->get('https://erp.example/login', $this->inertiaHeaders())->assertJsonPath('encryptHistory', true);
        $this->get('http://erp.lan/login', $this->inertiaHeaders())->assertJsonMissingPath('encryptHistory');
    }

    public function test_forgot_password_answers_the_same_for_every_email(): void {
        Notification::fake();
        $active  = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $invited = User::factory()->create(['status' => FormStatus::INVITED, 'password' => null]);

        // Aktif dua kali: yang kedua kena pembatas token per akun (RESET_THROTTLED).
        foreach (['tidak-ada@example.com', $invited->email, $active->email, $active->email] as $email) {
            $this->post(route('password.email'), ['email' => $email])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', __('auth.reset_link_sent'));
        }

        Notification::assertSentToTimes($active, ResetPassword::class, 1);
        Notification::assertNotSentTo($invited, ResetPassword::class);
    }

    public function test_reset_password_does_not_reveal_whether_the_email_exists(): void {
        $user    = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $payload = ['token' => 'salah', 'password' => 'password123', 'password_confirmation' => 'password123'];

        foreach ([$user->email, 'tidak-ada@example.com'] as $email) {
            $this->post(route('password.store'), [...$payload, 'email' => $email])
                ->assertSessionHasErrors(['email' => __('passwords.token')]);
        }
    }

    public function test_login_throttle_counts_usernames_that_do_not_exist(): void {
        $payload = ['usernameOrEmail' => 'tidak-ada', 'password' => 'salah'];

        for ($i = 0; $i < 5; $i++) {
            $this->post('login', $payload)->assertSessionHasErrors(['email' => trans('auth.failed')]);
        }

        $this->post('login', $payload);
        $this->assertStringNotContainsString(trans('auth.failed'), session('errors')->first('email'));
    }

    public function test_login_throttle_limits_one_ip_across_many_usernames(): void {
        for ($i = 0; $i < 30; $i++) {
            $this->post('login', ['usernameOrEmail' => "akun-{$i}", 'password' => 'salah'])->assertSessionHasErrors(['email' => trans('auth.failed')]);
        }

        $this->post('login', ['usernameOrEmail' => 'akun-baru', 'password' => 'salah']);
        $this->assertStringNotContainsString(trans('auth.failed'), session('errors')->first('email'));
    }

    public function test_signature_processing_messages_are_translated(): void {
        foreach (['unreadableImage', 'unsupportedFormat', 'noSignatureDetected', 'imageTooDark'] as $case) {
            $message = SignatureProcessingException::{$case}()->getMessage();
            $this->assertStringNotContainsString('signature.errors', $message);
        }
    }
}
