<?php
use App\Enums\FormStatus;
use App\Http\Controllers\Asset\AssetCategoryController;
use App\Http\Controllers\Asset\AssetController;
use App\Http\Controllers\Asset\AssetLocationController;
use App\Http\Controllers\Asset\AssetMaintenanceController;
use App\Http\Controllers\Asset\AssetMaintenanceTeamController;
use App\Http\Controllers\Asset\AssetMovementController;
use App\Http\Controllers\Asset\AssetServiceController;
use App\Http\Controllers\Asset\AssetValueAdjustmentController;
use App\Http\Controllers\Core\ApprovalInstanceController;
use App\Http\Controllers\Core\ApprovalSchemeController;
use App\Http\Controllers\Core\BranchController;
use App\Http\Controllers\Core\ChangelogController;
use App\Http\Controllers\Core\ChartController;
use App\Http\Controllers\Core\CommandSearchController;
use App\Http\Controllers\Core\CompanyController;
use App\Http\Controllers\Core\CompanyLogoController;
use App\Http\Controllers\Core\CountryController;
use App\Http\Controllers\Core\CurrencyController;
use App\Http\Controllers\Core\DashboardController;
use App\Http\Controllers\Core\DefaultsResolveController;
use App\Http\Controllers\Core\DeskController;
use App\Http\Controllers\Core\EmailTemplateController;
use App\Http\Controllers\Core\FileController;
use App\Http\Controllers\Core\FilterTemplateController;
use App\Http\Controllers\Core\FormatingSeriesController;
use App\Http\Controllers\Core\GlPostingStatusController;
use App\Http\Controllers\Core\HtmlSanitizeController;
use App\Http\Controllers\Core\LanguageController;
use App\Http\Controllers\Core\LogController;
use App\Http\Controllers\Core\ManualBookController;
use App\Http\Controllers\Core\ModuleDefaultRulesController;
use App\Http\Controllers\Core\NotificationController;
use App\Http\Controllers\Core\NumberCardController;
use App\Http\Controllers\Core\PrintTemplateController;
use App\Http\Controllers\Core\SavedFilterController;
use App\Http\Controllers\Core\TagController;
use App\Http\Controllers\Core\TodoController;
use App\Http\Controllers\CRM\LeadController;
use App\Http\Controllers\CRM\OpportunityController;
use App\Http\Controllers\CRM\QuotationController;
use App\Http\Controllers\Finances\AccountController;
use App\Http\Controllers\Finances\ExchangeRateController;
use App\Http\Controllers\Finances\ExchangeRateLookupController;
use App\Http\Controllers\Finances\FiscalPeriodController;
use App\Http\Controllers\Finances\FxRevaluationController;
use App\Http\Controllers\Finances\GeneralLedgerController;
use App\Http\Controllers\Finances\JournalController;
use App\Http\Controllers\Finances\JournalVoucherController;
use App\Http\Controllers\Finances\PaymentAllocationController;
use App\Http\Controllers\Finances\PaymentEntryController;
use App\Http\Controllers\Finances\PaymentMethodController;
use App\Http\Controllers\Finances\PaymentTermTemplateController;
use App\Http\Controllers\Finances\PeriodCloseController;
use App\Http\Controllers\Finances\PostingParityLogController;
use App\Http\Controllers\Finances\PostingProfileController;
use App\Http\Controllers\Finances\PurchaseInvoiceController;
use App\Http\Controllers\Finances\SalesInvoiceController;
use App\Http\Controllers\Finances\TaxesController;
use App\Http\Controllers\Finances\TaxRuleVersionController;
use App\Http\Controllers\Finances\YearEndClosingController;
use App\Http\Controllers\Helpdesk\TicketController;
use App\Http\Controllers\Inventory\AttributeController;
use App\Http\Controllers\Inventory\CategoryController;
use App\Http\Controllers\Inventory\DeliveryNoteController;
use App\Http\Controllers\Inventory\ItemAlternativeController;
use App\Http\Controllers\Inventory\ItemController;
use App\Http\Controllers\Inventory\ItemVariantController;
use App\Http\Controllers\Inventory\StockEntryController;
use App\Http\Controllers\Inventory\StockLedgerController;
use App\Http\Controllers\Inventory\UnitController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\ModelController;
use App\Http\Controllers\Purchase\ItemRequestController;
use App\Http\Controllers\Purchase\PurchaseOrderController;
use App\Http\Controllers\Purchase\PurchaseOrderFromRequestsController;
use App\Http\Controllers\Purchase\PurchaseReceiptController;
use App\Http\Controllers\Purchase\PurchaseRequestController;
use App\Http\Controllers\Purchase\SupplierController;
use App\Http\Controllers\Report\AgingReportController;
use App\Http\Controllers\Report\BalanceSheetReportController;
use App\Http\Controllers\Report\CashFlowReportController;
use App\Http\Controllers\Report\GeneralLedgerDetailReportController;
use App\Http\Controllers\Report\IncomeStatementReportController;
use App\Http\Controllers\Report\PartyStatementReportController;
use App\Http\Controllers\Report\PurchaseInvoiceReportController;
use App\Http\Controllers\Report\PurchaseReportController;
use App\Http\Controllers\Report\ReportExportController;
use App\Http\Controllers\Report\ReportIssueController;
use App\Http\Controllers\Report\ReportRecountController;
use App\Http\Controllers\Report\SalesInvoiceReportController;
use App\Http\Controllers\Report\SalesReportController;
use App\Http\Controllers\Report\SparepartUsageReportController;
use App\Http\Controllers\Report\StockBalanceReportController;
use App\Http\Controllers\Report\StockMutationReportController;
use App\Http\Controllers\Report\TaxSummaryReportController;
use App\Http\Controllers\Report\TeamActivityReportController;
use App\Http\Controllers\Report\TrialBalanceReportController;
use App\Http\Controllers\Report\WorkOrderMonitoringReportController;
use App\Http\Controllers\Sales\CustomerController;
use App\Http\Controllers\Sales\InternalOrderController;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Controllers\Service\WorkOrderController;
use App\Http\Controllers\User\RoleController;
use App\Http\Controllers\User\UserController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::macro('resourceDetail', function ($name, $controller, bool $isSubmmitable = false, $nestedShow = null) {
    $uri = Str::plural($name);
    Route::prefix("/{$uri}")->controller($controller)->group(function () use ($uri, $name, $nestedShow, $isSubmmitable) {
        Route::get('/', 'index')->name("$uri.index");
        Route::post('/', 'store')->name("$uri.store");
        Route::delete('/', 'destroyMany')->name("$uri.destroyMany");
        Route::get('/create/{ref?}', 'create')->name("$uri.create")->where('ref', '.*');

        if ($isSubmmitable) {
            Route::put("/{{$name}}/submit", 'submit')->name("$uri.submit");
            Route::put("/{{$name}}/cancel", 'cancel')->name("$uri.cancel");
            Route::put("/{{$name}}/amend", 'amend')->name("$uri.amend");
            Route::put("/{{$name}}/{level?}", 'update')->name("$uri.update");
            Route::post('/create-print-template', 'createPrintTemplate')->name("$uri.createPrintTemplate");
            Route::get("/{{$name}}/print/{printTemplate?}", 'print')->name("$uri.print");
            Route::post("/{{$name}}/print/{printTemplate}/pdf", 'printPdf')->name("$uri.print.pdf");
            Route::get("/{{$name}}/email/{emailTemplate?}", 'emailPreview')->name("$uri.email.preview");
            Route::post("/{{$name}}/email", 'sendEmail')->name("$uri.email.send");
        } else {
            Route::put("/{{$name}}", action: 'update')->name("$uri.update");
        }

        if ($nestedShow) {
            Route::prefix("/{{$name}}")->group($nestedShow)->name("$uri.show");
        }
        Route::get("/{{$name}}", 'show')->name("$uri.show");
        Route::delete("/{{$name}}", 'destroy')->name("$uri.destroy");

        Route::post("/{{$name}}/comment", 'addComment')->name("$uri.addComment");
        Route::put("/{{$name}}/comment/{id}", 'editComment')->name("$uri.editComment");
        Route::delete("/{{$name}}/comment/{id}", 'removeComment')->name("$uri.removeComment");

        Route::post("/{{$name}}/tag", 'addTag')->name("$uri.addTag");
        Route::delete("/{{$name}}/tag/{id}", 'removeTag')->name("$uri.removeTag");

        Route::post("/{{$name}}/file", 'addFile')->name("$uri.addFile");
        Route::delete("/{{$name}}/file/{id}", 'removeFile')->name("$uri.removeFile");

        Route::post("/{{$name}}/assignee", 'addAssignee')->name("$uri.addAssignee");
        Route::delete("/{{$name}}/assignee/{id}", 'removeAssignee')->name("$uri.removeAssignee");
    });
});

Route::get('/', function () {
    return redirect()->route('dashboard');
});

// Languages
Route::controller(LanguageController::class)->group(function () {
    Route::get('/lang', 'index')->name('lang.index');
    Route::post('/lang', action: 'set')->name('lang.set');
});

// Route for Preview Image
Route::get('/company-logo', CompanyLogoController::class)->name('company-logo');

Route::get('/files/{file}/preview', [FileController::class, 'preview'])->name('files.preview');
// Get Data from Model Direct
Route::post('/model', ModelController::class)
    ->middleware(middleware: ['auth', 'branch.active'])
    ->name('model');
Route::post('/model/datatable', [ModelController::class, 'datatable'])
    ->middleware(middleware: ['auth', 'branch.active'])
    ->name('model.datatable');
Route::post('/model/select-data', [ModelController::class, 'selectData'])
    ->middleware(middleware: ['auth', 'branch.active'])
    ->name('model.selectData');
Route::get('/model/{model}', [ModelController::class, 'columns'])
    ->where('model', '.*')
    ->middleware(middleware: ['auth', 'branch.active'])
    ->name('model.columns');
// Saved filters (FilterTable transport via ?fid=)
Route::middleware(['auth'])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->group(function () {
        Route::get('/saved-filters', [SavedFilterController::class, 'index'])->name('saved-filters.index');
        Route::get('/saved-filters/{savedFilter}', [SavedFilterController::class, 'show'])->name('saved-filters.show');
        Route::post('/saved-filters', [SavedFilterController::class, 'store'])->name('saved-filters.store');
        Route::patch('/saved-filters/{savedFilter}', [SavedFilterController::class, 'update'])->name('saved-filters.update');
        Route::delete('/saved-filters/{savedFilter}', [SavedFilterController::class, 'destroy'])->name('saved-filters.destroy');
    });
Route::post('/api/html/sanitize', HtmlSanitizeController::class)
    ->middleware(middleware: ['auth'])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->name('api.html.sanitize');
Route::get('/commands/search', [CommandSearchController::class, 'index'])
    ->middleware(middleware: ['auth', 'branch.active'])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->name('commands.search');
Route::post('/commands/recent', [CommandSearchController::class, 'track'])
    ->middleware(middleware: ['auth', 'branch.active'])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->name('commands.recent.track');
Route::delete('/commands/recent', [CommandSearchController::class, 'remove'])
    ->middleware(middleware: ['auth', 'branch.active'])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->name('commands.recent.remove');

Route::middleware(['auth', 'lang', 'onboarded', 'app', 'desk'])->group(function () {
    if (config('app.debug')) {
        Route::get('/test/link-model', function () {
            return Inertia::render('Test/LinkModelTest');
        });

        Route::get('/status', function () {
            return Inertia::render('Status', [
                'canLogin'       => Route::has('login'),
                'laravelVersion' => Application::VERSION,
                'phpVersion'     => PHP_VERSION,
                'statuses'       => collect(FormStatus::cases())
                    ->map(fn (FormStatus $status) => [
                        'name'  => $status->name,
                        'value' => $status->value,
                        'label' => $status->label(),
                    ])
                    ->values(),
            ]);
        });
    }
    Route::get('/logs', [LogController::class, 'index'])->name('logs.index');
    Route::get('/logs/{log}', [LogController::class, 'show'])->name('logs.show');
    // GL Posting Status Monitoring
    Route::get('/gl-posting-statuses', [GlPostingStatusController::class, 'index'])->name('gl-posting-statuses.index');
    Route::post('/gl-posting-statuses/{glPostingStatus}/retry', [GlPostingStatusController::class, 'retry'])->name('gl-posting-statuses.retry');
    // Branch Switcher
    Route::put('/switch_branch/{id}', [BranchController::class, 'switch'])->name('branch.switch');
    // Desk
    Route::resourceDetail('desk', DeskController::class);
    Route::post('/desk/switch', [DeskController::class, 'switch'])->name('desk.switch');
    Route::post('/desk/{desk}/default', [DeskController::class, 'setDefault'])->name('desk.setDefault');
    Route::post('/desk/reorder', [DeskController::class, 'reorder'])->name('desk.reorder');
    // desk-dashboard-builder: route "dashboard" (name existing, dipakai luas
    // — Welcome.jsx, SetupUserController, DeskController::switch()) sekarang
    // MERUPAKAN Desk Home (1 Desk = 1 Dashboard via resolveDashboard()),
    // menggantikan total mekanisme lama union-banyak-dashboard-per-user
    // (user_dashboards, storeUserDashboard, reorderWidgets — dihapus).
    Route::get('dashboard-view', [DeskController::class, 'home'])->name('dashboard');
    Route::post('dashboard-view/widgets', [DeskController::class, 'updateDashboardWidgets'])->name('dashboard.widgets.update');
    Route::post('number-cards/{numberCard}/value', [NumberCardController::class, 'getValue'])->name('numberCards.getValue');
    Route::post('charts/{chart}/data', [ChartController::class, 'getData'])->name('charts.getData');
    // desk-dashboard-builder: block quick_list — query generik N-dokumen-terbaru (Requirement 2.7)
    // Feedback user: model class di BODY (bukan URL segment) — POST body adalah
    // tempat semestinya utk data request, tanpa perlu whitelist regex `.*` utk
    // menampung backslash namespace PHP.
    Route::post('dashboard/quick-list', [DashboardController::class, 'quickList'])
        ->name('dashboard.quickList');
    // Settings
    Route::prefix('/settings')->group(function () {
        // Company
        Route::controller(CompanyController::class)->group(function () {
            Route::get('company', 'index')->name('companies.index');
            Route::put('company', 'update')->name('companies.update');
            Route::post('company/image', 'image')->name('companies.image');
            Route::delete('company/image', 'removeImage')->name('companies.removeImage');
        });
        foreach (config('settings.pages', []) as $key => $page) {
            $controller = $page['controller'];
            Route::get("modules/{$key}", [$controller, 'show'])->defaults('moduleKey', $key)->name("moduleSettings.{$key}.show");
            Route::put("modules/{$key}", [$controller, 'update'])->defaults('moduleKey', $key)->name("moduleSettings.{$key}.update");
        }
        Route::put('modules/{moduleKey}/default-rules', [ModuleDefaultRulesController::class, 'update'])
            ->whereIn('moduleKey', ['purchase', 'sales'])
            ->name('moduleSettings.defaultRules.update');
        // Fiscal Periods (Finance Fase 1)
        Route::controller(FiscalPeriodController::class)->prefix('fiscalPeriods')->name('fiscalPeriods.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/generate', 'generate')->name('generate');
            Route::put('/enforcement', 'updateEnforcement')->name('enforcement');
            Route::put('/taxLock', 'updateTaxLock')->name('taxLock');
            Route::put('/{fiscalPeriod}/close', 'close')->name('close');
            Route::put('/{fiscalPeriod}/open', 'open')->name('open');
            Route::get('/{fiscalPeriod}', 'show')->name('show');
        });
        // Tutup Periode (Finance Fase 6, Task 5): pemeriksaan pra-penutupan, soft/hard close, buka kembali, override warning
        Route::controller(PeriodCloseController::class)->prefix('periodClose')->name('periodClose.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/{fiscalPeriod}/checks', 'runChecks')->middleware('throttle:periodCloseRun')->name('runChecks');
            Route::put('/{fiscalPeriod}/softClose', 'softClose')->name('softClose');
            Route::put('/{fiscalPeriod}/hardClose', 'hardClose')->name('hardClose');
            Route::put('/{fiscalPeriod}/reopen', 'reopen')->name('reopen');
            Route::post('/{fiscalPeriod}/override', 'overrideWarning')->name('override');
        });
        // Posting Profile dan Parity Log (Finance Fase 2, Requirement 8)
        Route::controller(PostingProfileController::class)->prefix('postingProfiles')->name('postingProfiles.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/new', 'form')->name('form');
            Route::post('/', 'save')->name('save');
            Route::get('/{postingProfile}', 'show')->name('show');
            Route::put('/{postingProfile}', 'update')->name('update');
            Route::delete('/{postingProfile}', 'discard')->name('discard');
            Route::post('/{postingProfile}/versions', 'newVersion')->name('newVersion');
            Route::put('/{postingProfile}/activate', 'activate')->name('activate');
            Route::put('/{postingProfile}/retire', 'retire')->name('retire');
        });
        Route::controller(PostingParityLogController::class)->prefix('postingParityLogs')->name('postingParityLogs.')->group(function () {
            Route::get('/', 'index')->name('index');
        });
        // Branches
        Route::resourceDetail('branch', BranchController::class);
        // Countries & Currencies
        Route::resourceDetail('country', CountryController::class);
        Route::resourceDetail('currency', CurrencyController::class);
        Route::resourceDetail('formatingSeries', FormatingSeriesController::class);
        Route::resourceDetail('approvalScheme', ApprovalSchemeController::class);

        Route::resourceDetail('printTemplate', PrintTemplateController::class);
        Route::get('/printTemplates/{printTemplate}/editor', [PrintTemplateController::class, 'editor'])->name('printTemplates.editor');
        Route::post('/printTemplates/{printTemplate}/preview', [PrintTemplateController::class, 'preview'])->name('printTemplates.preview');
        Route::post('/printTemplates/{printTemplate}/generate-example-data', [PrintTemplateController::class, 'generateExampleData'])->name('printTemplates.generate-example-data');

        Route::get('/emailTemplates/fields', [EmailTemplateController::class, 'fields'])->name('emailTemplates.fields');
        Route::resourceDetail('emailTemplate', EmailTemplateController::class);
        Route::post('/emailTemplates/{emailTemplate}/test-send', [EmailTemplateController::class, 'testSend'])->name('emailTemplates.testSend');

        Route::resourceDetail('filterTemplate', FilterTemplateController::class);
        Route::post('/filterTemplates/{filterTemplate}/setDefault', [FilterTemplateController::class, 'setDefault'])->name('filterTemplates.setDefault');
        Route::post('/filterTemplates/preview', [FilterTemplateController::class, 'preview'])->name('filterTemplates.preview');

        Route::resourceDetail('numberCard', NumberCardController::class);
        Route::resourceDetail('chart', ChartController::class);
    });
    Route::post('/defaults/resolve', DefaultsResolveController::class)->name('defaults.resolve');
    // Tags
    Route::resourceDetail('tag', TagController::class);
    // Files
    Route::resourceDetail('file', FileController::class);
    // ToDo
    Route::resourceDetail('todo', TodoController::class);
    // Users
    Route::get('/users/{user}/connect/{driver}/redirect', [UserController::class, 'connectToProvider'])->name('users.connect-provider');
    Route::post('/users/{user}/resend-invitation', [UserController::class, 'resendInvitation'])
        ->middleware('throttle:6,1')
        ->name('users.resendInvitation');
    Route::put('/users/{user}/active', [UserController::class, 'setActive'])->name('users.setActive');
    Route::post('/users/{user}/image', [UserController::class, 'image'])->name('users.image');
    Route::delete('/users/{user}/image', [UserController::class, 'removeImage'])->name('users.removeImage');
    // Tanda tangan: mutasi dikunci ke pemilik akun (lihat
    // UserController::exceptPermission), penyajian berkasnya lewat route
    // terautentikasi sendiri karena berkasnya tidak pernah publik.
    Route::post('/users/{user}/signature', [UserController::class, 'signature'])->name('users.signature');
    Route::delete('/users/{user}/signature', [UserController::class, 'removeSignature'])->name('users.removeSignature');
    Route::get('/users/{user}/signature', [UserController::class, 'showSignature'])->name('users.showSignature');
    Route::resourceDetail('user', UserController::class);
    // Roles
    Route::get('/roles/permissions', [RoleController::class, 'permissions'])->name('roles.permissions');
    Route::resourceDetail('role', RoleController::class);
    // Approval Instance
    Route::get('approvals', [ApprovalInstanceController::class, 'index'])->name('approvalInstances.index');
    Route::get('approvals/{approvalInstance}', [ApprovalInstanceController::class, 'show'])->name('approvalInstances.show');
    Route::post('approvals/{approvalInstanceStep}/decision', [ApprovalInstanceController::class, 'decision'])->name('approvalInstances.decision');
    // Notifications — JSON API murni (dipanggil dari Popover, bukan navigasi
    // halaman), tidak butuh Inertia sharing sama sekali. withoutMiddleware
    // menghindari resolveSharedUserRoleIds() dkk yang tidak relevan di sini.
    Route::withoutMiddleware([HandleInertiaRequests::class])->group(function () {
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.readAll');
    });

    // / Inventories Group
    // Warehouse
    Route::resourceDetail('warehouse', WarehouseController::class);
    // Units
    Route::get('/units/groups/{search?}', [UnitController::class, 'getGroups'])->name('units.groups');
    Route::resourceDetail('unit', UnitController::class);
    // Categories
    Route::resourceDetail('category', CategoryController::class);
    // Items
    Route::post('/items/{item}/image', [ItemController::class, 'image'])->name('items.image');
    Route::delete('/items/{item}/image', [ItemController::class, 'removeImage'])->name('items.removeImage');
    Route::resourceDetail('item', ItemController::class);
    Route::post('itemVariants/info', [ItemVariantController::class, 'info'])->name('itemVariants.info');
    Route::post('/itemVariants/{itemVariant}/image', [ItemVariantController::class, 'image'])->name('itemVariants.image');
    Route::delete('/itemVariants/{itemVariant}/image', [ItemVariantController::class, 'removeImage'])->name('itemVariants.removeImage');
    Route::resourceDetail('itemVariant', ItemVariantController::class);
    // ItemAlternatives
    Route::resourceDetail('itemAlternative', ItemAlternativeController::class);
    // Attributes
    Route::resourceDetail('attribute', AttributeController::class);
    // Stock Entries
    Route::resourceDetail('stockEntry', StockEntryController::class, isSubmmitable: true);
    // Delivery Notes
    Route::get('deliveryNotes/redeliverable/{salesOrder}', [DeliveryNoteController::class, 'redeliverable'])->name('deliveryNotes.redeliverable');
    Route::resourceDetail('deliveryNote', DeliveryNoteController::class, isSubmmitable: true);
    // Stock Ledgers
    Route::resourceDetail('stockLedger', StockLedgerController::class);
    // / Inventories Group End

    // / Asset Group
    // Asset Categories
    Route::resourceDetail('assetCategory', AssetCategoryController::class);
    // Asset Locations
    Route::resourceDetail('assetLocation', AssetLocationController::class);
    // Assets
    Route::put('/assets/{asset}/completeData', [AssetController::class, 'completeData'])->name('assets.completeData');
    // Dibatasi supaya tidak menelan `comment`, `tag`, `file`, `assignee`, dan `email` dari `resourceDetail` (QA W5D-7).
    Route::post('/assets/{asset}/{action}', [AssetController::class, 'action'])
        ->whereIn('action', ['scrap', 'setInMaintenance', 'setOutOfOrder', 'reactivate', 'sell'])
        ->name('assets.action');
    Route::resourceDetail('asset', AssetController::class, isSubmmitable: true);
    // Asset Value Adjustments
    Route::resourceDetail('assetValueAdjustment', AssetValueAdjustmentController::class, isSubmmitable: true);
    // Asset Movements
    Route::resourceDetail('assetMovement', AssetMovementController::class, isSubmmitable: true);
    // Asset Maintenance Teams
    Route::resourceDetail('assetMaintenanceTeam', AssetMaintenanceTeamController::class);
    // Asset Maintenance
    Route::get('/assetMaintenanceTasks/{task}', [AssetMaintenanceController::class, 'showTask'])->name('assetMaintenanceTasks.show');
    Route::post('/assetMaintenances/{assetMaintenance}/tasks', [AssetMaintenanceController::class, 'storeTask'])->name('assetMaintenances.tasks.store');
    Route::put('/assetMaintenances/tasks/{task}', [AssetMaintenanceController::class, 'updateTask'])->name('assetMaintenances.tasks.update');
    Route::delete('/assetMaintenances/tasks/{task}', [AssetMaintenanceController::class, 'destroyTask'])->name('assetMaintenances.tasks.destroy');
    Route::resourceDetail('assetMaintenance', AssetMaintenanceController::class);
    // Asset Services
    Route::post('/assetServices/{assetService}/complete', [AssetServiceController::class, 'complete'])->name('assetServices.complete');
    Route::post('/assetServices/{assetService}/billToRenter', [AssetServiceController::class, 'billToRenter'])->name('assetServices.billToRenter');
    Route::post('/assetServices/{assetService}/activities', [AssetServiceController::class, 'storeActivity'])->name('assetServices.activities.store');
    Route::put('/assetServices/activities/{activity}', [AssetServiceController::class, 'updateActivity'])->name('assetServices.activities.update');
    Route::post('/assetServices/activities/{activity}/file', [AssetServiceController::class, 'addActivityFile'])->name('assetServices.activities.addFile');
    Route::delete('/assetServices/activities/{activity}/file/{file}', [AssetServiceController::class, 'removeActivityFile'])->name('assetServices.activities.removeFile');
    Route::post('/assetServices/{assetService}/startWork', [AssetServiceController::class, 'startWork'])->name('assetServices.startWork');
    Route::get('/assetServices/{assetService}/stockAvailability', [AssetServiceController::class, 'stockAvailability'])->name('assetServices.stockAvailability');
    Route::resourceDetail('assetService', AssetServiceController::class, isSubmmitable: true);
    // / Asset Group End

    // / Purchase Group
    // Supplier
    Route::resourceDetail('supplier', SupplierController::class);
    // Item Request
    Route::get('itemRequests', [ItemRequestController::class, 'index'])->name('itemRequests.index');
    Route::post('itemRequests/stage-batch', [ItemRequestController::class, 'stageBatch'])->name('itemRequests.stageBatch');
    // Purchase Request
    Route::resourceDetail('purchaseRequest', PurchaseRequestController::class, isSubmmitable: true);
    // Purchase Order
    Route::post('purchaseOrders/from-requests/stage', [PurchaseOrderFromRequestsController::class, 'stage'])->name('purchaseOrders.fromRequests.stage');
    Route::post('purchaseOrders/from-requests', [PurchaseOrderFromRequestsController::class, 'store'])->name('purchaseOrders.fromRequests.store');
    Route::get('purchaseOrders/from-requests/result/{idempotencyKey}', [PurchaseOrderFromRequestsController::class, 'result'])->whereUuid('idempotencyKey')->name('purchaseOrders.fromRequests.result');
    Route::get('purchaseOrders/from-requests/{token}', [PurchaseOrderFromRequestsController::class, 'workspace'])->whereUlid('token')->name('purchaseOrders.fromRequests.show');
    Route::resourceDetail('purchaseOrder', PurchaseOrderController::class, isSubmmitable: true);
    Route::post('purchaseOrders/{purchaseOrder}/sync-items', [PurchaseOrderController::class, 'syncItems'])->name('purchaseOrders.syncItems');
    Route::post('purchaseOrders/{purchaseOrder}/mark-done', [PurchaseOrderController::class, 'markDone'])->name('purchaseOrders.markDone');
    Route::post('purchaseOrders/{purchaseOrder}/reopen', [PurchaseOrderController::class, 'reopen'])->name('purchaseOrders.reopen');
    // Purchase Receipt
    Route::resourceDetail('purchaseReceipt', PurchaseReceiptController::class, isSubmmitable: true);
    // / Purchase Group End

    // Customer
    Route::resourceDetail('customer', CustomerController::class);

    // / CRM Group
    Route::resourceDetail('lead', LeadController::class);
    Route::put('/leads/{lead}/convert', [LeadController::class, 'convert'])->name('leads.convert');
    Route::resourceDetail('opportunity', OpportunityController::class);
    Route::resourceDetail('quotation', QuotationController::class, isSubmmitable: true);
    Route::post('/quotation-section-templates', [QuotationController::class, 'storeSectionTemplate'])->name('quotation-section-templates.store');
    // / CRM Group End

    // / Service Group
    // Work Order
    Route::resourceDetail('workOrder', WorkOrderController::class, isSubmmitable: true);
    // / Service Group End

    // / Helpdesk Group
    // Ticket
    Route::resourceDetail('ticket', TicketController::class);
    Route::put('/tickets/{ticket}/markDone', [TicketController::class, 'markDone'])->name('tickets.markDone');
    Route::put('/tickets/{ticket}/updateTicket', [TicketController::class, 'updateTicket'])->name('tickets.updateTicket');

    // / Report Group
    // Laporan masalah dari banner ketidakcocokan KPI (bukan Ticket di menu Helpdesk)
    Route::prefix('/reports')->group(function () {
        Route::post('/issues', [ReportIssueController::class, 'store'])->middleware('throttle:10,1')->name('reports.issues.store');
        Route::get('/stock-balance', [StockBalanceReportController::class, 'index'])->name('reports.stockBalance');
        Route::get('/stock-mutation', [StockMutationReportController::class, 'index'])->name('reports.stockMutation');
        Route::get('/sales', [SalesReportController::class, 'index'])->name('reports.sales');
        Route::get('/purchase', [PurchaseReportController::class, 'index'])->name('reports.purchase');
        Route::get('/sales-invoice', [SalesInvoiceReportController::class, 'index'])->name('reports.salesInvoice');
        Route::get('/purchase-invoice', [PurchaseInvoiceReportController::class, 'index'])->name('reports.purchaseInvoice');
        Route::get('/work-order', [WorkOrderMonitoringReportController::class, 'index'])->name('reports.workOrder');
        Route::get('/sparepart-usage', [SparepartUsageReportController::class, 'index'])->name('reports.sparepartUsage');
        Route::get('/team-activity', [TeamActivityReportController::class, 'index'])->name('reports.teamActivity');
        Route::get('/trial-balance', [TrialBalanceReportController::class, 'index'])->name('reports.trialBalance');
        Route::get('/general-ledger', [GeneralLedgerDetailReportController::class, 'index'])->name('reports.generalLedger');
        Route::get('/income-statement', [IncomeStatementReportController::class, 'index'])->name('reports.incomeStatement');
        Route::get('/balance-sheet', [BalanceSheetReportController::class, 'index'])->name('reports.balanceSheet');
        Route::get('/cash-flow', [CashFlowReportController::class, 'index'])->name('reports.cashFlow');
        Route::get('/receivable-aging', [AgingReportController::class, 'receivable'])->name('reports.receivableAging');
        Route::get('/payable-aging', [AgingReportController::class, 'payable'])->name('reports.payableAging');
        Route::get('/customer-statement', [PartyStatementReportController::class, 'customer'])->name('reports.customerStatement');
        Route::get('/supplier-statement', [PartyStatementReportController::class, 'supplier'])->name('reports.supplierStatement');
        // Pencarian pihak pada filter buku besar pihak (Finance Fase 5, Task 14, U-5-37): JSON, bukan halaman Inertia.
        Route::get('/customer-statement/parties', [PartyStatementReportController::class, 'customerParties'])->middleware('throttle:120,1')->name('reports.customerStatement.parties');
        Route::get('/supplier-statement/parties', [PartyStatementReportController::class, 'supplierParties'])->middleware('throttle:120,1')->name('reports.supplierStatement.parties');
        Route::get('/tax-summary', [TaxSummaryReportController::class, 'index'])->name('reports.taxSummary');
        Route::get('/export/{report}/{format}', [ReportExportController::class, 'export'])->name('reports.export')->whereIn('format', ['pdf', 'csv']);
        Route::get('/recount/{report}', [ReportRecountController::class, 'recount'])->name('reports.recount');
    });
    // Changelog
    Route::get('/changelogs', [ChangelogController::class, 'index'])->name('changelogs.index');
    // / Helpdesk Group End

    // / Manual Book Group
    Route::get('/manual-book', [ManualBookController::class, 'index'])->name('manualBook.index');
    Route::get('/manual-book/{section}', [ManualBookController::class, 'show'])->name('manualBook.show');
    // / Manual Book Group End

    // / Sales Groups
    // Sales Orders
    Route::resourceDetail('salesOrder', SalesOrderController::class, isSubmmitable: true);
    Route::post('salesOrders/{salesOrder}/sync-items', [SalesOrderController::class, 'syncItems'])->name('salesOrders.syncItems');
    Route::post('salesOrders/{salesOrder}/mark-done', [SalesOrderController::class, 'markDone'])->name('salesOrders.markDone');
    Route::post('salesOrders/{salesOrder}/reopen', [SalesOrderController::class, 'reopen'])->name('salesOrders.reopen');
    // Internal Orders
    Route::resourceDetail('internalOrder', InternalOrderController::class, isSubmmitable: true);
    // / Sales Groups End

    // / Finances
    // Accounts
    Route::resourceDetail('account', AccountController::class);
    // Kategori arus kas saja (Finance Fase 5, Task 6.1): tetap dapat diubah saat akun sudah punya transaksi. Izin write.
    Route::put('/accounts/{account}/cash-flow-category', [AccountController::class, 'updateCashFlowCategory'])->name('accounts.cashFlowCategory');
    // General Ledgers
    Route::resourceDetail('generalLedger', GeneralLedgerController::class);
    // Journals (Finance Fase 1; jurnal hanya dibuat oleh JournalService, aksi tulis hanya Balik)
    Route::controller(JournalController::class)->prefix('journals')->name('journals.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{journal}', 'show')->name('show');
        Route::post('/{journal}/reverse', 'reverse')->name('reverse');
    });
    Route::get('exchangeRates/lookup', ExchangeRateLookupController::class)->name('exchangeRates.lookup');
    // Kurs (Finance Fase 4, Requirement 1.5): daftar, tambah/koreksi manual, dan impor CSV; hapus hanya kurs yang belum dirujuk. Izin: select, write, import, delete.
    Route::controller(ExchangeRateController::class)->prefix('exchangeRates')->name('exchangeRates.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'save')->name('save');
        Route::post('/import', 'import')->name('import');
        Route::put('/{exchangeRate}', 'correct')->name('correct');
        Route::delete('/{exchangeRate}', 'remove')->name('remove');
    });
    // Revaluasi Kurs (Finance Fase 6, Task 6.6): pratinjau, posting, riwayat, dan pembalikan manual revaluasi unrealized FX. Izin: select, read, post.
    Route::controller(FxRevaluationController::class)->prefix('fxRevaluations')->name('fxRevaluations.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/periods/{fiscalPeriod}', 'postRevaluation')->name('post');
        Route::post('/{fxRevaluation}/reverse', 'reverse')->name('reverse');
    });
    // Tutup Tahun (Finance Fase 6, Task 8.5): pratinjau, penutupan, dan pembukaan kembali tahun buku. Izin: select, read, close, reopen.
    Route::controller(YearEndClosingController::class)->prefix('yearEndClosings')->name('yearEndClosings.')->group(function () {
        Route::get('/', 'index')->middleware('throttle:yearEndClosingPreview')->name('index');
        Route::post('/{fiscalYear}/close', 'close')->middleware('throttle:yearEndClosing')->name('close');
        Route::post('/{fiscalYear}/reopen', 'reopen')->middleware('throttle:yearEndClosing')->name('reopen');
    });
    // Payment Methods
    Route::resourceDetail('paymentMethod', PaymentMethodController::class);
    // Payment Term Template
    Route::resourceDetail('paymentTermTemplate', PaymentTermTemplateController::class);
    // Journal Voucher: jurnal manual dengan approval (Finance Fase 1, Task 11); diposting JournalService saat disetujui
    Route::resourceDetail('journalVoucher', JournalVoucherController::class, isSubmmitable: true);
    // Payment Entries
    Route::resourceDetail('paymentEntry', PaymentEntryController::class, isSubmmitable: true);
    // Alokasi pembayaran (Finance Fase 4, Requirement 11; Task 10). Izin PaymentAllocation select/read ditambah izin
    // dokumen pemiliknya dan batas cabang, diperiksa controller.
    Route::controller(PaymentAllocationController::class)->prefix('paymentAllocations')->name('paymentAllocations.')->group(function () {
        Route::get('/open-documents', 'openDocuments')->name('openDocuments');
        Route::get('/open-documents/{type}/{document}', 'openCreditTargets')->whereIn('type', ['salesInvoice', 'purchaseInvoice'])->name('openCreditTargets');
        Route::post('/preview', 'preview')->name('preview');
        Route::post('/advance/{paymentEntry}', 'applyAdvance')->name('applyAdvance');
        Route::post('/credit/{type}/{document}', 'allocateCredit')->whereIn('type', ['salesInvoice', 'purchaseInvoice'])->name('allocateCredit');
        Route::post('/{paymentAllocation}/reverse', 'reverse')->name('reverse');
    });
    // Purchase Invoices
    Route::resourceDetail('purchaseInvoice', PurchaseInvoiceController::class, isSubmmitable: true);
    // Faktur Pajak Masukan: dicatat dari dokumen pemasok (spek finance-tax-invoice-issue). POST: `PUT /{purchaseInvoice}/{level?}` milik
    // `update` akan menangkap PUT lain.
    Route::post('/purchaseInvoices/{purchaseInvoice}/tax-invoice', [PurchaseInvoiceController::class, 'recordTaxInvoice'])->name('purchaseInvoices.taxInvoice.record');
    // Sales Invoices
    Route::resourceDetail('salesInvoice', SalesInvoiceController::class, isSubmmitable: true);
    // Faktur Pajak Keluaran hasil Coretax: catat, tandai dibatalkan, dan catat pengganti (spek finance-tax-invoice-issue). Semua POST
    // dan berparameter `{salesInvoice}` (syarat penjaga cabang dan izin "hanya milik sendiri").
    Route::prefix('/salesInvoices/{salesInvoice}/tax-invoice')->controller(SalesInvoiceController::class)->name('salesInvoices.taxInvoice.')->group(function () {
        Route::post('/', 'recordTaxInvoice')->name('record');
        Route::post('/cancel', 'cancelTaxInvoice')->name('cancel');
        Route::post('/replace', 'replaceTaxInvoice')->name('replace');
    });
    // Taxes
    Route::resourceDetail('tax', TaxesController::class);
    // Versi aturan pajak (Finance Fase 3, Requirement 2, 10.1): aksi dari tab "Versi Aturan" pada halaman Pajak
    Route::controller(TaxRuleVersionController::class)->prefix('taxes/{tax}/ruleVersions')->name('taxRuleVersions.')->group(function () {
        Route::post('/', 'save')->name('save');
        Route::put('/{taxRuleVersion}', 'updateDraft')->name('updateDraft');
        Route::delete('/{taxRuleVersion}', 'discard')->name('discard');
        Route::put('/{taxRuleVersion}/activate', 'activate')->name('activate');
        Route::put('/{taxRuleVersion}/retire', 'retire')->name('retire');
    });
    // / Finances End
});

Route::get('/health', fn () => response()->json(['status' => 'ok']));

require __DIR__ . '/auth.php';
