<?php

namespace App\Http\Controllers\Auth;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User\User;
use App\Models\User\UserProvider;
use App\Services\Core\BranchAccess;
use App\Services\Core\Desk\DeskResolverService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Facades\Socialite;

class AuthenticatedSessionController extends Controller {
    /**
     * Display the login view.
     */
    public function create(): Response {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => false, // Route::has('password.request'),
            'status'           => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse {
        $request->authenticate();

        $request->session()->regenerate();

        BranchAccess::activate($request->session(), Auth::user());

        return redirect()->intended($this->postLoginRedirectUrl(Auth::user()));
    }

    /**
     * Requirement 5 AC 1-2: user dgn default_desk_id valid & visible langsung
     * ke dashboard desk itu; selain itu diarahkan ke halaman pilih Desk.
     */
    private function postLoginRedirectUrl(User $user): string {
        if ($user->default_desk_id) {
            $resolver = app(DeskResolverService::class);
            $visible  = $resolver->visibleDesksFor($user)->contains('id', $user->default_desk_id);

            if ($visible) {
                return route('dashboard', absolute: false);
            }
        }

        return route('desks.index', absolute: false);
    }

    public function redirectToProvider(string $driver) {
        return Socialite::driver($driver)
            // ->scopes([
            //     'https://www.googleapis.com/auth/documents',
            //     'https://www.googleapis.com/auth/spreadsheets',
            // ])
            // ->with([
            //     'access_type' => 'offline',
            //     'prompt'      => 'consent',
            // ])
            ->redirect();
    }

    public function handleProviderCallback(Request $request, string $driver) {
        $user = Socialite::driver($driver)->user();

        $authUser = $request->user();

        $payload = match ($driver) {
            'google' => [
                'avatar_url'       => $user->getAvatar(),
                'token'            => $user->token,
                'refresh_token'    => $user->refreshToken,
                'token_expired_at' => now()->addSeconds($user->expiresIn - 10),
            ],
        };

        if ($authUser) {
            $alreadyConnected = UserProvider::where('provider', $driver)
                ->where('provider_id', $user->getId())
                ->exists();

            if ($alreadyConnected) {
                throw ValidationException::withMessages([
                    'provider_account' => 'This provider account is already connected to your account.',
                ]);
            }

            $emailOwner = User::where('email', $user->getEmail())->first();

            if ($emailOwner && $emailOwner->id !== $authUser->id) {
                throw ValidationException::withMessages([
                    'provider_account' => trans('auth.email_already_registered'),
                ]);
            }

            DB::transaction(function () use ($authUser, $driver, $user, $payload) {
                $authUser->providers()->updateOrCreate([
                    'provider'    => $driver,
                    'provider_id' => $user->getId(),
                    'user_id'     => $authUser->id,
                ], $payload);

                $this->verifyEmailFromProvider($authUser, $user->getEmail());
                $this->syncAvatarFromProvider($authUser);
            });

            return redirect()->route('users.show', $authUser->id);
        } else {
            $provider = UserProvider::where('provider', $driver)
                ->where('provider_id', $user->getId())->first();

            $authUser = $provider?->user ?? User::where('email', $user->getEmail())->first();

            // Login provider tidak pernah membuat akun: akun hanya lewat undangan (SEC-12).
            if (! $authUser) {
                throw ValidationException::withMessages([
                    'status' => trans('auth.invitation_required'),
                ])->redirectTo(route('login'));
            } elseif (! $authUser->password) {
                throw ValidationException::withMessages([
                    'status' => trans('auth.failed'),
                ])->redirectTo(route('login'));
            } elseif (! $provider && $authUser->hasUnverifiedEmailChange()) {
                // Akun yang dicocokkan lewat email, bukan akun Google yang sudah terhubung.
                throw ValidationException::withMessages([
                    'status' => trans('auth.email_unverified'),
                ])->redirectTo(route('login'));
            } elseif ($authUser->status == FormStatus::INACTIVE) {
                throw ValidationException::withMessages([
                    'status' => trans('auth.disabled'),
                ])->redirectTo(route('login'));
            }

            DB::transaction(function () use ($authUser, $provider, $driver, $user, $payload) {
                if ($provider) {
                    $provider->update($payload);
                } else {
                    UserProvider::create([
                        'provider'    => $driver,
                        'provider_id' => $user->getId(),
                        'user_id'     => $authUser->id,
                        ...$payload,
                    ]);
                }

                $this->verifyEmailFromProvider($authUser, $user->getEmail());
                $this->syncAvatarFromProvider($authUser);
            });

            Auth::login($authUser);
            BranchAccess::activate($request->session(), $authUser);

            if (\in_array($authUser->status, [FormStatus::PRE_REGISTERED, FormStatus::INVITED])) {
                return redirect()->route('setup.show');
            }

            return redirect()->intended($this->postLoginRedirectUrl($authUser));
        }
    }

    /** Email yang baru diganti hanya terverifikasi lewat provider bila alamat provider sama. */
    private function verifyEmailFromProvider(User $user, ?string $providerEmail): void {
        if ($user->email_verified_at
            || ($user->hasUnverifiedEmailChange() && mb_strtolower((string) $providerEmail) !== mb_strtolower($user->email))) {
            return;
        }

        $user->forceFill(['email_verified_at' => now()])->save();
    }

    /**
     * Refresh the user's avatar from their most recently linked provider.
     */
    private function syncAvatarFromProvider(User $authUser): void {
        $selectedProvider = $authUser->providers()->whereNotNull('avatar_url')->latest()->first();

        if ($selectedProvider) {
            $authUser->update([
                'avatar_url' => $selectedProvider->avatar_url,
            ]);
        }
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(mixed $id = null): RedirectResponse {
        Auth::guard('web')->logout();

        request()->session()->invalidate();

        request()->session()->regenerateToken();

        // Sesudah invalidate, kalau tidak penandanya ikut terhapus. History lama jadi tak bisa didekripsi (T-AUTH-6).
        Inertia::clearHistory();

        return redirect('/');
    }
}
