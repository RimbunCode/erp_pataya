<?php

namespace Tests\Feature\Core;

use App\Enums\DeskType;
use App\Events\Core\ApprovalDecided;
use App\Jobs\Core\AttachGeneratedPdfJob;
use App\Jobs\Core\SendEmailWithPdfJob;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\Branch;
use App\Models\Core\Chart;
use App\Models\Core\Command;
use App\Models\Core\Dashboard;
use App\Models\Core\Desk;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Todo;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSection;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use App\Models\Inventory\Item;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Notifications\EmailTemplateSendNotification;
use App\Notifications\EmailTemplateTestNotification;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\BufferedAttachmentService;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Desk\DeskResolverService;
use App\Services\Core\EditorImages;
use App\Services\Core\FileAccess;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Core\PrintTemplate\OwnImageInliner;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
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

    public function test_item_and_variant_images_are_open_but_other_item_attachments_are_not(): void {
        $image   = $this->file($this->uploader);
        $variant = $this->file($this->uploader);
        $item    = Item::factory()->create(['image' => $image->id]);
        DB::table('item_variants')->insert(['id' => (string) Str::ulid(), 'code' => 'V1', 'item_code' => 'I1', 'item_name' => 'I1', 'type' => 'stock', 'item_id' => $item->id, 'image' => $variant->id]);
        $viewer = $this->user(read: null);

        $this->assertTrue($this->allows($image, $viewer));
        $this->assertTrue($this->allows($variant, $viewer));
        $this->assertFalse($this->allows($this->attach($this->file($this->uploader), Item::class, $item->id), $viewer));
    }

    public function test_todo_attachment_follows_its_reference_branch(): void {
        foreach ([[$this->branchA, true], [$this->branchB, false]] as [$branch, $expected]) {
            $order = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);
            $todo  = Todo::factory()->create(['reference_type' => SalesOrder::class, 'reference_id' => $order->id]);
            $this->assertSame($expected, $this->allows($this->attach($this->file($this->uploader), Todo::class, $todo->id), $this->user()));
        }
    }

    private function img(File ...$files): string {
        return implode('', array_map(fn (File $file): string => '<p><img src="/files/' . $file->id . '/preview"></p>', $files));
    }

    private function comment(string $class, string $id, string $html): Log {
        return Log::create(['user_id' => auth()->id(), 'loggable_type' => $class, 'loggable_id' => $id, 'type' => 'comment', 'activity' => $html]);
    }

    private function attachedTo(File $file, string $class, string $id): bool {
        return Fileable::query()->where(['file_id' => $file->id, 'fileable_type' => $class, 'fileable_id' => $id])->exists();
    }

    private function actingInBranch(User $user): void {
        $this->actingAs($user);
        session(['currentBranch' => $this->branchA->id]);
        request()->attributes->remove('approvedFileIds');
    }

    public function test_editor_images_are_attached_to_the_saved_document_only_when_the_saver_may_open_them(): void {
        $writer  = $this->user();
        $order   = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $own     = $this->file($writer);
        $foreign = $this->file($this->uploader);
        $outside = $this->file($writer);
        $this->actingInBranch($writer);

        $this->comment(SalesOrder::class, $order->id, $this->img($own, $foreign) . '<img src="https://luar.test/files/' . $outside->id . '/preview">');

        $this->assertTrue($this->attachedTo($own, SalesOrder::class, $order->id));
        $this->assertFalse($this->attachedTo($foreign, SalesOrder::class, $order->id));
        $this->assertFalse($this->attachedTo($outside, SalesOrder::class, $order->id));
        $this->assertTrue($this->allows($own, $this->user()));
    }

    public function test_a_planted_address_is_not_attached_when_someone_else_saves_again(): void {
        $owner   = $this->user();
        $private = $this->file($owner);
        $this->actingInBranch($this->user(read: null));
        $template = EmailTemplate::create(['name' => 'T', 'subject' => 'S', 'body_html' => $this->img($private)]);

        $this->actingInBranch($owner);
        $template->update(['body_html' => $this->img($private) . '<p>diubah</p>']);

        $this->assertFalse($this->attachedTo($private, EmailTemplate::class, $template->id));
    }

    public function test_an_attached_file_gets_a_second_row_and_keeps_the_first(): void {
        $writer = $this->user();
        $shared = $this->onOrder($this->branchA);
        $ticket = Ticket::factory()->create();
        $this->actingInBranch($writer);

        TicketResponse::create(['ticket_id' => $ticket->id, 'type' => 'comment', 'subject' => 's', 'status' => 'open', 'user_id' => $writer->id, 'content' => $this->img($shared), 'content_json' => ['content' => [['attrs' => ['src' => "/files/{$shared->id}/preview"]]]]]);

        $this->assertTrue($this->attachedTo($shared, Ticket::class, $ticket->id));
        $this->assertSame(2, Fileable::query()->where('file_id', $shared->id)->count());
    }

    public function test_todo_and_quotation_section_images_reach_their_documents(): void {
        $writer = $this->user();
        $first  = $this->file($writer);
        $second = $this->file($writer);
        $this->actingInBranch($writer);

        $todo      = Todo::factory()->create(['description' => $this->img($first), 'reference_type' => null, 'reference_id' => null]);
        $quotation = (string) Str::ulid();
        EditorImages::saved(new QuotationSection(['quotation_id' => $quotation, 'content' => $this->img($second)]));

        $this->assertTrue($this->attachedTo($first, Todo::class, $todo->id));
        $this->assertTrue($this->attachedTo($second, Quotation::class, $quotation));
    }

    public function test_print_template_and_dashboard_images_reach_their_viewers(): void {
        $writer = $this->user();
        $logo   = $this->file($writer);
        $banner = $this->file($writer);
        $this->actingInBranch($writer);
        $permission = Permission::where('model', SalesOrder::class)->value('id');
        $template   = PrintTemplate::forceCreate(['name' => 'T', 'model' => SalesOrder::class, 'permission_id' => $permission, 'html' => $this->img($logo)]);
        $dashboard  = Dashboard::create(['title' => 'D', 'created_by_id' => $writer->id]);
        Desk::create(['name' => 'Desk', 'icon' => 'Home', 'type' => DeskType::Custom, 'owner_id' => $writer->id, 'is_shared_all' => true, 'dashboard_id' => $dashboard->id]);
        $dashboard->widgets()->create(['type' => 'text', 'order' => 0, 'width' => 'full', 'config' => ['html' => $this->img($banner)]]);
        $this->assertTrue($this->attachedTo($logo, PrintTemplate::class, $template->id));
        $this->assertTrue($this->attachedTo($banner, Dashboard::class, $dashboard->id));

        $viewer = $this->user(read: null);
        $this->assertFalse($this->allows($logo, $viewer));
        $this->assertTrue($this->allows($banner, $viewer));
        app()->bind(PermissionChecker::class, fn () => new PermissionChecker([SalesOrder::class => [0 => [['permissions' => ['print' => true]]]]]));
        $this->actingInBranch($viewer);
        request()->setUserResolver(fn () => $viewer);
        $this->assertTrue($this->allows($logo, $viewer));
    }

    public function test_email_and_section_template_images_open_for_those_who_may_use_the_template(): void {
        $writer = $this->user();
        $mail   = $this->file($writer);
        $part   = $this->file($writer);
        $this->actingInBranch($writer);
        $email   = EmailTemplate::create(['name' => 'E', 'subject' => 'S', 'model' => SalesOrder::class, 'body_html' => $this->img($mail)]);
        $section = QuotationSectionTemplate::create(['name' => 'B', 'title' => 'B', 'order' => 1, 'content' => $this->img($part)]);
        $pdf     = $this->file($writer);
        $pdf->forceFill(['mime_type' => 'application/pdf'])->saveQuietly();
        $this->attach($pdf, EmailTemplate::class, $email->id);
        $this->assertTrue($this->attachedTo($part, QuotationSectionTemplate::class, $section->id));

        $viewer = $this->user(read: null);
        foreach ([$mail, $part] as $file) {
            $this->assertFalse($this->allows($file, $viewer));
        }
        app()->bind(PermissionChecker::class, fn () => new PermissionChecker([
            SalesOrder::class => [0 => [['permissions' => ['print' => true]]]],
            Quotation::class  => [0 => [['permissions' => ['create' => true]]]],
        ]));
        $this->actingInBranch($viewer);
        request()->setUserResolver(fn () => $viewer);
        $this->assertTrue($this->allows($mail, $viewer));
        $this->assertTrue($this->allows($part, $viewer));
        $this->assertFalse($this->allows($pdf, $viewer)); // pemakai template hanya melihat gambarnya
    }

    public function test_chart_and_number_card_images_follow_the_desk_and_source(): void {
        $writer     = $this->user();
        $permission = fn (string $class): array => [0 => [['model' => $class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true, 'select' => true]]]];
        foreach ([NumberCard::class => ['number_card_id', 'card'], Chart::class => ['chart_id', 'chart']] as $class => [$column, $type]) {
            $files = ['shown' => $this->file($writer), 'offDesk' => $this->file($writer), 'noSource' => $this->file($writer), 'pdf' => $this->file($writer)];
            $files['pdf']->forceFill(['mime_type' => 'application/pdf'])->saveQuietly();
            $dashboard = Dashboard::create(['title' => "D{$column}", 'created_by_id' => $writer->id]);
            Desk::create(['name' => "Desk {$column}", 'icon' => 'Home', 'type' => DeskType::Custom, 'owner_id' => $writer->id, 'is_shared_all' => true, 'dashboard_id' => $dashboard->id]);
            foreach ($files as $case => $file) {
                $record = $class::forceCreate($this->widgetSource($class, $case === 'noSource' ? PrintTemplate::class : SalesOrder::class));
                if ($case !== 'offDesk') {
                    $dashboard->widgets()->create(['type' => $type, $column => $record->id, 'order' => 0, 'width' => 'full']);
                }
                $this->attach($file, $class, $record->id);
            }

            $viewer = $this->user(read: null);
            app()->forgetInstance(DeskResolverService::class);
            $this->actingAs($viewer);
            $this->withSession(['currentBranch' => $this->branchA->id]);
            session(['currentBranch' => $this->branchA->id, 'permissions' => [SalesOrder::class => $permission(SalesOrder::class)]]);
            request()->setUserResolver(fn () => $viewer);
            request()->setLaravelSession(app('session.store'));

            $this->assertTrue($this->allows($files['shown'], $viewer), $class);
            foreach (['offDesk', 'noSource', 'pdf'] as $case) {
                $this->assertFalse($this->allows($files[$case], $viewer), "{$class} {$case}");
            }
        }
    }

    public function test_log_filter_matches_the_single_file_rule_with_a_fixed_number_of_queries(): void {
        $viewer = $this->user();
        $main   = fn (): array => [
            $this->onOrder($this->branchA), $this->onOrder($this->branchB), $this->file($viewer), $this->file($this->uploader),
            $this->file($this->uploader, public: true), $this->attach($this->file($viewer), SalesOrder::class, (string) Str::ulid()),
        ];
        $signer = $this->user();
        $theirs = $this->file($signer);
        $signer->forceFill(['signature_file_id' => $theirs->id])->save();
        $main();
        $this->actingInBranch($viewer);
        $run = function (): array {
            request()->attributes->remove('approvedFileIds');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $query = Log::query()->where('loggable_type', File::class);
            app(CommandBranchScope::class)->constrainMorphed($query, 'loggable_type', 'loggable_id');
            $ids   = $query->pluck('loggable_id')->unique()->sort()->values()->all();
            $count = \count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$ids, $count];
        };
        $expected = fn (): array => File::query()->whereIn('id', Log::query()->withoutGlobalScopes()->where('loggable_type', File::class)->pluck('loggable_id'))
            ->get()->filter(fn (File $file): bool => $this->allows($file, $viewer))->pluck('id')->sort()->values()->all();

        $run(); // mengisi cache izin dan cabang
        [$ids, $few] = $run();
        $this->assertSame($expected(), $ids);
        $this->assertNotEmpty($ids);
        $main();
        $main();
        $this->actingInBranch($viewer);
        [$ids, $many] = $run();
        $this->assertSame($expected(), $ids);
        $this->assertSame($few, $many);
    }

    private function widgetSource(string $class, string $source): array {
        return ['model_class' => $source, ...($class === Chart::class
            ? ['chart_name' => 'C']
            : ['label' => 'N', 'function' => 'count'])];
    }

    public function test_signed_link_grant_opens_only_that_documents_files_until_it_expires(): void {
        $file   = $this->onOrder($this->branchA);
        $other  = $this->onOrder($this->branchA);
        $order  = Fileable::query()->where('file_id', $file->id)->value('fileable_id');
        $reader = $this->user(read: null);
        $this->actingInBranch($reader);
        $viaLink = fn (File $f, User $u): bool => FileAccess::allows($f, $u, $this->branchA->id, viaLink: true);
        $this->assertFalse($viaLink($file, $reader));

        FileAccess::grantByLink($reader, SalesOrder::class, $order, now()->addHour()->timestamp);

        $this->assertTrue($viaLink($file, $reader));
        $this->assertFalse($viaLink($other, $reader));
        $this->assertFalse($viaLink($file, $this->user(read: null)));
        $this->assertFalse($this->allows($file, $reader)); // filesId dan gambar editor tidak memakai hibah
        $this->assertFalse(FileAccess::allows($file, $reader, $this->branchB->id, viaLink: true));
        $this->get(route('files.preview', $file))->assertOk();
        $this->travel(2)->hours();
        $this->assertFalse($viaLink($file, $reader));
    }

    public function test_opening_a_signed_link_records_the_grant(): void {
        $file    = $this->onOrder($this->branchA);
        $order   = Fileable::query()->where('file_id', $file->id)->value('fileable_id');
        $reader  = $this->user(read: null);
        $expires = now()->addDay();
        $url     = URL::temporarySignedRoute('salesOrders.show', $expires, ['salesOrder' => $order, 'u' => $reader->id]);
        $this->actingAs($reader)->withSession(['currentBranch' => $this->branchA->id, 'permissions' => [], 'permissions_version' => '0|0|0|0']);
        $this->get(route('files.preview', $file))->assertNotFound();

        $this->withoutVite()->get($url);

        $this->get(route('files.preview', $file))->assertOk();
    }

    public function test_file_logs_follow_the_file_in_lists_details_and_command_search(): void {
        $hidden = $this->file($this->uploader);
        $viewer = $this->user(read: null);
        $viewer->branches()->attach([Branch::create(['name' => 'Pusat', 'code' => 'PS', 'is_main_branch' => true])->id]);
        BranchScopeCache::forget();
        $mine = $this->file($viewer);
        $logs = [];
        foreach ([$hidden, $mine] as $file) {
            $logs[] = Log::create(['user_id' => $this->uploader->id, 'loggable_type' => File::class, 'loggable_id' => $file->id, 'activity' => 'x'])->id;
        }
        foreach ([[File::class, $hidden->id], [File::class, $mine->id], [Log::class, $logs[0]], [Log::class, $logs[1]]] as $n => [$type, $id]) {
            DB::table('commands')->insert(['id' => (string) Str::ulid(), 'signature' => "s{$n}", 'type' => 'record', 'title' => "t{$n}", 'target_model_type' => $type, 'target_model_id' => $id]);
        }
        $other = Log::create(['user_id' => $this->uploader->id, 'loggable_type' => User::class, 'loggable_id' => $viewer->id, 'activity' => 'x'])->id;
        DB::table('commands')->insert(['id' => (string) Str::ulid(), 'signature' => 'lain', 'type' => 'record', 'title' => 'lain', 'target_model_type' => Log::class, 'target_model_id' => $other]);
        // Unggahan sendiri yang kini terlampir di dokumen cabang lain: lognya tidak keluar lewat relasi lookup.
        $moved = $this->attach($this->file($viewer), Item::class, (string) Str::ulid());
        $own   = Log::create(['user_id' => $viewer->id, 'loggable_type' => File::class, 'loggable_id' => $moved->id, 'activity' => 'rahasia-log'])->id;
        $this->actingInBranch($viewer);
        $scope = app(CommandBranchScope::class);

        $query = Log::query()->where('loggable_type', File::class);
        $scope->constrainMorphed($query, 'loggable_type', 'loggable_id');
        $this->assertContains($logs[1], $query->pluck('id')->all());
        $this->assertNotContains($logs[0], $query->pluck('id')->all());

        $commands = Command::query();
        $scope->constrainRecords($commands);
        // Log berkas tidak dicari sama sekali; log lain tetap.
        $this->assertSame([$other], $commands->pluck('target_model_id')->all());

        $this->assertFalse($scope->canSeeDocument(File::class, $hidden->id));
        $this->assertTrue($scope->canSeeDocument(File::class, $mine->id));

        $this->withoutVite()->withSession(['currentBranch' => $this->branchA->id, 'permissions' => [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]], 'permissions_version' => '0|0|0|0']);
        $this->get(route('logs.show', $logs[0]))->assertNotFound();
        $with = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model'), ['model' => File::class, 'id' => $moved->id, 'with' => ['logs']]);
        $this->assertStringNotContainsString($own, (string) $with->assertOk()->getContent());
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

    public function test_upload_records_the_uploader(): void {
        $user = $this->user(read: null);
        $this->actingAs($user);
        $request = Request::create('/', 'POST', ['name' => ['a'], 'isPublic' => ['false']], files: ['files' => [UploadedFile::fake()->image('a.png')]]);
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
    private function inliner(?User $user, ?string $branchId, object ...$owners): OwnImageInliner {
        return new OwnImageInliner($user, $branchId, array_map(fn (object $owner): array => [$owner::class, $owner->id], $owners));
    }

    public function test_queued_pdf_embeds_private_image_only_for_an_allowed_actor(): void {
        $file    = $this->onOrder($this->branchA);
        $order   = SalesOrder::find(Fileable::query()->where('file_id', $file->id)->value('fileable_id'));
        $src     = "/files/{$file->id}/preview";
        $allowed = $this->user();

        $this->assertStringStartsWith('data:image/png', (string) $this->inliner($allowed, $this->branchA->id, $order)->dataUri($src));
        $this->assertNull($this->inliner($allowed, null, $order)->dataUri($src));
        $this->assertNull($this->inliner($this->user(read: null), $this->branchA->id, $order)->dataUri($src));
        $this->assertNull($this->inliner(null, $this->branchA->id, $order)->dataUri($src));
    }

    public function test_an_address_planted_elsewhere_is_not_embedded_even_for_an_allowed_actor(): void {
        $secret  = $this->onOrder($this->branchA);
        $planted = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $email   = EmailTemplate::create(['name' => 'E', 'subject' => 'S', 'model' => SalesOrder::class, 'body_html' => $this->img($secret)]);
        $allowed = $this->user();
        $src     = "/files/{$secret->id}/preview";
        $body    = $this->img($secret);

        $this->assertTrue($this->allows($secret, $allowed));
        $inliner = $this->inliner($allowed, $this->branchA->id, $planted, $email);
        $this->assertNull($inliner->dataUri($src));
        $this->assertSame([$body, []], $inliner->embedInMail($body));

        $this->attach($secret, SalesOrder::class, $planted->id);
        $this->assertNotNull($this->inliner($allowed, $this->branchA->id, $planted)->dataUri($src));
    }

    public function test_mail_also_carries_the_senders_own_unattached_upload_but_pdf_does_not(): void {
        $sender = $this->user();
        $own    = $this->file($sender);
        $others = $this->file($this->uploader);
        $this->actingInBranch($sender);
        $inliner = $this->inliner($sender, $this->branchA->id);

        [$body, $embeds] = $inliner->embedInMail($this->img($own, $others));

        $this->assertSame(['img-' . $own->id], array_column($embeds, 'cid'));
        $this->assertStringContainsString('/files/' . $others->id . '/preview', $body);
        $this->assertNull($inliner->dataUri("/files/{$own->id}/preview"));

        $sender->forceFill(['signature_file_id' => $own->id])->save();
        $this->assertSame([], $this->inliner($sender, $this->branchA->id)->embedInMail($this->img($own))[1]);
    }

    public function test_repeated_image_is_one_part_and_a_file_gone_by_send_time_is_skipped(): void {
        $image           = $this->file($this->uploader, public: true);
        [$html, $embeds] = $this->inliner($this->uploader, $this->branchA->id)->embedInMail($this->img($image, $image));
        $this->assertCount(1, $embeds);
        $this->assertSame(2, substr_count($html, 'cid:img-' . $image->id));

        Storage::delete($image->path);
        Notification::route('mail', 'a@example.test')->notifyNow(new EmailTemplateSendNotification('s', $html, embeds: $embeds));

        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getAttachments());
    }

    public function test_signature_is_never_embedded(): void {
        $signature = $this->file($this->uploader, public: true);
        $this->uploader->forceFill(['signature_file_id' => $signature->id])->save();

        $this->assertNull($this->inliner($this->uploader, $this->branchA->id)->dataUri("/files/{$signature->id}/preview"));
    }

    public function test_mail_carries_the_image_as_an_inline_part(): void {
        $own  = $this->file($this->uploader, public: true);
        $body = $this->img($own) . '<a href="/files/' . $own->id . '/preview">tautan</a>';

        [$html, $embeds] = $this->inliner($this->uploader, $this->branchA->id)->embedInMail($body);
        Notification::route('mail', 'a@example.test')->notifyNow(new EmailTemplateSendNotification('s', $html, embeds: $embeds));
        Notification::route('mail', 'a@example.test')->notifyNow(new EmailTemplateTestNotification('s', $html, $embeds));

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        foreach ($messages as $sent) {
            $message = $sent->getOriginalMessage();
            $raw     = quoted_printable_decode($sent->toString());
            $parts   = $message->getAttachments();
            $this->assertCount(1, $parts);
            $this->assertSame('inline', $parts[0]->getDisposition());
            $this->assertSame(base64_decode(self::PNG), $parts[0]->getBody());
            // Symfony mengganti `cid:nama` dengan Content-ID bagiannya saat surel dirakit.
            $this->assertStringContainsString('src="cid:' . $parts[0]->getContentId() . '"', $raw);
            $this->assertStringContainsString('href="/files/' . $own->id . '/preview"', $raw);
        }
    }

    public function test_email_job_embeds_the_documents_image_but_not_a_planted_one(): void {
        $attached = $this->onOrder($this->branchA);
        $planted  = $this->onOrder($this->branchA);
        $order    = Fileable::query()->where('file_id', $attached->id)->value('fileable_id');
        $sender   = $this->user();
        $this->actingInBranch($sender);
        $job = new SendEmailWithPdfJob(SalesOrder::class, $order, 'a@example.test', [], [], 's', $this->img($attached, $planted), [], false, null);

        app()->call([$job, 'handle']);

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertCount(1, $messages->first()->getOriginalMessage()->getAttachments());
        $this->assertStringContainsString('/files/' . $planted->id . '/preview', quoted_printable_decode($messages->first()->toString()));
    }

    public function test_backfill_attaches_saved_images_once(): void {
        $owner                                                    = $this->uploader;
        [$print, $mail, $comment, $todoImage, $widget, $response] = array_map(fn () => $this->file($owner), range(1, 6));
        [$signature, $generated, $elsewhere, $removed, $text]     = array_map(fn ()     => $this->file($owner), range(1, 5));
        $owner->forceFill(['signature_file_id' => $signature->id])->save();
        $text->forceFill(['mime_type' => 'application/pdf'])->saveQuietly();
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $this->attach($elsewhere, SalesOrder::class, $order->id);
        Fileable::create(['fileable_type' => SalesOrder::class, 'fileable_id' => $order->id, 'file_id' => $generated->id, 'is_generated_pdf' => true]);
        Fileable::query()->where('file_id', $generated->id)->delete();

        $template = PrintTemplate::forceCreate(['name' => 'T', 'model' => SalesOrder::class, 'permission_id' => Permission::where('model', SalesOrder::class)->value('id'),
            'html'                                     => $this->img($print, $signature, $generated, $elsewhere, $removed, $text)]);
        Fileable::create(['fileable_type' => PrintTemplate::class, 'fileable_id' => $template->id, 'file_id' => $removed->id]);
        Fileable::query()->where('file_id', $removed->id)->delete();
        $email = EmailTemplate::create(['name' => 'E', 'subject' => 'S', 'body_html' => $this->img($mail)]);
        $this->comment(SalesOrder::class, $order->id, $this->img($comment));
        $todo      = Todo::factory()->create(['description' => $this->img($todoImage), 'reference_type' => null, 'reference_id' => null]);
        $dashboard = Dashboard::create(['title' => 'D', 'created_by_id' => $owner->id]);
        $dashboard->widgets()->create(['type' => 'text', 'order' => 0, 'width' => 'full', 'config' => ['html' => $this->img($widget)]]);
        $ticket = Ticket::factory()->create();
        TicketResponse::create(['ticket_id' => $ticket->id, 'type' => 'comment', 'subject' => 's', 'status' => 'open', 'user_id' => $owner->id, 'content' => 'x',
            'content_json'                  => ['content' => [['attrs' => ['src' => "/files/{$response->id}/preview"]]]]]);

        $migration = require database_path('migrations/2026_12_29_000000_attach_embedded_editor_images.php');
        $migration->up();

        $this->assertTrue($this->attachedTo($print, PrintTemplate::class, $template->id));
        $this->assertTrue($this->attachedTo($mail, EmailTemplate::class, $email->id));
        $this->assertTrue($this->attachedTo($comment, SalesOrder::class, $order->id));
        $this->assertTrue($this->attachedTo($todoImage, Todo::class, $todo->id));
        $this->assertTrue($this->attachedTo($widget, Dashboard::class, $dashboard->id));
        $this->assertTrue($this->attachedTo($response, Ticket::class, $ticket->id));
        foreach (compact('signature', 'generated', 'elsewhere', 'removed', 'text') as $name => $skipped) {
            $this->assertFalse($this->attachedTo($skipped, PrintTemplate::class, $template->id), $name);
        }
        $count = Fileable::withTrashed()->count();
        $this->assertSame(0, EditorImages::backfill()['attached']);
        $this->assertSame($count, Fileable::withTrashed()->count());
    }

    public function test_using_a_section_template_does_not_attach_an_address_planted_in_it(): void {
        $secret = $this->onOrder($this->branchA);
        QuotationSectionTemplate::create(['name' => 'B', 'title' => 'B', 'order' => 1, 'content' => $this->img($secret)]);
        $this->actingInBranch($this->user());
        $quotation = (string) Str::ulid();

        EditorImages::saved(new QuotationSection(['quotation_id' => $quotation, 'content' => $this->img($secret)]));

        $this->assertFalse($this->attachedTo($secret, Quotation::class, $quotation));
    }

    public function test_library_query_count_does_not_grow_with_the_number_of_files(): void {
        $user = $this->user();
        $this->actingInBranch($user);
        $count = function (int $files, array $query = []) use ($user): int {
            for ($i = 0; $i < $files; $i++) {
                $this->file($user);
            }
            $this->attach($this->file($user), SalesOrder::class, SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id])->id);
            BranchScopeCache::forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('files.index', $query), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
            DB::disableQueryLog();

            return \count(DB::getQueryLog());
        };
        $count(1);

        $this->assertSame($count(2), $count(8));
        $this->assertSame($count(2, ['search' => 'gambar']), $count(8, ['search' => 'gambar']));

        // Pencarian tetap hanya unggahan sendiri yang boleh dibuka (kondisi OR dikelompokkan).
        $others = $this->file($this->uploader);
        $closed = $this->attach($this->file($user), SalesOrder::class, SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id])->id);
        $open   = $this->file($user);
        $this->get(route('files.index', ['search' => 'gambar']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertSee($open->id)->assertDontSee($others->id)->assertDontSee($closed->id);
    }

    public function test_jobs_pass_the_actor_and_branch_to_the_renderer(): void {
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $gone  = User::factory()->create();
        $gone->delete();
        PrintTemplate::forceCreate(['name' => 'T', 'model' => SalesOrder::class, 'is_default' => true, 'permission_id' => Permission::where('model', SalesOrder::class)->value('id')]);
        $this->mock(PrintTemplateRenderService::class)->shouldReceive('renderDocument')->andReturn('<p></p>');
        $this->mock(PdfAttachmentService::class)->shouldReceive('attach')->andReturn($this->file($this->uploader, public: true));
        $seen = [];
        $this->mock(PdfExportService::class)->shouldReceive('generate')->andReturnUsing(function ($html, $template, $user, $branch, $document) use (&$seen, $order): string {
            $this->assertTrue($order->is($document));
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
