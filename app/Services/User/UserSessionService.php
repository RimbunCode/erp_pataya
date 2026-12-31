<?php

namespace App\Services\User;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mengakhiri sesi pengguna saat kredensialnya berubah (email atau kata sandi; keputusan pemilik produk 31 Desember
 * 2026), termasuk login "ingat saya" dan tautan reset kata sandi yang belum dipakai.
 */
class UserSessionService {
    /** @param  string|null  $keepSessionId  sesi yang tidak diputus (pengguna mengubah miliknya sendiri) */
    public function endSessions(User $user, ?string $keepSessionId = null): void {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        DB::table((string) config('auth.passwords.users.table'))->where('email', $user->email)->delete();
        DB::table((string) config('session.table'))->where('user_id', $user->getKey())
            ->when($keepSessionId, fn ($query, string $id) => $query->where('id', '!=', $id))
            ->delete();
    }
}
