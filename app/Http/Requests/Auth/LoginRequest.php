<?php

namespace App\Http\Requests\Auth;

use App\Enums\FormStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\User\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends BaseFormRequest {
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
            'usernameOrEmail' => ['required', 'string', 'max:255'],
            'password'        => ['required', 'string', 'max:72'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void {
        $this->ensureIsNotRateLimited();
        $login_type = filter_var($this->input('usernameOrEmail'), FILTER_VALIDATE_EMAIL)
            ? 'email'
            : 'username';

        $this->merge([
            $login_type => $this->input('usernameOrEmail'),
        ]);

        $inactive = false;
        $loggedIn = Auth::attemptWhen($this->only($login_type, 'password'), function (User $user) use (&$inactive): bool {
            $inactive = $user->status == FormStatus::INACTIVE;

            return ! $inactive;
        }, $this->boolean('remember'));

        if (! $loggedIn) {
            // Akun yang tidak ada, tanpa kata sandi, dan salah kata sandi dijawab dan dihitung sama (V-13, V-14); status
            // nonaktif hanya disebut sesudah kata sandinya benar.
            $this->countFailure();

            throw ValidationException::withMessages($inactive
                ? ['status' => trans('auth.disabled')]
                : ['email' => trans('auth.failed')]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void {
        $key = collect([$this->throttleKey() => 5, $this->ipThrottleKey() => 30])
            ->search(fn (int $max, string $key): bool => RateLimiter::tooManyAttempts($key, $max));
        if ($key === false) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /** Dihitung per akun dan per IP: tanpa batas per IP, satu kata sandi bisa dicoba ke banyak nama pengguna (V-13). */
    private function countFailure(): void {
        RateLimiter::hit($this->throttleKey());
        RateLimiter::hit($this->ipThrottleKey());
    }

    private function ipThrottleKey(): string {
        return 'login-ip|' . $this->ip();
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string {
        return Str::transliterate(Str::lower($this->string('usernameOrEmail')) . '|' . $this->ip());
    }
}
