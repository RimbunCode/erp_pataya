<?php

namespace Tests\Feature\Core;

use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IsFreshDatabaseCommandTest extends TestCase {
    use RefreshDatabase;

    public function test_empty_users_table_is_fresh(): void {
        $this->artisan('deploy:is-fresh-database')->assertExitCode(0);
    }

    public function test_database_with_a_user_is_in_use(): void {
        User::factory()->create();

        $this->artisan('deploy:is-fresh-database')->assertExitCode(1);
    }

    public function test_soft_deleted_users_still_count_as_in_use(): void {
        User::factory()->create()->delete();

        $this->artisan('deploy:is-fresh-database')->assertExitCode(1);
    }
}
