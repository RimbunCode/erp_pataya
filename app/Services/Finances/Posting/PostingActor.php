<?php

namespace App\Services\Finances\Posting;

use App\Models\User\User;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Pengguna yang melakukan approve, dibawa ke listener posting GL (Finance Fase 6, keputusan 6 Desember 2026): pada mode
 * antrean job berjalan tanpa pengguna login, sehingga penegakan status periode (`FiscalPeriodService::assertCanPost()`)
 * tidak melihat izin `post_in_soft_closed` siapa pun. Event membawa id pengguna; listener menjalankan posting sebagai
 * pengguna itu selama satu pemanggilan, lalu mengembalikan keadaan login semula (worker antrean memakai ulang proses).
 *
 * Izin tetap dibaca dari peran pengguna di database pada saat posting, bukan dipercaya dari event. Id yang kosong atau
 * pengguna yang sudah dihapus berarti tanpa pengguna: periode soft close tetap menolak, hard close selalu menolak.
 */
final class PostingActor {
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function runAs(?string $userId, Closure $callback): mixed {
        if ($userId === null || $userId === '' || (string) Auth::id() === $userId) {
            return $callback();
        }

        $user = User::query()->find($userId);
        if ($user === null) {
            return $callback();
        }

        $previous = Auth::user();
        Auth::setUser($user);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                Auth::setUser($previous);
            } else {
                Auth::forgetUser();
            }
        }
    }
}
