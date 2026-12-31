<?php

namespace App\Services\User;

use App\Models\User\User;
use App\Notifications\AnonymousEmailNotifiable;
use App\Notifications\EmailChangedNotification;
use App\Notifications\UserInvitedNotification;
use App\Services\Core\Notification\NotifyUser;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Akibat email pengguna diganti (keputusan pemilik produk 31 Desember 2026, "Verifikasi ulang"): alamat baru
 * diverifikasi ulang, sesi lain pengguna itu diakhiri, tautan reset untuk alamat lama dan baru dihapus, dan alamat
 * lama diberi tahu. Perubahan huruf besar/kecil saja bukan penggantian.
 */
class EmailChangeService {
    public function __construct(private NotifyUser $notifyUser) {}

    /**
     * Dipanggil sesudah email baru tersimpan, di dalam transaksi yang sama.
     *
     * @param  string|null  $keepSessionId  sesi yang tidak diputus (pengguna mengganti emailnya sendiri)
     * @param  bool  $mayInvite  pelaku boleh mengundang (izin `create`), jadi undangan baru boleh dikirim otomatis
     */
    public function handle(User $user, string $oldEmail, ?string $keepSessionId, bool $mayInvite): void {
        if (mb_strtolower($oldEmail) === mb_strtolower($user->email)) {
            return;
        }

        $user->forceFill([
            'email_verified_at' => null,
            'email_changed_at'  => now(),
            'remember_token'    => Str::random(60),
        ])->saveQuietly();

        DB::table((string) config('auth.passwords.users.table'))->whereIn('email', [$oldEmail, $user->email])->delete();
        DB::table((string) config('session.table'))->where('user_id', $user->getKey())
            ->when($keepSessionId, fn ($query, string $id) => $query->where('id', '!=', $id))
            ->delete();

        DB::afterCommit(function () use ($user, $oldEmail, $mayInvite): void {
            $this->notifyUser->send(new AnonymousEmailNotifiable($oldEmail), new EmailChangedNotification($user->name));

            // Akun undangan belum bisa login untuk memverifikasi: tautan undangan ke alamat baru yang membuktikannya.
            if (! $user->isAwaitingActivation()) {
                $this->notifyUser->send($user, new VerifyEmail);
            } elseif ($mayInvite) {
                $this->notifyUser->send($user, new UserInvitedNotification);
            }
        });
    }
}
