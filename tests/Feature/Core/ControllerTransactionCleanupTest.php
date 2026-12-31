<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Aksi yang gagal di tengah `DB::beginTransaction()` tidak meninggalkan transaksi terbuka. */
class ControllerTransactionCleanupTest extends TestCase {
    use RefreshDatabase;

    public function test_a_failing_action_does_not_leave_its_transaction_open(): void {
        $controller = new class extends Controller
        {
            public function __construct() {}

            public function gagal(): never {
                DB::beginTransaction();

                throw new RuntimeException('galat uji');
            }
        };
        $level = DB::transactionLevel();

        try {
            $controller->callAction('gagal', []);
            $this->fail('Galat aksi harus diteruskan.');
        } catch (RuntimeException $e) {
            $this->assertSame('galat uji', $e->getMessage());
        }

        $this->assertSame($level, DB::transactionLevel());
    }
}
