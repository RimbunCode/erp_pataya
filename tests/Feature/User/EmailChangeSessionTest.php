<?php

namespace Tests\Feature\User;

use App\Models\User\User;
use App\Services\User\EmailChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailChangeSessionTest extends TestCase {
    use RefreshDatabase;

    public function test_own_session_survives_and_other_sessions_end(): void {
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        Notification::fake();
        $user = User::factory()->create(['email' => 'baru@example.com']);
        foreach (['sesi-ini', 'sesi-lain'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        }

        app(EmailChangeService::class)->handle($user, 'lama@example.com', 'sesi-ini', false);

        $this->assertDatabaseHas('sessions', ['id' => 'sesi-ini']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-lain']);
    }
}
