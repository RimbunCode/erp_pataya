<?php

namespace Tests\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Urutan kunci baris di tes SQLite, dan pemanggilan route cancel. */
trait RecordsRowLocks {
    /**
     * Mencatat kunci baris (`FOR UPDATE`) dan penulisan baris dalam urutan terjadinya. SQLite tidak punya `FOR UPDATE`,
     * jadi tata bahasa kuerinya diganti sementara agar kunci tampil sebagai komentar yang dapat dibaca pendengar kueri.
     *
     * @return list<array{table: string, bindings: array<int, mixed>}>
     */
    private function recordRowLocks(callable $callback): array {
        $connection = DB::connection();
        $original   = $connection->getQueryGrammar();
        $grammar    = new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(QueryBuilder $query, $value) {
                return $value === true ? ' /* row-lock */' : '';
            }
        };
        $connection->setQueryGrammar($grammar);

        $log = [];
        DB::listen(function ($query) use (&$log): void {
            $isLock  = str_contains($query->sql, '/* row-lock */');
            $isWrite = preg_match('/^\s*(update|delete)\b/i', $query->sql) === 1;
            if (! $isLock && ! $isWrite) {
                return;
            }
            preg_match('/(?:from|update)\s+"([a-z_]+)"/i', $query->sql, $match);
            $log[] = ['table' => $match[1] ?? '', 'bindings' => $query->bindings];
        });

        try {
            $callback();
        } finally {
            $connection->setQueryGrammar($original);
        }

        return $log;
    }

    /** @param list<array{table: string, bindings: array<int, mixed>}> $log */
    private function firstTouch(array $log, string $table, string $id): int {
        return $this->findTouch($log, $table, $id) ?? $this->fail("Tidak ada kunci/penulisan pada {$table} untuk {$id}.");
    }

    /** @param list<array{table: string, bindings: array<int, mixed>}> $log */
    private function findTouch(array $log, string $table, string $id): ?int {
        foreach ($log as $index => $entry) {
            if ($entry['table'] === $table && \in_array($id, $entry['bindings'], true)) {
                return $index;
            }
        }

        return null;
    }

    private function cancelOverHttp(string $model, string $route, string $id): TestResponse {
        $permissions = [$model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'cancel' => true]]]]];

        return $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->put(route("{$route}.cancel", $id));
    }
}
