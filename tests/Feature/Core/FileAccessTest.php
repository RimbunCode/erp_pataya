<?php

namespace Tests\Feature\Core;

use App\Events\Core\ApprovalDecided;
use App\Jobs\Core\AttachGeneratedPdfJob;
use App\Jobs\Core\SendEmailWithPdfJob;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\Branch;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Todo;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Helpdesk\Ticket;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\BufferedAttachmentService;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\FileAccess;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use App\Services\Core\PrintTemplate\OwnImageInliner;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** Isi berkas lampiran hanya untuk yang boleh melihat dokumennya (keputusan pemilik produk 28 Desember 2026). */
class FileAccessTest extends TestCase {
    use RefreshDatabase;

    /** PNG 1x1. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';

    private Branch $branchA;
    private Branch $branchB;
    private User $uploader;

    protected function setUp(): void {
        parent::setUp();
        Storage::fake();
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        Schema::table('files', function ($t): void {
            foreach (['parent_id', 'lft', 'rgt', 'depth'] as $column) {
                if (! Schema::hasColumn('files', $column)) {
                    $column === 'parent_id' ? $t->ulid($column)->nullable() : $t->unsignedBigInteger($column)->nullable();
                }
            }
        });
        SalesOrder::initPermissions();
        $this->branchA  = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB  = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->uploader = User::factory()->create();
        BranchScopeCache::forget();
    }

    /** Pengguna di cabang A; `$read` null = tanpa izin Sales Order, selain itu nilai `only_creator`. */
    private function user(?bool $read = false): User {
        $user = User::factory()->create();
        $user->branches()->attach([$this->branchA->id]);
        if ($read !== null) {
            $role = Role::create(['name' => 'Peran ' . Str::random(6)]);
            RolePermission::create(['role_id' => $role->id, 'permission_id' => Permission::where('model', SalesOrder::class)->value('id'), 'model' => SalesOrder::class, 'module' => 'Sales', 'name' => 'Sales Order', 'level' => 0, 'only_creator' => $read, 'permissions' => ['read' => true]]);
            DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => $role->id]);
        }
        BranchScopeCache::forget();

        return $user;
    }

    private function file(?User $owner = null, bool $public = false): File {
        $path = 'files/' . Str::ulid() . '.png';
        Storage::put($path, base64_decode(self::PNG));

        return File::create(['name' => 'gambar', 'path' => $path, 'extension' => 'png', 'mime_type' => 'image/png', 'is_public' => $public, 'created_by_id' => $owner?->id]);
    }

    private function attach(File $file, string $class, string $id): File {
        Fileable::create(['fileable_type' => $class, 'fileable_id' => $id, 'file_id' => $file->id]);

        return $file;
    }

    private function onOrder(Branch $branch): File {
        $order = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);

        return $this->attach($this->file($this->uploader), SalesOrder::class, $order->id);
    }

    private function allows(File $file, ?User $user, ?Branch $active = null): bool {
        return FileAccess::allows($file, $user, ($active ?? $this->branchA)->id);
    }

    public function test_attachment_follows_document_permission_and_branch(): void {
        $inA = $this->onOrder($this->branchA);
        $inB = $this->onOrder($this->branchB);

        $this->assertTrue($this->allows($inA, $this->user()));
        $this->assertFalse($this->allows($inB, $this->user()));
        $this->assertFalse($this->allows($inA, $this->user(), $this->branchB));
        $this->assertFalse(FileAccess::allows($inA, $this->user(), null));
        $this->assertFalse($this->allows($inA, $this->user(read: null)));
        $this->assertFalse($this->allows($inA, $this->user(read: true)));
        $this->assertFalse($this->allows($inA, null));
        // Pengunggah tanpa izin atas dokumennya tidak lagi boleh membuka berkas yang sudah dilampirkan.
        $this->assertFalse($this->allows($inA, $this->uploader));

        $main = $this->user();
        $main->branches()->attach([Branch::create(['name' => 'Pusat', 'code' => 'PS', 'is_main_branch' => true])->id]);
        BranchScopeCache::forget();
        $this->assertTrue($this->allows($inB, $main));
    }

    public function test_ticket_image_is_open_across_branches(): void {
        $ticket = Ticket::factory()->create(['branch_id' => $this->branchB->id]);
        $file   = $this->attach($this->file($this->uploader), Ticket::class, $ticket->id);

        $this->assertTrue($this->allows($file, $this->user(read: null)));
    }

    public function test_unattached_public_and_referenced_files(): void {
        $other = $this->user(read: null);
        $draft = $this->file($this->uploader);
        $this->assertTrue($this->allows($draft, $this->uploader));
        $this->assertFalse($this->allows($draft, $other));
        $this->assertFalse($this->allows($this->file(), $other));
        $this->assertTrue($this->allows($this->file(public: true), null));

        $avatar = $this->file($this->uploader);
        $this->uploader->forceFill(['image' => $avatar->id])->save();
        $this->assertTrue($this->allows($avatar, $other));

        $signature = $this->file($this->uploader);
        $this->uploader->forceFill(['signature_file_id' => $signature->id])->save();
        $this->assertTrue($this->allows($signature, $this->uploader));
        $this->assertFalse($this->allows($signature, $other));
    }

    public function test_preview_route_answers_404(): void {
        $file = $this->file($this->uploader);
        $this->get(route('files.preview', $file))->assertNotFound();
        $this->actingAs($this->user(read: null))->get(route('files.preview', $file))->assertNotFound();
        $this->actingAs($this->uploader)->get(route('files.preview', $file))->assertOk();
    }

    public function test_files_id_cannot_attach_a_file_the_user_cannot_open(): void {
        $user    = $this->user();
        $order   = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $foreign = $this->file($this->uploader);
        $this->actingAs($user);
        $request = Request::create('/', 'POST', ['filesId' => [$foreign->id]]);
        $request->setUserResolver(fn () => $user);

        try {
            BufferedAttachmentService::attach($order, $request);
            $this->fail('Berkas orang lain ikut terlampir.');
        } catch (NotFoundHttpException) {
            $this->assertDatabaseMissing('fileables', ['file_id' => $foreign->id]);
        }
    }

    /** Hook `created` memproses `filesId` yang sama untuk tiap model dalam satu request. */
    public function test_files_id_is_checked_once_per_request(): void {
        $user  = $this->user(read: null);
        $draft = $this->file($user);
        $this->actingAs($user);
        $request = Request::create('/', 'POST', ['filesId' => [$draft->id]]);
        $request->setUserResolver(fn () => $user);

        foreach ([$this->branchB, $this->branchA] as $branch) {
            BufferedAttachmentService::attach(SalesOrderFactory::new()->create(['branch_id' => $branch->id]), $request);
        }

        $this->assertSame(2, Fileable::query()->where('file_id', $draft->id)->count());
    }

    public function test_item_images_need_item_permission_and_todo_follows_its_reference_branch(): void {
        $variant = $this->file($this->uploader);
        DB::table('item_variants')->insert(['id' => (string) Str::ulid(), 'code' => 'V1', 'item_code' => 'I1', 'item_name' => 'I1', 'type' => 'stock', 'item_id' => Item::factory()->create(['image' => null])->id, 'image' => $variant->id]);
        $viewer = $this->user(read: null);
        $this->assertFalse($this->allows($variant, $viewer));
        $this->app->bind(PermissionChecker::class, fn () => new PermissionChecker([ItemVariant::class => [0 => [['permissions' => ['select' => true]]]]]));
        $this->actingAs($viewer);
        request()->setUserResolver(fn () => $viewer);
        $this->assertTrue($this->allows($variant, $viewer));

        foreach ([[$this->branchA, true], [$this->branchB, false]] as [$branch, $expected]) {
            $order = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);
            $todo  = Todo::factory()->create(['reference_type' => SalesOrder::class, 'reference_id' => $order->id]);
            $this->assertSame($expected, $this->allows($this->attach($this->file($this->uploader), Todo::class, $todo->id), $this->user()));
        }
    }

    public function test_generic_endpoint_and_library_hide_files_of_others(): void {
        $theirs = $this->onOrder($this->branchB);
        $legacy = $this->attach($this->file(), SalesOrder::class, SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id])->id);
        $this->actingAs($this->user());

        $this->withSession(['currentBranch' => $this->branchA->id]);
        foreach ([$theirs, $legacy] as $file) {
            $this->get(route('files.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertDontSee($file->id);
        }
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model', ['model' => File::class]))->assertOk()->assertDontSee($theirs->id);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model', ['model' => Fileable::class]))->assertUnprocessable();
    }

    public function test_file_records_are_left_out_of_command_search(): void {
        $builder = \App\Models\Core\Command::query();
        app(CommandBranchScope::class)->constrainRecords($builder);

        $this->assertContains(File::class, $builder->getBindings());
    }

    public function test_upload_records_the_uploader(): void {
        $user = $this->user(read: null);
        $this->actingAs($user);
        $request = Request::create('/', 'POST', ['name' => ['a'], 'isPublic' => ['false']], files: ['files' => [\Illuminate\Http\UploadedFile::fake()->image('a.png')]]);
        $request->setUserResolver(fn () => $user);

        File::uploadFile($request, 'drafts', function (): void {}, useFolder: false);

        $this->assertDatabaseHas('files', ['name' => 'a', 'created_by_id' => $user->id]);
    }

    public function test_generic_lookup_hides_other_peoples_files(): void {
        $mine   = $this->file($this->uploader);
        $theirs = $this->file($this->user(read: null));
        $this->actingAs($this->uploader);
        LookupGuard::activate(request());

        $this->assertSame([$mine->id], File::query()->pluck('id')->all());
        $this->assertNotContains($theirs->id, File::query()->pluck('id')->all());
    }

    /** Job antrean: tanpa pengguna masuk maupun sesi, izin dinilai untuk pemicunya. */
    public function test_queued_pdf_embeds_private_image_only_for_an_allowed_actor(): void {
        $file    = $this->onOrder($this->branchA);
        $src     = "/files/{$file->id}/preview";
        $inliner = new OwnImageInliner;
        $allowed = $this->user();

        $this->assertStringStartsWith('data:image/png', (string) $inliner->dataUri($src, $allowed, $this->branchA->id));
        $this->assertNull($inliner->dataUri($src, $allowed, null));
        $this->assertNull($inliner->dataUri($src, $this->user(read: null), $this->branchA->id));
        $this->assertNull($inliner->dataUri($src, null, $this->branchA->id));
    }

    public function test_jobs_pass_the_actor_and_branch_to_the_renderer(): void {
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $gone  = User::factory()->create();
        $gone->delete();
        PrintTemplate::forceCreate(['name' => 'T', 'model' => SalesOrder::class, 'is_default' => true, 'permission_id' => Permission::where('model', SalesOrder::class)->value('id')]);
        $this->mock(PrintTemplateRenderService::class)->shouldReceive('renderDocument')->andReturn('<p></p>');
        $this->mock(PdfAttachmentService::class)->shouldReceive('attach')->andReturn($this->file($this->uploader, public: true));
        $seen = [];
        $this->mock(PdfExportService::class)->shouldReceive('generate')->andReturnUsing(function ($html, $template, $user, $branch) use (&$seen): string {
            $seen[] = [$user?->id, $branch];

            return '%PDF';
        });
        Notification::fake();
        $approval = new ApprovalInstance;
        $approval->setRelation('document', $order);

        foreach ([$this->uploader->id, $gone->id] as $actor) {
            app()->call([new AttachGeneratedPdfJob($approval, $actor, $this->branchA->id), 'handle']);
        }
        $this->actingAs($this->uploader);
        session(['currentBranch' => $this->branchA->id]);
        $job = new SendEmailWithPdfJob(SalesOrder::class, $order->id, 'a@example.test', [], [], 's', 'b', [], true, null);
        auth()->logout();
        session()->flush();
        app()->call([$job, 'handle']);

        $this->assertSame([
            [$this->uploader->id, $this->branchA->id], [null, $this->branchA->id], [$this->uploader->id, $this->branchA->id],
        ], $seen);
    }

    public function test_approval_event_records_the_actor_and_branch(): void {
        $this->actingAs($this->uploader);
        session(['currentBranch' => $this->branchA->id]);

        $event = new ApprovalDecided(new ApprovalInstance, 'approved');

        $this->assertSame($this->uploader->id, $event->actorId);
        $this->assertSame($this->branchA->id, $event->branchId);
    }
}
