<?php

namespace App\Http\Controllers\Auth;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Models\User\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller {
    /**
     * Display the password reset link request view.
     */
    public function create(): Response {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     */
    public function store(Request $request): RedirectResponse {
        $request->validate([
            'email' => 'required|email',
        ]);

        // Jawaban selalu sama (terkirim, email tak dikenal, atau kena pembatas) agar tidak membocorkan akun terdaftar (V-14).
        // Akun undangan dikecualikan: kata sandinya hanya dibuat lewat tautan undangan (SEC-12). Akun nonaktif juga (1 Januari 2027).
        Password::sendResetLink([
            ...$request->only('email'),
            'status' => fn ($query) => $query->whereNotIn('status', [FormStatus::INVITED->value, FormStatus::INACTIVE->value]),
            // Email yang baru diganti harus diverifikasi ulang dulu.
            'verified' => User::excludeUnverifiedEmailChange(...),
        ]);

        return back()->with('status', __('auth.reset_link_sent'));
    }
}
