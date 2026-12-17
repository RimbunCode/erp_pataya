<?php

namespace Tests\Feature\Core;

use App\Models\Core\GlPostingStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Pesan galat yang disimpan ke Status Posting GL tidak memuat SQL atau nilai binding; rincian masuk log aplikasi.
 */
class GlPostingStatusSafeErrorTest extends TestCase {
    public function test_database_errors_are_replaced_by_a_generic_message_and_logged_in_full(): void {
        Log::spy();
        $e = new QueryException('mysql', 'insert into journals (id, amount) values (?, ?)', ['01ABC', 1500000], new \PDOException('SQLSTATE[23000] duplicate'));

        $summary = GlPostingStatus::safeError($e);

        $this->assertStringNotContainsString('insert into', $summary);
        $this->assertStringNotContainsString('1500000', $summary);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_wrapped_database_errors_are_recognized_and_message_is_localized(): void {
        Log::spy();
        $inner   = new QueryException('mysql', 'update journals set amount = ?', [123456], new \PDOException('SQLSTATE[40001] deadlock'));
        $wrapped = new \RuntimeException('Posting gagal: ' . $inner->getMessage(), 0, $inner);

        app()->setLocale('en');
        $en = GlPostingStatus::safeError($wrapped);
        app()->setLocale('id');
        $id = GlPostingStatus::safeError($wrapped);

        $this->assertStringContainsString('database error', $en);
        $this->assertStringContainsString('basis data', $id);
        $this->assertStringNotContainsString('123456', $en . $id);
    }

    public function test_domain_errors_keep_their_message_but_are_truncated(): void {
        $this->assertSame('Akun belum dipetakan', GlPostingStatus::safeError(new \RuntimeException('Akun belum dipetakan')));
        $this->assertLessThanOrEqual(503, mb_strlen(GlPostingStatus::safeError(new \RuntimeException(str_repeat('x', 2000)))));
    }
}
