<?php

namespace App\Http\Controllers\Auth;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Models\User\User;
use App\Services\User\UserSessionService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class NewPasswordController extends Controller {
    /**
     * Display the password reset view.
     */
    public function create(Request $request): Response {
        return Inertia::render('Auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, UserSessionService $sessions): RedirectResponse {
        $request->validate([
            'token'    => 'required',
            'email'    => 'required|email',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        $status = Password::reset(
            [
                ...$request->only('email', 'password', 'password_confirmation', 'token'),
                // Akun undangan dikecualikan: kata sandinya hanya dibuat lewat tautan undangan (SEC-12). Akun nonaktif juga
                // (1 Januari 2027).
                'status' => fn ($query) => $query->whereNotIn('status', [FormStatus::INVITED->value, FormStatus::INACTIVE->value]),
                // Email yang baru diganti harus diverifikasi ulang dulu.
                'verified' => User::excludeUnverifiedEmailChange(...),
            ],
            function ($user) use ($request, $sessions) {
                $user->forceFill(['password' => Hash::make($request->password)])->save();
                $sessions->endSessions($user);

                event(new PasswordReset($user));
            },
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status == Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', __($status));
        }

        // Email tak dikenal dijawab sama dengan token salah (V-14).
        throw ValidationException::withMessages([
            'email' => [trans($status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status)],
        ]);
    }
}
