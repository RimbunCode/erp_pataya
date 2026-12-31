<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\User\UserSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller {
    /**
     * Update the user's password.
     */
    public function update(Request $request, UserSessionService $sessions): RedirectResponse {
        $user = $request->user();
        // Akun undangan hanya mendapat kredensial lewat tautan undangan (SEC-12).
        abort_if($user->isAwaitingActivation(), 403);

        // Pengguna tanpa kata sandi (masuk lewat Google) boleh membuatnya untuk dirinya sendiri
        // (keputusan pemilik produk 21 Desember 2026); yang sudah punya tetap wajib kata sandi lama.
        $validated = $request->validate([
            'current_password' => $user->password === null ? ['nullable'] : ['required', 'current_password'],
            'password'         => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);
        $sessions->endSessions($user, $request->session()->getId());

        return back();
    }
}
