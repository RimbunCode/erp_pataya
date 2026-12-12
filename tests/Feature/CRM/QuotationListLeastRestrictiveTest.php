<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\Quotation;
use App\Models\User\User;
use Illuminate\Support\Facades\DB;

/**
 * Halaman daftar dokumen submitable mengikuti izin paling longgar (keputusan pemilik produk 11 Desember 2026):
 * pengguna dengan dua peran (satu penuh, satu "hanya milik sendiri") melihat semua dokumen yang sudah diajukan,
 * apa pun urutan baris izinnya; hanya bila semua entri pemberi `select` hanya-milik-sendiri daftar dibatasi.
 */
class QuotationListLeastRestrictiveTest extends QuotationTestCase {
    /**
     * @return array<string, array{0: list<bool>, 1: bool}>
     */
    public static function permissionRowsProvider(): array {
        return [
            'satu peran penuh'               => [[false], false],
            'satu peran hanya milik sendiri' => [[true], true],
            'penuh lalu hanya milik sendiri' => [[false, true], false],
            'hanya milik sendiri lalu penuh' => [[true, false], false],
            'dua peran hanya milik sendiri'  => [[true, true], true],
        ];
    }

    /**
     * @param  list<bool>  $flags
     *
     * @dataProvider permissionRowsProvider
     */
    public function test_the_list_page_follows_the_loosest_permission_entry(array $flags, bool $expectedOnlyCreator): void {
        $other = User::factory()->create();
        $this->affiliateWithMainBranch($other);
        $this->user->branches()->attach($this->branch->id);

        $mine   = $this->storeQuotation();
        $theirs = $this->storeQuotation();
        DB::table('quotations')->where('id', $mine->id)->update(['created_by_id' => $this->user->id, 'submitted_at' => now()]);
        DB::table('quotations')->where('id', $theirs->id)->update(['created_by_id' => $other->id, 'submitted_at' => now()]);

        $session                                     = $this->permissionSession();
        $entry                                       = $session['permissions'][Quotation::class][0][0];
        $session['permissions'][Quotation::class][0] = array_map(fn (bool $onlyCreator) => [...$entry, 'only_creator' => $onlyCreator], $flags);

        $ids = array_column(
            $this->actingAs($this->user)
                ->withSession($session)
                ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => '1'])
                ->getJson(route('quotations.index'))
                ->assertOk()
                ->json('props.data.data') ?? [],
            'id',
        );

        $this->assertContains($mine->id, $ids);
        if ($expectedOnlyCreator) {
            $this->assertNotContains($theirs->id, $ids);
        } else {
            $this->assertContains($theirs->id, $ids);
        }
    }
}
