<?php

namespace Tests\Feature\Core;

use App\Events\Core\DocumentStatusChanged;
use App\Listeners\Core\Submission\NotifyRoleOnStatusChange;
use App\Models\Core\NumberCard;
use App\Models\Core\NumberCardAssignable;
use App\Models\Core\Todo;
use App\Models\Helpdesk\Ticket;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Peran nonaktif tidak memberi tugas, notifikasi, maupun akses berbagi. */
class DisabledRoleTest extends TestCase {
    use RefreshDatabase;

    private User $user;
    private Role $role;

    protected function setUp(): void {
        parent::setUp();
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        $this->user = User::factory()->create();
        $this->role = Role::create(['name' => 'Peran Nonaktif']);
        $this->user->roles()->attach($this->role->id);
        $this->role->forceFill(['is_disabled' => true])->save();
    }

    public function test_todo_and_ticket_assigned_to_the_role_reach_nobody(): void {
        $todo   = Todo::factory()->create(['allocated_to_type' => 'role', 'allocated_to_id' => $this->role->id]);
        $ticket = Ticket::factory()->assignedToRole($this->role->id)->create();

        $this->assertCount(0, $todo->allocatedUsers());
        $this->assertCount(0, $ticket->assignedUsers());
        $this->assertFalse(Todo::query()->assignedToMe($this->user)->whereKey($todo->id)->exists());
        $this->assertFalse(Ticket::query()->assignedToMe($this->user)->whereKey($ticket->id)->exists());
    }

    public function test_status_notification_skips_the_role(): void {
        Notification::fake();

        app(NotifyRoleOnStatusChange::class)->handle(new DocumentStatusChanged(Ticket::factory()->create(), [$this->role->name]));

        Notification::assertNothingSent();
    }

    public function test_card_shared_with_the_role_is_refused(): void {
        $card = NumberCard::create(['label' => 'Dibagikan ke peran']);
        NumberCardAssignable::create(['number_card_id' => $card->id, 'assignable_type' => 'role', 'assignable_id' => $this->role->id]);

        $permissions = [NumberCard::class => [0 => [['model' => NumberCard::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]]];
        $open        = fn () => $this->withCookie('lang', 'en')
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->actingAs($this->user)
            ->post(route('numberCards.getValue', $card));

        $open()->assertForbidden();

        // Kontrol: peran yang sama dalam keadaan aktif tidak ditolak.
        $this->role->forceFill(['is_disabled' => false])->save();
        $this->assertNotSame(403, $open()->status());
    }
}
