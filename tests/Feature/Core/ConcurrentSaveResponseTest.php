<?php

namespace Tests\Feature\Core;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/** QA V-27: bentrok simpan bersamaan dijawab 409, galat SQL lain tetap 500. */
class ConcurrentSaveResponseTest extends TestCase {
    /** @return array<string, array{Throwable}> */
    public static function lockExceptions(): array {
        return [
            'deadlock di transaksi bersarang' => [new DeadlockException('Deadlock found when trying to get lock; try restarting transaction')],
            'savepoint hilang'                => [new PDOException('SQLSTATE[42000]: Syntax error or access violation: 1305 SAVEPOINT trans2 does not exist')],
        ];
    }

    #[DataProvider('lockExceptions')]
    public function test_masked_lock_errors_are_mapped(Throwable $exception): void {
        config(['app.debug' => false]);
        Route::get('/_uji/bentrok', fn () => throw $exception);

        $this->getJson('/_uji/bentrok')->assertStatus(409);
    }

    /** @return array<string, array{string, int}> */
    public static function messages(): array {
        return [
            'deadlock'     => ['SQLSTATE[40001]: Deadlock found when trying to get lock; try restarting transaction', 409],
            'mariadb 1020' => ["SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'accounts'", 409],
            'galat biasa'  => ["SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x'", 500],
        ];
    }

    #[DataProvider('messages')]
    public function test_database_errors_are_mapped(string $message, int $status): void {
        config(['app.debug' => false]);
        Route::get('/_uji/bentrok', fn () => throw new QueryException('mysql', 'update accounts', [], new PDOException($message)));

        Exceptions::fake();
        $response = $this->getJson('/_uji/bentrok')->assertStatus($status);
        Exceptions::assertReported(QueryException::class);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }
}
