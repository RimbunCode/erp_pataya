<?php

namespace App\Console\Commands\User;

use App\Models\User\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Mengatur sandi pengguna dari terminal server, tanpa sandi lewat argumen atau env perintah.
 *
 * Dipakai operator setelah deploy pertama bila akun `admin` dibuat dengan sandi acak (env `ADMIN_INITIAL_PASSWORD`
 * kosong). Sandi dibaca lewat prompt tersembunyi, atau dibuat acak dengan `--generate` dan ditampilkan sekali di terminal
 * yang menjalankan perintah ini (jangan jalankan dari pipeline CI karena keluarannya tercatat di log).
 */
class SetUserPasswordCommand extends Command {
    public const MIN_LENGTH = 12;

    protected $signature = 'users:set-password
                            {username=admin : Username akun yang diatur}
                            {--generate : Buat sandi acak dan tampilkan sekali di terminal ini}';
    protected $description = 'Atur sandi pengguna dari terminal server (prompt tersembunyi atau sandi acak)';

    public function handle(): int {
        $user = User::query()
            ->withoutGlobalScope('exclude_example_data')
            ->where('username', $this->argument('username'))
            ->first();

        if ($user === null) {
            $this->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        $generated = (bool) $this->option('generate');
        if ($generated) {
            $password = Str::password(24);
        } else {
            if (! $this->input->isInteractive()) {
                $this->error('Perintah ini butuh terminal interaktif. Gunakan --generate untuk sandi acak.');

                return self::FAILURE;
            }

            // Tanpa fallback: bila input tersembunyi tidak tersedia, jangan menampilkan ketikan sandi.
            $password = (string) $this->secret('Sandi baru (minimal ' . self::MIN_LENGTH . ' karakter)', false);
            if (Validator::make(['password' => $password], ['password' => ['required', Password::min(self::MIN_LENGTH)]])->fails()) {
                $this->error('Sandi tidak memenuhi syarat (minimal ' . self::MIN_LENGTH . ' karakter).');

                return self::FAILURE;
            }
            if ($password !== (string) $this->secret('Ulangi sandi baru', false)) {
                $this->error('Konfirmasi sandi tidak sama.');

                return self::FAILURE;
            }
        }

        $user->forceFill([
            'password'       => Hash::make($password),
            'remember_token' => Str::random(10),
        ])->save();

        // Cabut sesi aktif (driver sesi database) supaya sesi lama tidak tetap berlaku setelah sandi diganti.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        // Jejak audit sederhana tanpa nilai sandi.
        Log::info('Sandi pengguna diatur lewat artisan users:set-password', ['user_id' => $user->id, 'username' => $user->username, 'generated' => $generated]);

        $this->info('Sandi pengguna diperbarui.');
        if ($generated) {
            // Tanpa format: `<...>` di sandi acak akan ditelan formatter konsol.
            $this->output->writeln("Sandi baru (tampil sekali, simpan sekarang): {$password}", OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
