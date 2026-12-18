<?php

namespace App\Console\Commands\Core;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dipakai skrip deploy: kode keluar 0 bila database masih "baru" (tabel `users` belum ada atau tidak berisi baris
 * apa pun, termasuk yang terhapus lunak), kode 1 bila sudah pernah dipakai. Dengan begitu seed penuh deploy pertama
 * tidak hanya bergantung pada symlink `current`, yang bisa ada walau database sudah di-reset.
 */
class IsFreshDatabaseCommand extends Command {
    protected $signature   = 'deploy:is-fresh-database';
    protected $description = 'Kode keluar 0 bila database belum berisi pengguna (deploy pertama), 1 bila sudah';

    public function handle(): int {
        $fresh = ! Schema::hasTable('users') || ! DB::table('users')->exists();
        $this->line($fresh ? 'fresh' : 'in-use');

        return $fresh ? self::SUCCESS : self::FAILURE;
    }
}
