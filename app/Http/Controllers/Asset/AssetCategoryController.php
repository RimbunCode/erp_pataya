<?php

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asset\AssetCategoryRequest;
use App\Models\Asset\AssetCategory;
use App\Services\Core\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AssetCategoryController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, AssetCategory::class);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        AssetCategory::dataTable($request);

        return Inertia::render('Asset/Categories/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return $this->renderShow(
            'Asset/Categories/Form',
            'assetCategory',
            null,
            new ($this->model),
        );
    }

    public function store(AssetCategoryRequest $request) {
        $data     = $request->validated();
        $category = DB::transaction(function () use ($data) {
            $category = AssetCategory::create(Arr::except($data, 'accounts'));
            $this->syncAccounts($category, $data);

            return $category;
        });

        return redirect()->back()->with('id', $category->id);
    }

    public function show(AssetCategory $assetCategory) {
        $this->setBreadcrumbs($assetCategory);
        $assetCategory->showDetail();
        $assetCategory->loadRelations();
        // Pengguna berbatas tidak menerima baris akun cabang di luar aksesnya.
        $assetCategory->setRelation('accounts', $assetCategory->accounts->filter(
            fn ($row) => $this->canManageBranch($row->branch_id),
        )->values());

        return $this->renderShow(
            'Asset/Categories/Form',
            'assetCategory',
            $assetCategory->category_name,
            $assetCategory,
        );
    }

    public function update(AssetCategoryRequest $request, AssetCategory $assetCategory) {
        $data = $request->validated();
        DB::transaction(function () use ($assetCategory, $data) {
            // Kunci kategori: tabel akun tidak punya indeks unik (kategori, cabang).
            AssetCategory::whereKey($assetCategory->id)->lockForUpdate()->first();
            $assetCategory->fill(Arr::except($data, 'accounts'))->save();
            $this->syncAccounts($assetCategory, $data);
        });

        return back();
    }

    /**
     * Sinkron per cabang (id baris dari klien tidak dipercaya). Tanpa key `accounts` tidak ada yang diubah; baris
     * cabang di luar akses pengguna tidak pernah dihapus.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncAccounts(AssetCategory $category, array $data): void {
        if (! \array_key_exists('accounts', $data)) {
            return;
        }

        $branchIds = [];
        foreach ($data['accounts'] as $row) {
            $branchIds[] = $row['branch']['id'];
            $category->accounts()->updateOrCreate(['branch_id' => $row['branch']['id']], [
                'fixed_asset_account_id'              => $row['fixed_asset_account']['id'] ?? null,
                'accumulated_depreciation_account_id' => $row['accumulated_depreciation_account']['id'] ?? null,
                'depreciation_expense_account_id'     => $row['depreciation_expense_account']['id'] ?? null,
                'capital_work_in_progress_account_id' => $row['capital_work_in_progress_account']['id'] ?? null,
                'gain_loss_disposal_account_id'       => $row['gain_loss_disposal_account']['id'] ?? null,
            ]);
        }

        $category->accounts()->whereNotIn('branch_id', $branchIds)->get()
            ->filter(fn ($row) => $this->canManageBranch($row->branch_id))
            ->each->delete();
    }

    private function canManageBranch(string $branchId): bool {
        $user = Auth::user();

        return BranchAccess::isMainBranchUser($user) || BranchAccess::owns($user, $branchId);
    }
}
