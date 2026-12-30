<?php

namespace Tests\Feature\CRM;

use App\Enums\FormStatus;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\User\User;
use App\Services\Core\FileAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Gambar bagian Quotation dilampirkan saat disimpan; revisi hanya membawa yang sudah terlampir di dokumen asal. */
class QuotationSectionImageTest extends QuotationTestCase {
    private function image(): File {
        Storage::fake();
        Schema::whenTableDoesntHaveColumn('files', 'parent_id', function ($table): void {
            $table->ulid('parent_id')->nullable();
            foreach (['lft', 'rgt', 'depth'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
        });

        return File::create(['name' => 'g', 'path' => 'files/' . Str::ulid() . '.png', 'extension' => 'png', 'mime_type' => 'image/png', 'is_public' => false, 'created_by_id' => $this->user->id]);
    }

    private function attached(File $file, Quotation $quotation): bool {
        return Fileable::query()->where(['file_id' => $file->id, 'fileable_type' => Quotation::class, 'fileable_id' => $quotation->id])->exists();
    }

    public function test_saved_section_images_are_attached_and_amend_carries_only_those(): void {
        $inserted = $this->image();
        $planted  = $this->image();
        $source   = $this->storeQuotation(['sections' => [['title' => 'T', 'content' => '<p><img src="/files/' . $inserted->id . '/preview"></p>']]]);
        $this->assertTrue($this->attached($inserted, $source));

        DB::table('quotation_sections')->where('quotation_id', $source->id)->update([
            'content' => '<p><img src="/files/' . $inserted->id . '/preview"><img src="/files/' . $planted->id . '/preview"></p>',
        ]);
        $this->actingAs($this->user)->withSession($this->permissionSession());
        $source->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $source->fresh()->amend();

        $this->assertSame(1, $revision->sections()->count());
        $this->assertTrue($this->attached($inserted, $revision));
        $this->assertFalse($this->attached($planted, $revision));
    }

    /** Pemakai template tanpa izin baca template: gambarnya ikut ke Quotation; alamat yang tidak bisa dibukanya tidak. */
    public function test_template_images_follow_into_the_quotation_without_template_read_permission(): void {
        $author = User::factory()->create();
        $image  = $this->image();
        $image->forceFill(['created_by_id' => $author->id])->saveQuietly();
        $planted = $this->image();
        $planted->forceFill(['created_by_id' => $author->id])->saveQuietly();
        $template = QuotationSectionTemplate::create(['name' => 'B', 'title' => 'B', 'order' => 1, 'content' => '<p>x</p>']);
        Fileable::create(['fileable_type' => QuotationSectionTemplate::class, 'fileable_id' => $template->id, 'file_id' => $image->id]);

        $quotation = $this->storeQuotation(['sections' => [['title' => 'T', 'content' => '<p><img src="/files/' . $image->id . '/preview"><img src="/files/' . $planted->id . '/preview"></p>']]]);

        $this->assertTrue($this->attached($image, $quotation));
        $this->assertFalse($this->attached($planted, $quotation));
        $this->assertTrue(FileAccess::allows($image, $this->user, $this->branch->id));
    }
}
