<?php

namespace Tests\Feature\Helpdesk;

use App\Exceptions\Core\BusinessRuleException;
use App\Models\Core\File as FileModel;
use App\Models\Core\Fileable;
use App\Models\Core\FormatingSeries;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Core\DataTableColumnSelector;
use App\Services\Core\DataTableConfigValidator;
use App\Services\Core\FilterColumnResolver;
use App\Services\Core\FilterEvaluator;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use App\Services\Helpdesk\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class TicketTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    /** @var array<string, mixed> */
    private array $sessionData;

    protected function setUp(): void {
        parent::setUp();

        // is_example ditambahkan via seeder/initPermissions di prod, bukan migration.
        // Tambahkan ke semua tabel agar global scope HasExampleData tidak error di SQLite.
        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // FormatingSeries ditambahkan via initPermissions() di prod, bukan migration.
        // Buat manual agar TodoService::generateCode() (FormatingSeries::generate) jalan di test.
        if (! FormatingSeries::where('model', Todo::class)->exists()) {
            FormatingSeries::create([
                'model'  => Todo::class,
                'name'   => 'ToDo',
                'format' => 'TODO/@[yy]-@[mm]/@[iiii]',
                'logs'   => ['imy' => []],
            ]);
        }

        // Idem untuk Ticket — dibutuhkan test yang memanggil TicketService::create()
        // langsung (bukan mock), karena create() memanggil FormatingSeries::generate().
        // Format Ticket ('#@[yy]/@[iiii]') tak punya token bulan, jadi key log-nya
        // 'iy' (bukan 'imy' spt Todo yang punya @[mm]) — lihat FormatingSeries::getKeyLogs().
        if (! FormatingSeries::where('model', Ticket::class)->exists()) {
            FormatingSeries::create([
                'model'  => Ticket::class,
                'name'   => 'Ticket',
                'format' => '#@[yy]/@[iiii]',
                'logs'   => ['iy' => []],
            ]);
        }

        // Kolom nested-set TreeView + user_id/parent_id pada `files` ditambahkan
        // di prod via command init, bukan migration. Shim agar File::create jalan di SQLite.
        Schema::table('files', function ($t) {
            if (! Schema::hasColumn('files', 'user_id')) {
                $t->ulid('user_id')->nullable();
            }
            if (! Schema::hasColumn('files', 'parent_id')) {
                $t->ulid('parent_id')->nullable();
            }
            if (! Schema::hasColumn('files', 'lft')) {
                $t->unsignedBigInteger('lft')->nullable();
            }
            if (! Schema::hasColumn('files', 'rgt')) {
                $t->unsignedBigInteger('rgt')->nullable();
            }
            if (! Schema::hasColumn('files', 'depth')) {
                $t->unsignedBigInteger('depth')->nullable();
            }
        });

        $this->user = User::factory()->create();

        $this->sessionData = [
            'permissions' => [
                Ticket::class => [
                    0 => [
                        [
                            'model'        => Ticket::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => [
                                'select' => true,
                                'read'   => true,
                                'write'  => true,
                                'create' => true,
                                'delete' => true,
                                'submit' => true,
                                'cancel' => true,
                                'amend'  => true,
                                'print'  => true,
                                'import' => true,
                                'export' => true,
                                'share'  => true,
                            ],
                        ],
                    ],
                ],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    /**
     * Build the mocked TicketService and bind it in the container.
     *
     * @return Mockery\MockInterface&TicketService
     */
    private function mockService(): Mockery\MockInterface {
        $mock = Mockery::mock(TicketService::class);
        $this->app->instance(TicketService::class, $mock);

        return $mock;
    }

    /**
     * Make an authenticated request builder with the lang cookie and session.
     */
    private function authenticatedRequest(): static {
        return $this
            ->withSession($this->sessionData)
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    public function test_can_create_ticket(): void {
        $ticket = Ticket::factory()->create();

        $mock = $this->mockService();
        $mock->shouldReceive('create')
            ->once()
            ->andReturn($ticket);

        $response = $this->authenticatedRequest()
            ->post(route('tickets.store'), [
                'type'       => 'bug_problem',
                'priority'   => 'high',
                'subject'    => 'Something is broken',
                'status'     => 'new',
                'progress'   => 0,
                'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
                'start_date' => now()->toDateTimeString(),
            ]);

        $response->assertRedirect(route('tickets.show', $ticket));
    }

    public function test_can_update_ticket(): void {
        $ticket = Ticket::factory()->create();

        $mock = $this->mockService();
        $mock->shouldReceive('update')
            ->once()
            ->andReturnUsing(function (Ticket $_t, array $data) use ($ticket) {
                $ticket->update([
                    'status'   => $data['status'],
                    'progress' => $data['progress'],
                ]);

                return $ticket;
            });

        $response = $this->authenticatedRequest()
            ->put(route('tickets.update', $ticket), [
                'type'       => 'task',
                'priority'   => 'medium',
                'subject'    => 'Updated subject',
                'status'     => 'in_progress',
                'progress'   => 50,
                'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
                'start_date' => now()->toDateTimeString(),
            ]);

        $response->assertRedirect();

        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status->value);
        $this->assertSame(50, (int) $ticket->progress);
    }

    public function test_mark_done_sets_status_progress_end_date(): void {
        $ticket = Ticket::factory()->create([
            'status'   => 'in_progress',
            'progress' => 50,
            'end_date' => null,
        ]);

        $mock = $this->mockService();
        $mock->shouldReceive('markDone')
            ->once()
            ->withArgs(fn ($arg) => $arg->id === $ticket->id)
            ->andReturnUsing(function (Ticket $t) {
                $t->update([
                    'status'   => 'done',
                    'progress' => 100,
                    'end_date' => now(),
                ]);

                TicketResponse::create([
                    'ticket_id'    => $t->id,
                    'user_id'      => $this->user->id,
                    'assign_to_id' => null,
                    'type'         => $t->type,
                    'priority'     => $t->priority,
                    'subject'      => $t->subject,
                    'status'       => 'done',
                    'progress'     => 100,
                    'end_date'     => now(),
                ]);

                return $t;
            });

        $response = $this->authenticatedRequest()
            ->put(route('tickets.markDone', $ticket));

        $response->assertRedirect();

        $ticket->refresh();
        $this->assertSame('done', $ticket->status->value);
        $this->assertSame(100, (int) $ticket->progress);
        $this->assertNotNull($ticket->end_date);

        $this->assertDatabaseHas('ticket_responses', [
            'ticket_id' => $ticket->id,
            'status'    => 'done',
            'progress'  => 100,
        ]);
    }

    public function test_update_ticket_creates_response_and_updates_ticket(): void {
        $ticket = Ticket::factory()->create([
            'status'   => 'new',
            'progress' => 0,
        ]);

        $mock = $this->mockService();
        $mock->shouldReceive('updateTicket')
            ->once()
            ->withArgs(fn ($arg) => $arg->id === $ticket->id)
            ->andReturnUsing(function (Ticket $model, array $data) {
                $assignToId   = $data['assign_to']['id'] ?? null;
                $assignToType = $data['assign_to']['type'] ?? null;

                $model->update([
                    'assign_to_id'   => $assignToId,
                    'assign_to_type' => $assignToType,
                    'type'           => $data['type'],
                    'priority'       => $data['priority'],
                    'subject'        => $data['subject'],
                    'status'         => $data['status'],
                    'progress'       => $data['progress'],
                    'start_date'     => $data['start_date'],
                    'due_date'       => $data['due_date'] ?? null,
                ]);

                return TicketResponse::create([
                    'ticket_id'      => $model->id,
                    'user_id'        => $this->user->id,
                    'assign_to_id'   => $assignToId,
                    'assign_to_type' => $assignToType,
                    'type'           => $data['type'],
                    'priority'       => $data['priority'],
                    'subject'        => $data['subject'],
                    'status'         => $data['status'],
                    'progress'       => $data['progress'],
                    'start_date'     => $data['start_date'],
                    'due_date'       => $data['due_date'] ?? null,
                    'content'        => $data['content'] ?? null,
                    'content_json'   => $data['content_json'] ?? null,
                ]);
            });

        $response = $this->authenticatedRequest()
            ->put(route('tickets.updateTicket', $ticket), [
                'type'       => 'bug_problem',
                'priority'   => 'high',
                'subject'    => 'Updated subject',
                'status'     => 'in_progress',
                'progress'   => 30,
                'content'    => '<p>Working on it.</p>',
                'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
                'start_date' => now()->toDateTimeString(),
            ]);

        $response->assertRedirect();

        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status->value);
        $this->assertSame(30, (int) $ticket->progress);

        $this->assertDatabaseHas('ticket_responses', [
            'ticket_id' => $ticket->id,
            'status'    => 'in_progress',
            'progress'  => 30,
        ]);
    }

    public function test_update_ticket_attaches_buffered_tags_to_ticket(): void {
        $ticket   = Ticket::factory()->create();
        $existing = Tag::create(['name' => 'urgent']);

        $response = $this->authenticatedRequest()
            ->put(route('tickets.updateTicket', $ticket), [
                'type'          => 'bug_problem',
                'priority'      => 'high',
                'subject'       => 'Updated subject',
                'status'        => 'in_progress',
                'progress'      => 30,
                'assign_to'     => ['id' => $this->user->id, 'type' => 'user'],
                'start_date'    => now()->toDateTimeString(),
                'buffered_tags' => [
                    ['id' => $existing->id, 'name' => 'urgent'],
                    ['name' => 'baru-banget', 'isNew' => true],
                ],
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('taggables', [
            'taggable_id'   => $ticket->id,
            'taggable_type' => Ticket::class,
            'tag_id'        => $existing->id,
        ]);
        $newTag = Tag::where('name', 'baru-banget')->firstOrFail();
        $this->assertDatabaseHas('taggables', [
            'taggable_id'   => $ticket->id,
            'taggable_type' => Ticket::class,
            'tag_id'        => $newTag->id,
        ]);
        $this->assertDatabaseMissing('taggables', [
            'taggable_type' => TicketResponse::class,
        ]);
    }

    public function test_update_ticket_attaches_buffered_assignees_as_todos(): void {
        Notification::fake();

        $ticket   = Ticket::factory()->create();
        $assignee = User::factory()->create();

        $response = $this->authenticatedRequest()
            ->put(route('tickets.updateTicket', $ticket), [
                'type'               => 'bug_problem',
                'priority'           => 'high',
                'subject'            => 'Updated subject',
                'status'             => 'in_progress',
                'progress'           => 30,
                'assign_to'          => ['id' => $this->user->id, 'type' => 'user'],
                'start_date'         => now()->toDateTimeString(),
                'buffered_assignees' => [
                    ['allocated_to_id' => $assignee->id, 'type' => 'user', 'name' => $assignee->name],
                ],
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('todos', [
            'reference_id'      => $ticket->id,
            'reference_type'    => Ticket::class,
            'allocated_to_id'   => $assignee->id,
            'allocated_to_type' => 'user',
        ]);
        $this->assertDatabaseMissing('todos', [
            'reference_type' => TicketResponse::class,
        ]);
    }

    public function test_update_ticket_attaches_uploaded_file_via_files_id(): void {
        $ticket = Ticket::factory()->create();
        $file   = FileModel::create([
            'name'          => 'doc',
            'path'          => 'files/doc.pdf',
            'extension'     => 'pdf',
            'mime_type'     => 'application/pdf',
            'is_public'     => false,
            'is_draft'      => true,
            'created_by_id' => $this->user->id,
        ]);

        $response = $this->authenticatedRequest()
            ->put(route('tickets.updateTicket', $ticket), [
                'type'       => 'bug_problem',
                'priority'   => 'high',
                'subject'    => 'Updated subject',
                'status'     => 'in_progress',
                'progress'   => 30,
                'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
                'start_date' => now()->toDateTimeString(),
                'filesId'    => [$file->id],
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('fileables', [
            'fileable_id'   => $ticket->id,
            'fileable_type' => Ticket::class,
            'file_id'       => $file->id,
        ]);
        $this->assertDatabaseMissing('fileables', [
            'fileable_type' => TicketResponse::class,
        ]);
        $this->assertFalse($file->refresh()->is_draft);
    }

    public function test_index_redirects_to_show_when_code_param_given(): void {
        $ticket = Ticket::factory()->create(['code' => '26/0001']);

        $response = $this->authenticatedRequest()
            ->get(route('tickets.index', ['code' => '26/0001']));

        $response->assertRedirect(route('tickets.show', $ticket));
    }

    public function test_index_returns_404_when_code_not_found(): void {
        $response = $this->authenticatedRequest()
            ->get(route('tickets.index', ['code' => 'INVALID']));

        $response->assertStatus(404);
    }

    public function test_delete_ticket_is_forbidden(): void {
        $ticket = Ticket::factory()->create();

        $response = $this->authenticatedRequest()
            ->delete(route('tickets.destroy', $ticket));

        $response->assertSessionHasErrors('delete');
        $this->assertNotSoftDeleted('tickets', ['id' => $ticket->id]);
    }

    public function test_user_without_any_permission_can_still_crud_ticket(): void {
        $ticket = Ticket::factory()->create();

        $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->get(route('tickets.show', $ticket))
            ->assertOk();
    }

    private function withoutPermissions(User $user): static {
        return $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')->actingAs($user);
    }

    /** @return array<string, mixed> */
    private function changePayload(): array {
        return [
            'type'      => 'task', 'priority' => 'medium', 'subject' => 'Diubah', 'status' => 'in_progress', 'progress' => 50,
            'assign_to' => ['id' => $this->user->id, 'type' => 'user'], 'start_date' => now()->toDateTimeString(),
        ];
    }

    public function test_creator_assignee_and_role_member_can_change_a_ticket(): void {
        Notification::fake();
        $role   = Role::create(['name' => 'Penangan']);
        $member = User::factory()->create();
        $member->roles()->attach($role->id);
        $creator = User::factory()->create();

        foreach ([
            [$creator, Ticket::factory()->create(['created_by_id' => $creator->id])],
            [$this->user, Ticket::factory()->assignedToUser($this->user)->create()],
            [$member, Ticket::factory()->assignedToRole($role->id)->create()],
        ] as [$user, $ticket]) {
            $this->withoutPermissions($user)->get(route('tickets.show', $ticket))
                ->assertOk()->assertInertia(fn ($page) => $page->where('canChange', true));
            $this->withoutPermissions($user)->put(route('tickets.update', $ticket), $this->changePayload())->assertRedirect();
            $this->assertSame('Diubah', $ticket->refresh()->subject);
        }
    }

    public function test_other_users_can_read_but_not_change_a_ticket(): void {
        $ticket = Ticket::factory()->assignedToUser(User::factory()->create())->create(['created_by_id' => User::factory()->create()->id]);
        $tag    = Tag::create(['name' => 'penting']);
        $ticket->tags()->attach($tag->id);
        $todo   = Todo::factory()->create(['reference_type' => Ticket::class, 'reference_id' => $ticket->id]);
        $before = $ticket->refresh()->getAttributes();
        $as     = fn () => $this->withoutPermissions($this->user);

        $as()->get(route('tickets.show', $ticket))->assertOk()->assertInertia(fn ($page) => $page->where('canChange', false));
        $as()->put(route('tickets.update', $ticket), $this->changePayload())->assertForbidden();
        $as()->put(route('tickets.updateTicket', $ticket), $this->changePayload())->assertForbidden();
        // Data basi tidak mendahului izin: tetap 403, bukan 409.
        $as()->put(route('tickets.update', $ticket), [...$this->changePayload(), 'updated_at' => now()->subDay()->toJSON()])->assertForbidden();
        $as()->put(route('tickets.markDone', $ticket))->assertForbidden();
        $as()->delete(route('tickets.destroy', $ticket))->assertForbidden();
        $as()->delete(route('tickets.removeTag', [$ticket, $tag]))->assertForbidden();
        $as()->delete(route('tickets.removeAssignee', [$ticket, $todo]))->assertForbidden();

        $this->assertSame($before, $ticket->refresh()->getAttributes());
        $this->assertCount(1, $ticket->tags);
        $this->assertNotSoftDeleted('todos', ['id' => $todo->id]);
    }

    public function test_can_create_ticket_assigned_to_role(): void {
        $role   = Role::create(['name' => 'Support Team']);
        $ticket = Ticket::factory()->assignedToRole($role->id)->create();

        $mock = $this->mockService();
        $mock->shouldReceive('create')
            ->once()
            ->andReturn($ticket);

        $response = $this->authenticatedRequest()
            ->post(route('tickets.store'), [
                'type'       => 'bug_problem',
                'priority'   => 'high',
                'subject'    => 'Assigned to a role',
                'status'     => 'new',
                'progress'   => 0,
                'assign_to'  => ['id' => $role->id, 'type' => 'role'],
                'start_date' => now()->toDateTimeString(),
            ]);

        $response->assertRedirect(route('tickets.show', $ticket));
    }

    public function test_service_assigns_ticket_and_response_to_role(): void {
        $this->actingAs($this->user);
        $role = Role::create(['name' => 'Ops']);

        $ticket = (new TicketService)->create([
            'type'       => 'task',
            'priority'   => 'medium',
            'subject'    => 'Real service unwrap',
            'status'     => 'new',
            'progress'   => 0,
            'assign_to'  => ['id' => $role->id, 'type' => 'role'],
            'start_date' => now()->toDateTimeString(),
        ]);

        $this->assertSame($role->id, $ticket->assign_to_id);
        $this->assertSame('role', $ticket->assign_to_type);

        $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame($role->id, $response->assign_to_id);
        $this->assertSame('role', $response->assign_to_type);
    }

    public function test_a_ticket_that_becomes_done_is_complete_and_cannot_change_again(): void {
        $this->actingAs($this->user);
        $service = new TicketService;
        $ticket  = Ticket::factory()->create(['status' => 'in_progress', 'progress' => 20, 'end_date' => null]);

        $service->update($ticket, ['status' => 'done', 'progress' => 20, 'end_date' => null]);

        $done = $ticket->fresh();
        $this->assertSame(100, (int) $done->progress);
        $this->assertNotNull($done->end_date);
        $history = TicketResponse::where('ticket_id', $ticket->id)->count();

        // Salinan basi dari kiriman bersamaan pun ditolak: status dibaca dari baris terkunci.
        $stale = Ticket::find($ticket->id)->forceFill(['status' => 'in_progress'])->syncOriginal();
        $this->expectException(BusinessRuleException::class);
        try {
            $service->markDone($stale);
        } finally {
            $this->assertSame($history, TicketResponse::where('ticket_id', $ticket->id)->count());
        }
    }

    public function test_responses_of_the_same_second_are_ordered_by_id(): void {
        $this->actingAs($this->user);
        $ticket = Ticket::factory()->create();
        $ids    = ['01j000000000000000000000a1', '01j000000000000000000000a2'];
        foreach ($ids as $id) {
            TicketResponse::forceCreate([
                'id'         => $id, 'ticket_id' => $ticket->id, 'user_id' => $this->user->id, 'type' => $ticket->type,
                'priority'   => $ticket->priority, 'subject' => $ticket->subject, 'status' => 'in_progress', 'progress' => 10,
                'created_at' => '2027-01-02 10:00:00',
            ]);
        }

        $this->assertSame(array_reverse($ids), $ticket->responses()->pluck('id')->all());
    }

    public function test_assigned_users_fans_out_role_to_its_members(): void {
        $role     = Role::create(['name' => 'Reviewers']);
        $memberA  = User::factory()->create();
        $memberB  = User::factory()->create();
        $outsider = User::factory()->create();
        $memberA->roles()->attach($role->id);
        $memberB->roles()->attach($role->id);

        $ticket = Ticket::factory()->assignedToRole($role->id)->create();

        $userIds = $ticket->assignedUsers()->pluck('id')->sort()->values();
        $this->assertSame(
            collect([$memberA->id, $memberB->id])->sort()->values()->all(),
            $userIds->all(),
        );
        $this->assertFalse($userIds->contains($outsider->id));
    }

    public function test_assigned_users_returns_single_user_when_type_user(): void {
        $ticket = Ticket::factory()->assignedToUser($this->user)->create();

        $result = $ticket->assignedUsers();
        $this->assertCount(1, $result);
        $this->assertSame($this->user->id, $result->first()->id);
    }

    public function test_scope_assigned_to_me_matches_direct_user_and_role_membership(): void {
        $role = Role::create(['name' => 'Field Agents']);
        $this->user->roles()->attach($role->id);

        $directTicket = Ticket::factory()->assignedToUser($this->user)->create();
        $roleTicket   = Ticket::factory()->assignedToRole($role->id)->create();
        $otherTicket  = Ticket::factory()->assignedToUser(User::factory()->create())->create();

        $matched = Ticket::assignedToMe($this->user)->pluck('id')->sort()->values();

        $this->assertTrue($matched->contains($directTicket->id));
        $this->assertTrue($matched->contains($roleTicket->id));
        $this->assertFalse($matched->contains($otherTicket->id));
    }

    public function test_assignee_name_still_resolves_after_soft_delete(): void {
        $assignee = User::factory()->create(['name' => 'Soon To Be Deleted']);
        $ticket   = Ticket::factory()->assignedToUser($assignee)->create();

        $assignee->delete();
        $ticket->refresh();

        $this->assertSame('Soon To Be Deleted', $ticket->assignTo->name);
    }

    public function test_editor_image_upload_returns_an_address_that_loads_and_can_be_saved(): void {
        Storage::fake();
        config(['app.url' => 'https://erp.test']);
        $ticket = Ticket::factory()->create();
        $upload = fn (UploadedFile $file) => $this->authenticatedRequest()->withHeaders(['Accept' => 'application/json'])
            ->post(route('tickets.addFile', $ticket), ['files' => [$file], 'name' => [$file->getClientOriginalName()], 'isPublic' => ['false']]);

        $url = $upload(UploadedFile::fake()->image('layar.png'))->assertOk()->json('url');

        $this->assertMatchesRegularExpression('~^/files/[0-9a-z]{26}/preview$~i', $url);
        $this->assertSame(1, Fileable::where('fileable_type', Ticket::class)->where('fileable_id', $ticket->id)->count());
        $this->authenticatedRequest()->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertTrue(OwnImageGuard::allows($url));

        $upload(UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'))->assertUnprocessable();
        $upload(UploadedFile::fake()->image('besar.png')->size(10241))->assertUnprocessable();
        $upload(UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'))->assertUnprocessable();
        $this->authenticatedRequest()->withHeaders(['Accept' => 'application/json'])
            ->post(route('tickets.addFile', $ticket), ['filesId' => [Fileable::first()->file_id]])->assertUnprocessable();
        $this->assertSame(1, Fileable::count());
    }

    public function test_attachment_panel_upload_still_redirects(): void {
        Storage::fake();
        $ticket = Ticket::factory()->create();

        $this->authenticatedRequest()->post(route('tickets.addFile', $ticket), [
            'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], 'name' => ['a'], 'isPublic' => ['false'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Fileable::count());
    }

    public function test_ticket_content_keeps_editor_formats_and_drops_other_attributes(): void {
        $ticket = Ticket::factory()->create();

        $this->mockService()->shouldReceive('create')
            ->once()
            ->withArgs(fn (array $data) => $data['content'] === '<blockquote><p>a</p></blockquote><p>b</p>')
            ->andReturn($ticket);

        $this->authenticatedRequest()
            ->post(route('tickets.store'), [
                'type'       => 'task',
                'priority'   => 'low',
                'subject'    => 'Format',
                'status'     => 'new',
                'progress'   => 0,
                'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
                'start_date' => now()->toDateTimeString(),
                'content'    => '<blockquote><p>a</p></blockquote><p id="x" class="fixed" style="position:fixed">b</p>',
            ])
            ->assertRedirect(route('tickets.show', $ticket));
    }

    public function test_update_ticket_without_changes_or_visible_content_does_not_create_history(): void {
        $this->actingAs($this->user);
        $ticket = Ticket::factory()->assignedToUser($this->user)->create([
            'type'       => 'task',
            'priority'   => 'medium',
            'subject'    => 'Tetap sama',
            'status'     => 'in_progress',
            'progress'   => 50,
            'start_date' => '2026-12-24 10:00:00',
            'due_date'   => null,
        ]);
        $service = app(TicketService::class);
        $base    = [
            'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
            'type'       => 'task',
            'priority'   => 'medium',
            'subject'    => 'Tetap sama',
            'status'     => 'in_progress',
            'progress'   => '50.00',
            'start_date' => '2026-12-24T17:00:00+07:00',
            'due_date'   => '',
        ];

        foreach ([null, '', '   ', '<p></p>', '<p><br></p>', '<p>&nbsp;</p>', '<p>  </p>'] as $emptyContent) {
            $result = $service->updateTicket($ticket->fresh(), [
                ...$base,
                'content'      => $emptyContent,
                'content_json' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]],
            ]);
            $this->assertNull($result, 'Isi editor kosong harus tidak membuat riwayat: ' . json_encode($emptyContent));
        }

        $this->assertSame(0, TicketResponse::where('ticket_id', $ticket->id)->count());
    }

    public function test_update_ticket_records_history_when_comment_or_single_field_changes(): void {
        $this->actingAs($this->user);
        $ticket = Ticket::factory()->assignedToUser($this->user)->create([
            'type'       => 'task',
            'priority'   => 'medium',
            'subject'    => 'Awal',
            'status'     => 'in_progress',
            'progress'   => 20,
            'start_date' => '2026-12-24 10:00:00',
            'due_date'   => null,
        ]);
        $service = app(TicketService::class);
        $base    = [
            'assign_to'  => ['id' => $this->user->id, 'type' => 'user'],
            'type'       => 'task',
            'priority'   => 'medium',
            'subject'    => 'Awal',
            'status'     => 'in_progress',
            'progress'   => 20,
            'start_date' => '2026-12-24T10:00:00.000Z',
            'due_date'   => null,
        ];

        // Hanya komentar teks (termasuk "0").
        $withText = $service->updateTicket($ticket->fresh(), [...$base, 'content' => '<p>0</p>']);
        $this->assertInstanceOf(TicketResponse::class, $withText);
        $this->assertSame('<p>0</p>', $withText->content);

        // Hanya gambar tanpa teks.
        $withImage = $service->updateTicket($ticket->fresh(), [...$base, 'content' => '<p><img src="/files/01abc/preview"></p>']);
        $this->assertInstanceOf(TicketResponse::class, $withImage);

        // Satu field berubah walau editor kosong secara visual.
        $withFieldChange = $service->updateTicket($ticket->fresh(), [...$base, 'progress' => 40, 'content' => '<p><br></p>']);
        $this->assertInstanceOf(TicketResponse::class, $withFieldChange);
        $this->assertNull($withFieldChange->content);
        $this->assertSame(40, (int) $ticket->fresh()->progress);

        $this->assertSame(3, TicketResponse::where('ticket_id', $ticket->id)->count());
    }

    public function test_progress_column_uses_progress_type_passes_validator_and_remains_filterable(): void {
        $this->assertSame([], DataTableConfigValidator::validate(Ticket::class));

        $columns  = collect(Ticket::computeColumnsFlat(true))->keyBy('name');
        $progress = $columns->get('progress');

        $this->assertNotNull($progress);
        $this->assertSame('progress', $progress['type']);
        $this->assertSame('single', $progress['searchVia']);
        $this->assertTrue($progress['physical']);
        $this->assertTrue($progress['sortable']);
        $this->assertTrue($progress['searchable']);

        // Pastikan kolom fisik tidak dimasukkan ke $appends oleh DataTableColumnSelector.
        $ticket   = Ticket::factory()->assignedToUser($this->user)->create(['progress' => 100]);
        $dtCols   = Ticket::getColumns(1);
        $selector = new DataTableColumnSelector(new FilterColumnResolver($dtCols));
        $resolved = $selector->resolveForSafe($dtCols, new Ticket, ['progress' => true], [], Ticket::templateLink());
        $this->assertContains('tickets.progress', $resolved['select']);
        DataTableColumnSelector::applyAppends($ticket, $dtCols, ['progress' => true]);
        $this->assertNotContains('progress', $ticket->getAppends());

        // Filter numerik pada kolom progress tetap bekerja lewat searchVia = single.
        $partial = Ticket::factory()->assignedToUser($this->user)->create(['progress' => 40]);
        $query   = Ticket::query();
        (new FilterEvaluator($dtCols))->apply($query, [
            'root' => ['k' => 'and', 'c' => [['k' => 'progress', 'o' => '>=', 'v' => 100]]],
        ]);
        $matchedIds = $query->pluck('id')->all();
        $this->assertContains($ticket->id, $matchedIds);
        $this->assertNotContains($partial->id, $matchedIds);
    }
}
