<?php

namespace Tests\Feature\Core;

use App\Models\Core\Country;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\ItemVariant;
use App\Services\Core\Lookup\FinancialData;
use App\Services\Core\Lookup\LookupJoinGate;
use App\Services\Core\Lookup\LookupModels;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Pemeriksaan lookup tidak boleh memindai seluruh `app/Models` berulang kali, dan hasil simpanannya wajib berganti
 * begitu berkas model berubah.
 */
class LookupModelsCacheTest extends TestCase {
    use RefreshDatabase;

    private int $scans = 0;

    protected function setUp(): void {
        parent::setUp();

        // Setiap pemindaian menulis hasilnya sekali ke cache store.
        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            $this->scans += \str_starts_with($event->key, 'lookup_models:') ? 1 : 0;
        });
    }

    public function test_lists_models_with_their_tables(): void {
        $this->assertSame('general_ledgers', LookupModels::all()[GeneralLedger::class]);
        $this->assertContains(Country::class, LookupModels::forTable('countries'));
        $this->assertContains(GeneralLedger::class, FinancialData::models());
        $this->assertContains('general_ledgers', FinancialData::tables());
    }

    public function test_financial_checks_and_joins_read_the_model_folder_once_per_process(): void {
        File::partialMock()->shouldReceive('allFiles')->once()->passthru();

        for ($i = 0; $i < 3; $i++) {
            FinancialData::models();
            FinancialData::tables();
            FinancialData::contains(Country::class);
            LookupJoinGate::validate(ItemVariant::class, ['item_alternatives' => ['on' => ['item_alternatives.item_id', '=', 'item_variants.id']]]);
        }

        $this->assertSame(1, $this->scans);
    }

    public function test_next_request_reuses_the_cached_scan(): void {
        LookupModels::all();
        LookupModels::forgetMemo();
        LookupModels::all();

        $this->assertSame(1, $this->scans);
    }

    public function test_a_changed_model_file_triggers_a_new_scan(): void {
        $file     = app_path('Models/Core/Country.php');
        $original = \filemtime($file);
        LookupModels::all();

        try {
            \touch($file, $original + 60);
            \clearstatcache();
            LookupModels::forgetMemo();
            LookupModels::all();
        } finally {
            \touch($file, $original);
            \clearstatcache();
        }

        $this->assertSame(2, $this->scans);
    }
}
