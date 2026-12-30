<?php

namespace App\Providers;

use App\Enums\PostingDocumentType;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Asset\Accounting\AssetBranchSource;
use App\Services\Asset\Accounting\AssetValueAdjustmentPanelSource;
use App\Services\Core\EditorImages;
use App\Services\Core\HaveTransactionsSyncService;
use App\Services\Core\LabelledValidator;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Accounting\PaymentEntryPanelSource;
use App\Services\Finances\Accounting\PurchaseInvoicePanelSource;
use App\Services\Finances\Ledger\Branch\CompanyBranchCheck;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Ledger\Branch\DocumentBranchSource;
use App\Services\Finances\Ledger\Branch\NoBranchSource;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Posting\AccountPanel\PanelSourceRegistry;
use App\Services\Finances\Posting\PostedAccountRecorderRegistry;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\VerifiedSettlementReadiness;
use App\Services\Finances\Tax\TaxRuleResolver;
use App\Services\Inventory\Accounting\DeliveryNotePanelSource;
use App\Services\Inventory\Accounting\StockDocumentBranchSource;
use App\Services\Inventory\Accounting\StockEntryPanelSource;
use App\Services\Purchase\Accounting\PurchaseReceiptPanelSource;
use App\Services\Sales\Accounting\SalesInvoicePanelSource;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider {
    /**
     * Register any application services.
     */
    public function register(): void {
        $this->app->singleton(HaveTransactionsSyncService::class);
        // Scoped: the per-request memo in SettingsService (Requirement 3.1)
        // only works when every resolve within one request/job shares it.
        $this->app->scoped(SettingsService::class);
        $this->app->scoped(FinanceBranchAccess::class);
        // Scoped: cache (tax, tanggal) Tax Engine berlaku satu request/job (Finance Fase 3, Requirement 3.3).
        $this->app->scoped(TaxRuleResolver::class);
        // Syarat aktivasi sakelar jurnal pelunasan (Finance Fase 4, Requirement 12.2): rekonsiliasi sub-ledger, backfill,
        // riwayat campuran, dan retur; gagal-tertutup.
        $this->app->bind(SettlementReadiness::class, VerifiedSettlementReadiness::class);
        // Harus didaftarkan eksplisit: untuk parameter class opsional yang belum terdaftar, container memakai default
        // null, sehingga `PostingService` tidak menerima registry write-back (Finance Fase 2, Task 12.1).
        $this->app->singleton(PostedAccountRecorderRegistry::class);
        // Peta model dokumen => sumber panel "Akun pencatatan" (Task 12.4). Didaftarkan di sini, bukan di namespace
        // Posting, agar Posting tidak mengimpor model modul bisnis (P-8).
        $this->app->singleton(PanelSourceRegistry::class, function ($app) {
            $registry = new PanelSourceRegistry($app);
            $registry->register(SalesInvoice::class, PostingDocumentType::SalesInvoice, SalesInvoicePanelSource::class);
            $registry->register(PurchaseInvoice::class, PostingDocumentType::PurchaseInvoice, PurchaseInvoicePanelSource::class);
            $registry->register(PaymentEntry::class, PostingDocumentType::PaymentEntry, PaymentEntryPanelSource::class);
            $registry->register(StockEntry::class, PostingDocumentType::StockEntry, StockEntryPanelSource::class);
            $registry->register(AssetValueAdjustment::class, PostingDocumentType::AssetValueAdjustment, AssetValueAdjustmentPanelSource::class);
            $registry->register(DeliveryNote::class, PostingDocumentType::DeliveryNote, DeliveryNotePanelSource::class);
            $registry->register(PurchaseReceipt::class, PostingDocumentType::PurchaseReceipt, PurchaseReceiptPanelSource::class);

            return $registry;
        });
        // Penentu cabang jurnal otomatis (Finance G1b): satu registry dipakai posting baru dan backfill. Sumber domain
        // Inventory/Asset didaftarkan di sini, bukan diimpor lapisan Ledger. Scoped: cache dokumen berlaku satu request/job.
        $this->app->scoped(DocumentBranchReader::class);
        $this->app->scoped(CompanyBranchCheck::class);
        $this->app->scoped(SourceBranchRegistry::class, fn ($app) => new SourceBranchRegistry([
            $app->make(DocumentBranchSource::class),
            $app->make(StockDocumentBranchSource::class),
            $app->make(AssetBranchSource::class),
            $app->make(NoBranchSource::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void {
        Vite::prefetch(concurrency: 3);

        foreach (EditorImages::MODELS as $model) {
            Event::listen("eloquent.saved: {$model}", [EditorImages::class, 'saved']);
        }

        Validator::resolver(fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): LabelledValidator => new LabelledValidator($translator, $data, $rules, $messages, $attributes));

        // Pembatas sendiri untuk pemeriksaan pra-penutupan periode (Finance Fase 6, Task 5): kunci per pengguna dengan
        // awalan tersendiri, sehingga tidak berbagi hitungan dengan rute lain yang memakai `throttle:N,M` tanpa nama.
        RateLimiter::for('periodCloseRun', fn (Request $request): Limit => Limit::perMinute(20)->by('period-close-run:' . ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Pembatas sendiri untuk penutupan dan pembukaan kembali tahun buku (Finance Fase 6, Task 8.5), kunci per pengguna.
        RateLimiter::for('yearEndClosing', fn (Request $request): Limit => Limit::perMinute(10)->by('year-end-closing:' . ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Pembatas muat halaman Tutup Tahun (pratinjau menjumlahkan seluruh baris laba rugi tahun itu), kunci per pengguna.
        RateLimiter::for('yearEndClosingPreview', fn (Request $request): Limit => Limit::perMinute(30)->by('year-end-closing-preview:' . ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // $this->app->extend(EloquentModel::class, \App\Models\Model::class);

        \collect(\glob(base_path('/database/macros/*.php')))->each(function ($file) {
            require $file;
        });
    }
}
