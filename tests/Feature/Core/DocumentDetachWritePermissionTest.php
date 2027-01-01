<?php

namespace Tests\Feature\Core;

use App\Models\Core\Country;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\FormatingSeries;
use App\Models\Core\Log;
use App\Models\Core\Tag;
use App\Models\Core\Taggable;
use App\Models\Core\Todo;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Melepas lampiran, tag, dan penugasan dari dokumen wajib izin ubah (`write`), bukan hanya `read`
 * (pengetatan akses, diputuskan 17 Desember 2026). Penambahan tetap cukup dengan `read`.
 */
class DocumentDetachWritePermissionTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        FormatingSeries::create([
            'model'  => Todo::class,
            'name'   => 'ToDo',
            'format' => 'TODO/@[yy]-@[mm]/@[iiii]',
            'logs'   => ['imy' => []],
        ]);

        $this->user = User::factory()->create();
    }

    /** @param  array<string, bool>  $actions */
    private function as(array $actions): static {
        return $this
            ->withSession([
                'permissions' => [Country::class => [0 => [[
                    'model' => Country::class, 'level' => 0, 'only_creator' => false, 'permissions' => $actions,
                ]]]],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    private function attachments(Country $country): array {
        $fileId = (string) Str::ulid();
        DB::table('files')->insert(['id' => $fileId, 'name' => 'bukti.pdf', 'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]);
        $file = File::findOrFail($fileId);
        Fileable::create(['fileable_id' => $country->getKey(), 'fileable_type' => Country::class, 'file_id' => $file->id]);
        $tag = Tag::create(['name' => 'tag-uji']);
        Taggable::create(['taggable_id' => $country->getKey(), 'taggable_type' => Country::class, 'tag_id' => $tag->id]);
        $todo = Todo::factory()->create([
            'reference_id'    => $country->getKey(),
            'reference_type'  => Country::class,
            'allocated_to_id' => User::factory()->create()->id,
        ]);

        return [$file, $tag, $todo];
    }

    public function test_read_only_user_cannot_detach_file_tag_or_assignee(): void {
        $country             = Country::factory()->create();
        [$file, $tag, $todo] = $this->attachments($country);
        $read                = ['select' => true, 'read' => true];

        $this->as($read)->delete(route('countries.removeFile', ['country' => $country, 'id' => $file->id]));
        $this->as($read)->delete(route('countries.removeTag', ['country' => $country, 'id' => $tag->id]));
        $this->as($read)->delete(route('countries.removeAssignee', ['country' => $country, 'id' => $todo->id]));

        $this->assertDatabaseHas('fileables', ['fileable_id' => $country->getKey(), 'file_id' => $file->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('taggables', ['taggable_id' => $country->getKey(), 'tag_id' => $tag->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('todos', ['id' => $todo->id, 'deleted_at' => null]);
    }

    public function test_user_with_write_permission_can_detach_file_tag_and_assignee(): void {
        $country             = Country::factory()->create();
        [$file, $tag, $todo] = $this->attachments($country);
        $write               = ['select' => true, 'read' => true, 'write' => true];

        $this->as($write)->delete(route('countries.removeFile', ['country' => $country, 'id' => $file->id]))->assertRedirect();
        $this->as($write)->delete(route('countries.removeTag', ['country' => $country, 'id' => $tag->id]))->assertRedirect();
        $this->as($write)->delete(route('countries.removeAssignee', ['country' => $country, 'id' => $todo->id]))->assertRedirect();

        $this->assertSoftDeleted('fileables', ['fileable_id' => $country->getKey(), 'file_id' => $file->id]);
        $this->assertSoftDeleted('taggables', ['taggable_id' => $country->getKey(), 'tag_id' => $tag->id]);
        $this->assertSoftDeleted('todos', ['id' => $todo->id]);
        // W9B-A3: ketiga pelepasan tercatat di log dokumennya.
        $this->assertSame(3, Log::where('loggable_type', Country::class)->where('loggable_id', $country->getKey())->where('activity', 'like', '%removed the%')->count());
    }

    public function test_read_only_user_can_still_add_a_tag(): void {
        $country = Country::factory()->create();

        $this->as(['select' => true, 'read' => true])
            ->post(route('countries.addTag', ['country' => $country]), ['name' => 'baru', 'new' => true, 'isNew' => true])
            ->assertRedirect();
    }
}
