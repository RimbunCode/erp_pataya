<?php

namespace Tests\Unit\Finances\Tax;

use App\Models\Finances\Tax;
use App\Services\Finances\Tax\DocumentTaxRules;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Temuan verifikasi 45: dokumen turunan tidak boleh membawa `tax_rule_version_id` milik dokumen sumber.
 */
class DocumentTaxRulesPrefillTest extends TestCase {
    private function taxWithPivot(string $id, string $versionId): Tax {
        $tax = new Tax;
        $tax->forceFill(['id' => $id]);
        $tax->setRelation('pivot', (new Pivot)->forceFill(['tax_rule_version_id' => $versionId]));

        return $tax;
    }

    public function test_pivot_versi_sumber_dibuang_dan_model_sumber_tidak_berubah(): void {
        $source = $this->taxWithPivot('tax-1', 'versi-sumber');
        $item   = (object) ['taxes' => new Collection([$source]), 'tax' => null];

        $result = DocumentTaxRules::prefillTaxes($item);

        $this->assertCount(1, $result);
        $this->assertSame('tax-1', $result[0]->id);
        $this->assertFalse($result[0]->relationLoaded('pivot'));
        $this->assertTrue($source->relationLoaded('pivot'));
    }

    public function test_pajak_tunggal_lama_dipakai_bila_tidak_ada_pajak_majemuk(): void {
        $single = new Tax;
        $single->forceFill(['id' => 'tax-lama']);
        $item = (object) ['taxes' => new Collection, 'tax' => $single];

        $result = DocumentTaxRules::prefillTaxes($item);

        $this->assertSame(['tax-lama'], array_map(fn (Tax $tax) => $tax->id, $result));
    }

    public function test_tanpa_pajak_menghasilkan_daftar_kosong(): void {
        $item = (object) ['taxes' => new Collection, 'tax' => null];

        $this->assertSame([], DocumentTaxRules::prefillTaxes($item));
    }
}
