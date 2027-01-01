<?php

namespace Tests\Feature\Core;

use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\Desk;
use App\Models\Core\MenuItem;
use App\Models\Core\PrintTemplate;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\Finances\Account;
use App\Models\Inventory\Unit;
use Database\Seeders\AccountSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DeskSeeder;
use Database\Seeders\ErrorLensConfigurationSeeder;
use Database\Seeders\PreferenceSeeder;
use Database\Seeders\QuotationPrintTemplateSeeder;
use Database\Seeders\QuotationSectionTemplateSeeder;
use Database\Seeders\StandardPrintTemplateSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Narolalabs\ErrorLens\Models\ErrorLogConfig;
use Tests\TestCase;

/**
 * Seeder data referensi dijalankan pada tiap deploy lewat daftar per kelas di skrip deploy, jadi harus "buat bila belum
 * ada": hasil penyesuaian admin tidak ditimpa dan data bawaan yang sengaja dihapus tidak dibuat ulang (17 Desember 2026).
 */
class ReferenceSeedersNonOverwriteTest extends TestCase {
    use RefreshDatabase;

    public function test_account_seeder_keeps_edited_accounts_skips_deleted_ones_and_adds_missing_ones(): void {
        Account::initPermissions();
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        $this->seed(AccountSeeder::class);

        $fixedAsset = Account::where('account_number', '1110')->firstOrFail();
        $fixedAsset->forceFill(['account_name' => 'Aset Tetap Kantor'])->saveQuietly();
        Account::where('account_number', '1120')->update(['deleted_at' => now()]);
        Account::where('account_number', '5210')->forceDelete();
        $count = Account::withTrashed()->count();

        $this->seed(AccountSeeder::class);

        $this->assertSame('Aset Tetap Kantor', $fixedAsset->fresh()->account_name);
        $this->assertSame(1, Account::withTrashed()->where('account_number', '1120')->count());
        $this->assertTrue(Account::withTrashed()->where('account_number', '1120')->firstOrFail()->trashed());
        // Akun yang hilang (hapus permanen) dibuat lagi dengan induk yang sudah ada.
        $recreated = Account::where('account_number', '5210')->firstOrFail();
        $this->assertSame(Account::where('account_number', '5200')->value('id'), $recreated->parent_id);
        $this->assertSame($count + 1, Account::withTrashed()->count());
    }

    public function test_account_seeder_keeps_the_balance_type_changed_by_admin(): void {
        Account::initPermissions();
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        $this->seed(AccountSeeder::class);
        Account::where('account_number', '1110')->update(['balance_type' => 'credit', 'account_type' => 'current_asset']);

        $this->seed(AccountSeeder::class);

        $account = Account::where('account_number', '1110')->firstOrFail();
        $this->assertSame('credit', $account->balance_type);
        $this->assertSame('current_asset', $account->account_type?->value ?? $account->account_type);
    }

    public function test_unit_seeder_keeps_edited_units(): void {
        $this->seed(UnitSeeder::class);
        $unit = Unit::where('code', 'set')->firstOrFail();
        $unit->forceFill(['name' => 'Paket Lengkap'])->saveQuietly();
        $total = Unit::count();

        $this->seed(UnitSeeder::class);

        $this->assertSame('Paket Lengkap', $unit->fresh()->name);
        $this->assertSame($total, Unit::count());
    }

    public function test_quotation_section_template_seeder_keeps_edited_content(): void {
        $this->seed(QuotationSectionTemplateSeeder::class);
        $template = QuotationSectionTemplate::query()->firstOrFail();
        $template->forceFill(['content' => 'Isi hasil sunting admin'])->saveQuietly();
        $total = QuotationSectionTemplate::count();

        $this->seed(QuotationSectionTemplateSeeder::class);

        $this->assertSame('Isi hasil sunting admin', $template->fresh()->content);
        $this->assertSame($total, QuotationSectionTemplate::count());
    }

    public function test_standard_print_template_seeder_keeps_edited_and_deleted_templates(): void {
        $this->seed(StandardPrintTemplateSeeder::class);
        $definitions = StandardPrintTemplateSeeder::definitions();
        $edited      = PrintTemplate::where('name', StandardPrintTemplateSeeder::nameFor($definitions[0]['label']))->firstOrFail();
        $edited->forceFill(['html' => '<p>diubah admin</p>'])->saveQuietly();
        $deleted = PrintTemplate::where('name', StandardPrintTemplateSeeder::nameFor($definitions[1]['label']))->firstOrFail();
        $deleted->forceFill(['is_default' => false])->saveQuietly();
        $deleted->delete();
        $total = PrintTemplate::withTrashed()->count();

        $this->seed(StandardPrintTemplateSeeder::class);

        $this->assertSame('<p>diubah admin</p>', $edited->fresh()->html);
        $this->assertTrue(PrintTemplate::withTrashed()->findOrFail($deleted->id)->trashed());
        $this->assertSame($total, PrintTemplate::withTrashed()->count());
    }

    public function test_quotation_print_template_seeder_keeps_existing_templates(): void {
        $this->seed(QuotationPrintTemplateSeeder::class);
        $name     = Quotation::PRINT_TEMPLATE_BY_TYPE['spare_part'];
        $template = PrintTemplate::where('name', $name)->firstOrFail();
        $template->forceFill(['html' => '<p>diubah admin</p>'])->saveQuietly();
        $total = PrintTemplate::withTrashed()->count();

        $this->seed(QuotationPrintTemplateSeeder::class);

        $this->assertSame('<p>diubah admin</p>', $template->fresh()->html);
        $this->assertSame($total, PrintTemplate::withTrashed()->count());
    }

    public function test_desk_seeder_keeps_edited_deleted_and_detached_menu_items(): void {
        (new DeskSeeder)->run();
        $edited = MenuItem::where('route_name', 'suppliers.*')->firstOrFail();
        $edited->forceFill(['label' => 'Vendor Kami', 'order' => 99])->saveQuietly();
        $detached = MenuItem::where('route_name', 'customers.*')->firstOrFail();
        $detached->desks()->detach();
        $deleted = MenuItem::where('route_name', 'items.*')->firstOrFail();
        $deleted->delete();
        $total = MenuItem::withTrashed()->count();

        (new DeskSeeder)->run();

        $this->assertSame('Vendor Kami', $edited->fresh()->label);
        $this->assertSame(99, (int) $edited->fresh()->order);
        $this->assertSame(0, $detached->desks()->count());
        $this->assertTrue(MenuItem::withTrashed()->findOrFail($deleted->id)->trashed());
        $this->assertSame($total, MenuItem::withTrashed()->count());
    }

    public function test_desk_seeder_creates_a_menu_item_that_is_missing(): void {
        (new DeskSeeder)->run();
        $item = MenuItem::where('route_name', 'suppliers.*')->firstOrFail();
        $item->desks()->detach();
        $item->forceDelete();

        (new DeskSeeder)->run();

        $recreated = MenuItem::where('route_name', 'suppliers.*')->firstOrFail();
        $this->assertGreaterThan(0, $recreated->desks()->count());
    }

    public function test_error_lens_seeder_keeps_changed_preferences(): void {
        (new ErrorLensConfigurationSeeder)->run();
        ErrorLogConfig::where('key', 'error_preferences.logDeleteAfterDays')->update(['value' => '90']);

        (new ErrorLensConfigurationSeeder)->run();

        $this->assertSame('90', ErrorLogConfig::where('key', 'error_preferences.logDeleteAfterDays')->value('value'));
        $this->assertSame(1, ErrorLogConfig::where('key', 'error_preferences.logDeleteAfterDays')->count());
    }

    public function test_country_seeder_keeps_edited_countries_and_currencies(): void {
        Http::fake([
            'api.restcountries.com/*' => Http::response(['data' => [
                'objects' => [[
                    'codes'         => ['alpha_2' => 'ID'],
                    'names'         => ['common' => 'Republic of Indonesia'],
                    'languages'     => [['bcp47' => 'id']],
                    'flag'          => ['url_svg' => 'https://flagcdn.com/id.svg'],
                    'timezones'     => ['UTC+07:00'],
                    'currencies'    => [['code' => 'IDR', 'name' => 'Indonesian rupiah', 'symbol' => 'Rp']],
                    'number_format' => ['decimal_separator' => ',', 'thousands_separator' => '.'],
                ]],
                'meta' => ['more' => false],
            ]], 200),
        ]);
        $this->seed(CountrySeeder::class);
        Country::where('code', 'ID')->update(['name' => 'Indonesia (nama pendek)']);
        Currency::where('code', 'IDR')->update(['symbol' => 'IDR.']);

        $this->seed(CountrySeeder::class);

        $this->assertSame('Indonesia (nama pendek)', Country::where('code', 'ID')->value('name'));
        $this->assertSame('IDR.', Currency::where('code', 'IDR')->value('symbol'));
        $this->assertSame(1, Country::where('code', 'ID')->count());
    }

    public function test_unit_seeder_does_not_recreate_a_deleted_unit(): void {
        $this->seed(UnitSeeder::class);
        $unit = Unit::where('code', 'set')->firstOrFail();
        Unit::where('id', $unit->id)->update(['deleted_at' => now()]);
        $total = Unit::withTrashed()->count();

        $this->seed(UnitSeeder::class);

        $this->assertTrue(Unit::withTrashed()->findOrFail($unit->id)->trashed());
        $this->assertSame($total, Unit::withTrashed()->count());
    }

    public function test_quotation_section_template_seeder_does_not_recreate_a_deleted_template(): void {
        $this->seed(QuotationSectionTemplateSeeder::class);
        $template = QuotationSectionTemplate::query()->firstOrFail();
        $template->delete();
        $total = QuotationSectionTemplate::withTrashed()->count();

        $this->seed(QuotationSectionTemplateSeeder::class);

        $this->assertTrue(QuotationSectionTemplate::withTrashed()->findOrFail($template->id)->trashed());
        $this->assertSame($total, QuotationSectionTemplate::withTrashed()->count());
    }

    public function test_desk_seeder_does_not_recreate_a_deleted_system_desk(): void {
        (new DeskSeeder)->run();
        $desk = Desk::where('name', 'Helpdesk')->firstOrFail();
        $desk->delete();
        $total = Desk::withTrashed()->count();

        (new DeskSeeder)->run();

        $this->assertTrue(Desk::withTrashed()->findOrFail($desk->id)->trashed());
        $this->assertSame($total, Desk::withTrashed()->count());
    }

    public function test_desk_seeder_skips_new_menu_items_inside_a_deleted_folder(): void {
        (new DeskSeeder)->run();
        $folder = MenuItem::where('route_name', 'like', '_group.%')->firstOrFail();
        $child  = MenuItem::where('parent_id', $folder->id)->firstOrFail();
        $child->forceDelete();
        $folder->delete();

        (new DeskSeeder)->run();

        $this->assertSame(0, MenuItem::withTrashed()->where('route_name', $child->route_name)->count());
    }

    public function test_account_seeder_fills_missing_currency_later_without_overwriting_admin_values(): void {
        Account::initPermissions();
        // Tanpa mata uang IDR: seed tidak gagal pada FK, akun kas dibuat tanpa mata uang.
        $this->seed(AccountSeeder::class);
        $cash = Account::where('currency_code', null)->where('account_type', 'cash')->firstOrFail();
        $bank = Account::where('account_type', 'bank')->firstOrFail();
        $this->assertNull($bank->currency_code);

        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US dollar']);
        $bank->forceFill(['currency_code' => 'USD'])->saveQuietly();
        $this->seed(AccountSeeder::class);

        $this->assertSame('IDR', $cash->fresh()->currency_code);
        $this->assertSame('USD', $bank->fresh()->currency_code);
    }

    public function test_preference_seeder_does_not_create_a_second_main_branch_after_code_change_or_delete(): void {
        $this->seed(PreferenceSeeder::class);
        $main  = Branch::withoutGlobalScopes()->where('is_main_branch', true)->firstOrFail();
        $count = Branch::withoutGlobalScopes()->withTrashed()->count();

        $main->forceFill(['code' => 'KODE-BARU'])->saveQuietly();
        $this->seed(PreferenceSeeder::class);
        $this->assertSame($count, Branch::withoutGlobalScopes()->withTrashed()->count());

        $main->delete();
        $this->seed(PreferenceSeeder::class);
        $this->assertSame($count, Branch::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(1, Branch::withoutGlobalScopes()->withTrashed()->where('is_main_branch', true)->count());
    }

    public function test_preference_seeder_turns_the_tax_engine_on_only_for_a_new_install(): void {
        $this->seed(PreferenceSeeder::class);
        $this->assertTrue((bool) DB::table('finance_settings')->value('tax_engine_calc_enabled'));

        DB::table('finance_settings')->update(['tax_engine_calc_enabled' => false]);
        $this->seed(PreferenceSeeder::class);
        $this->assertFalse((bool) DB::table('finance_settings')->value('tax_engine_calc_enabled'));
    }

    public function test_quotation_print_template_seeder_renames_the_legacy_template_only_once(): void {
        $this->seed(QuotationPrintTemplateSeeder::class);
        $name   = Quotation::PRINT_TEMPLATE_BY_TYPE['spare_part'];
        $legacy = PrintTemplate::where('name', $name)->firstOrFail();
        $legacy->forceFill(['name' => QuotationPrintTemplateSeeder::LEGACY_NAME])->saveQuietly();

        $this->seed(QuotationPrintTemplateSeeder::class);

        $this->assertSame($name, $legacy->fresh()->name);
        $this->assertSame(0, PrintTemplate::where('name', QuotationPrintTemplateSeeder::LEGACY_NAME)->count());
        $total = PrintTemplate::withTrashed()->count();

        $this->seed(QuotationPrintTemplateSeeder::class);

        $this->assertSame($total, PrintTemplate::withTrashed()->count());
    }
}
