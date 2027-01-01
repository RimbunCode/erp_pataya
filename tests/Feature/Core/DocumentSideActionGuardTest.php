<?php

namespace Tests\Feature\Core;

use App\Models\Core\Country;
use App\Models\Core\Log;
use App\Models\Core\Tag;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DocumentSideActionGuardTest extends TestCase {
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

        $this->user = User::factory()->create();
        $this->withSession([
            'permissions' => [Country::class => [0 => [[
                'model' => Country::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true],
            ]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->withCookie('lang', 'en')->actingAs($this->user);
    }

    public function test_side_actions_on_a_missing_document_are_not_found(): void {
        $tag = Tag::create(['name' => 'ada']);

        $this->post(route('countries.addComment', 'ZZ'), ['comment' => '<p>halo</p>'])->assertNotFound();
        $this->post(route('countries.addTag', 'ZZ'), ['id' => $tag->id, 'name' => $tag->name])->assertNotFound();
        $this->post(route('countries.addFile', 'ZZ'), [])->assertNotFound();

        $this->assertDatabaseCount('taggables', 0);
    }

    public function test_tag_needs_a_known_id_and_new_names_reuse_the_existing_tag(): void {
        $country = Country::factory()->create();
        Tag::create(['name' => 'Penting']);

        $this->post(route('countries.addTag', $country), ['name' => 'lain'])->assertSessionHasErrors('id');
        $this->post(route('countries.addTag', $country), ['name' => 'penting', 'isNew' => true])->assertRedirect();
        $this->post(route('countries.addTag', $country), ['name' => 'penting', 'isNew' => true])->assertRedirect();

        $this->assertDatabaseCount('tags', 1);
        $this->assertDatabaseCount('taggables', 1);
    }

    public function test_comment_belongs_to_the_document_in_the_address_and_may_be_removed(): void {
        [$first, $second] = [Country::factory()->create(), Country::factory()->create()];
        $this->post(route('countries.addComment', $first), ['comment' => '<p>halo</p>'])->assertRedirect();
        $comment = Log::where('type', 'comment')->firstOrFail();

        $this->put(route('countries.editComment', [$second, $comment]), ['comment' => '<p>ubah</p>'])->assertNotFound();
        $this->delete(route('countries.removeComment', [$second, $comment]))->assertNotFound();
        $this->delete(route('countries.removeComment', [$first, $comment]))->assertRedirect();

        $this->assertSoftDeleted('logs', ['id' => $comment->id]);
    }

    public function test_comment_without_visible_content_is_rejected(): void {
        $country = Country::factory()->create();

        $this->post(route('countries.addComment', $country), ['comment' => '<p></p>'])->assertSessionHasErrors('comment');
        $this->post(route('countries.addComment', $country), ['comment' => '<script>x()</script>'])->assertSessionHasErrors('comment');
    }
}
