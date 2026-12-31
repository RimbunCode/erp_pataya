<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class GlPostingStatusUniqueMigrationTest extends TestCase {
    use RefreshDatabase;

    private const UNIQUE = 'gl_posting_statuses_referenceable_unique';
    private const INDEX  = 'gl_posting_statuses_referenceable_type_referenceable_id_index';

    private function migration(): object {
        return require database_path('migrations/2026_12_31_100002_add_unique_referenceable_to_gl_posting_statuses_table.php');
    }

    /**
     * @param  list<string>  $statuses
     */
    private function insertRows(array $statuses): string {
        $document = (string) Str::ulid();
        foreach ($statuses as $status) {
            DB::table('gl_posting_statuses')->insert([
                'id'                 => (string) Str::ulid(),
                'referenceable_type' => 'App\\Models\\Finances\\SalesInvoiceItem',
                'referenceable_id'   => $document,
                'status'             => $status,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        }

        return $document;
    }

    /**
     * @return list<string>
     */
    private function statusesOf(string $document): array {
        return DB::table('gl_posting_statuses')->where('referenceable_id', $document)->orderBy('status')->pluck('status')->all();
    }

    public function test_down_restores_the_plain_index_and_allows_duplicates(): void {
        $this->migration()->down();

        $this->assertFalse(Schema::hasIndex('gl_posting_statuses', self::UNIQUE));
        $this->assertTrue(Schema::hasIndex('gl_posting_statuses', self::INDEX));
        $this->assertCount(2, $this->statusesOf($this->insertRows(['pending', 'pending'])));
    }

    public function test_redundant_rows_are_removed_and_posted_wins_over_failed_and_pending(): void {
        $this->migration()->down();
        $same    = $this->insertRows(['failed', 'failed', 'skipped']);
        $posted  = $this->insertRows(['failed', 'posted', 'pending', 'skipped']);
        $skipped = $this->insertRows(['skipped', 'skipped']);

        $this->migration()->up();

        $this->assertSame(['failed'], $this->statusesOf($same));
        $this->assertSame(['posted'], $this->statusesOf($posted));
        $this->assertSame(['skipped'], $this->statusesOf($skipped));
        $this->assertTrue(Schema::hasIndex('gl_posting_statuses', self::UNIQUE));
        $this->assertFalse(Schema::hasIndex('gl_posting_statuses', self::INDEX));
    }

    public function test_a_conflict_fails_the_migration_before_anything_is_deleted(): void {
        $this->migration()->down();
        $duplicate = $this->insertRows(['posted', 'skipped']);
        $conflict  = $this->insertRows(['failed', 'pending']);

        try {
            $this->migration()->up();
            $this->fail('Migrasi harus gagal.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($conflict, $e->getMessage());
        }

        $this->assertSame(['posted', 'skipped'], $this->statusesOf($duplicate));
        $this->assertSame(['failed', 'pending'], $this->statusesOf($conflict));
        $this->assertFalse(Schema::hasIndex('gl_posting_statuses', self::UNIQUE));
    }
}
