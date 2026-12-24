<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder {
    /**
     * Seed the application's database.
     */
    public function run(): void {
        $this->call(ErrorLensConfigurationSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(UnitSeeder::class);
        // Negara dan mata uang harus ada sebelum PreferenceSeeder, kalau tidak mata uang dasar kosong.
        $this->call(CountrySeeder::class);
        $this->call(PreferenceSeeder::class);
        $this->call(AdministratorSeeder::class);
        $this->call(ModuleSettingPermissionSeeder::class);
        $this->call(GlPostingStatusPermissionSeeder::class);
        $this->call(AccountSeeder::class);
        $this->call(TaxSeeder::class);
        $this->call(StandardTaxSeeder::class);
        $this->call(PaymentMethodSeeder::class);
        $this->call(PaymentTermTemplateSeeder::class);
        $this->call(FiscalYearSeeder::class);
        // Butuh akun dari AccountSeeder dan berlaku sejak awal tahun buku dari FiscalYearSeeder.
        $this->call(PostingProfileSeeder::class);
        $this->call(DeskSeeder::class);
        $this->call(QuotationSectionTemplateSeeder::class);
        $this->call(QuotationPrintTemplateSeeder::class);
        $this->call(StandardPrintTemplateSeeder::class);

        if (config('app.debug') && app()->isLocal()) {
            // $this->call(DataTableNonSubmitableSeeder::class);
            // $this->call(ExampleDataSeeder::class);
        }
    }
}
