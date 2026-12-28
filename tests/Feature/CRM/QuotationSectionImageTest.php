<?php

namespace Tests\Feature\CRM;

use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\CRM\Quotation;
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
        $revision = $source->fresh()->amend();

        $this->assertSame(1, $revision->sections()->count());
        $this->assertTrue($this->attached($inserted, $revision));
        $this->assertFalse($this->attached($planted, $revision));
    }
}
