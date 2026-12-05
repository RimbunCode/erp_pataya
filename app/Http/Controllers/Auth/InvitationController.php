<?php

namespace App\Http\Controllers\Auth;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Satu-satunya jalan mengaktifkan akun undangan: tautan bertanda tangan dan berjangka yang dikirim ke email
 * orang itu (keputusan pemilik produk 6 Desember 2026, SEC-12). Pendaftaran bebas tidak ada.
 */
class InvitationController extends Controller {
    public function __construct() {}

    public function show(Request $request, string $user, string $hash): Response|RedirectResponse {
        $invited = $this->findInvitedUser($request, $user, $hash);
        if (! $invited) {
            return $this->rejected();
        }

        return Inertia::render('Auth/Register', [
            'name'  => $invited->name,
            'email' => $invited->email,
            // Harus URL yang sama persis, karena `expires` dan `signature` ikut diperiksa saat dikirim.
            'submitUrl' => $request->getRequestUri(),
        ]);
    }

    public function store(Request $request, string $user, string $hash): RedirectResponse {
        if (! $this->findInvitedUser($request, $user, $hash)) {
            return $this->rejected();
        }

        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'min:3', 'max:25', 'regex:/^[\w\-\.]*$/', 'unique:' . User::class],
            'password' => ['required', 'confirmed', Rules\Password::min(8)],
        ]);

        // Diperiksa ulang dengan baris terkunci supaya dua pengiriman bersamaan tidak sama-sama lolos.
        $activated = DB::transaction(function () use ($request, $user, $hash, $data): ?User {
            $invited = $this->findInvitedUser($request, $user, $hash, lock: true);
            if (! $invited) {
                return null;
            }

            $invited->forceFill([
                'name'     => $data['name'],
                'username' => $data['username'],
                'password' => Hash::make($data['password']),
                'status'   => FormStatus::ACTIVE,
                // Tautannya hanya sampai lewat email itu, jadi kepemilikan email sudah terbukti.
                'email_verified_at' => $invited->email_verified_at ?? now(),
            ])->save();

            return $invited;
        });

        if (! $activated) {
            return $this->rejected();
        }

        event(new Registered($activated));

        Auth::login($activated);

        $request->session()->regenerate();
        $request->session()->put('currentBranch', BranchAccess::resolveActiveBranch($activated));

        return redirect(route('dashboard', absolute: false));
    }

    /** Null bila tanda tangan tidak sah atau kedaluwarsa, email sudah berganti, atau akun tidak lagi menunggu aktivasi. */
    private function findInvitedUser(Request $request, string $id, string $hash, bool $lock = false): ?User {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $user = User::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($id);

        if (! $user?->isAwaitingActivation() || ! hash_equals(sha1($user->email), $hash)) {
            return null;
        }

        return $user;
    }

    private function rejected(): RedirectResponse {
        return redirect()->route('login')->withErrors(['status' => __('auth.invitation_invalid')]);
    }
}
