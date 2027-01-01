<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\AccountCashFlowCategoryRequest;
use App\Http\Requests\Finances\AccountRequest;
use App\Models\Core\Currency;
use App\Models\Finances\Account;
use App\Services\Finances\AccountTypeLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AccountController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, Account::class);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        Account::dataTable($request);

        return Inertia::render(
            'Finances/Accounts/Index',
            [],
        );
    }

    /**
     * Show the form for creating a new resource.
     */
    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        $this->setBreadcrumbs();

        $parentAccounts = Account::where('is_group', true)
            ->select('id', 'account_name', 'account_number')
            ->orderBy('account_number')
            ->get();

        $currencies = Currency::select('code', 'name')->get();

        return Inertia::render('Finances/Accounts/Show', [
            'parentAccounts' => $parentAccounts,
            'currencies'     => $currencies,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(AccountRequest $request) {
        $data = $request->validated();

        DB::beginTransaction();
        try {
            $data['parent_id']     = $data['parent_account']['id'] ?? null;
            $data['currency_code'] = isset($data['currency']) ? $data['currency']['code'] : null;
            // Akun akar tidak punya induk; jenis akarnya tidak diubah.
            $parent_account = $data['parent_id'] === null ? null : Account::find($data['parent_id']);
            if ($parent_account !== null) {
                $data['root_type']   = $parent_account->root_type;
                $data['report_type'] = $parent_account->report_type;
            }
            $account = Account::create($data);
            DB::commit();

            return redirect()->route('accounts.show', $account)
                ->with('success', 'Account successfully created!')
                ->with('id', $account->id);
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Account $account) {
        $this->setBreadcrumbs($account);
        $account->showDetail();

        return Inertia::render('Finances/Accounts/Show', [
            'account' => function () use ($account) {
                $account->loadRelations([], withTrashed: true);
                // Form menandai jenis akun terkunci; penolakannya sendiri ada di `AccountRequest`.
                $account->setAttribute('account_type_locked', app(AccountTypeLock::class)->isLocked($account->id));

                return $account;
            },
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id) {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(AccountRequest $request, Account $account) {
        $data = $request->validated();
        DB::transaction(function () use ($account, $data): void {
            // Baris akun dikunci lebih dulu, tanpa syarat, sebelum pembacaan apa pun di transaksi ini: perubahan saldo normal
            // menghitung ulang cermin `balance_amount` dari ledger (`Account::saved` -> `refreshMirror`), dan snapshot
            // transaksi harus dimulai sesudah kunci agar posting yang commit sebelumnya ikut terbaca. Urutan kunci tetap
            // akun lalu bacaan, seperti penulis proyeksi lain.
            Account::query()->withoutGlobalScopes()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            // Berikutnya paling dulu (lihat `AccountTypeLock::assertAllowedUnderLock`).
            app(AccountTypeLock::class)->assertAllowedUnderLock($account, $data);

            $data['parent_id']     = $data['parent_account']['id'] ?? null;
            $data['currency_code'] = isset($data['currency']) ? $data['currency']['code'] : null;
            // Akun akar tidak punya induk; jenis akarnya tidak diubah.
            $parent_account = $data['parent_id'] === null ? null : Account::find($data['parent_id']);
            if ($parent_account !== null) {
                $data['root_type']   = $parent_account->root_type;
                $data['report_type'] = $parent_account->report_type;
            }
            $account->fillForUpdate($data);
            $this->followRoot($account);
        });

        return redirect()->back();
    }

    /** Akar dan jenis laporan semua turunan mengikuti akun yang dipindah. */
    private function followRoot(Account $account): void {
        $seen    = [$account->getKey() => true];
        $parents = [$account->getKey()];
        while ($parents !== []) {
            $children = Account::query()->withoutGlobalScopes()->whereIn('parent_id', $parents)->pluck('id')->all();
            $parents  = array_values(array_filter($children, fn (string $id): bool => ! isset($seen[$id])));
            foreach ($parents as $id) {
                $seen[$id] = true;
            }
            Account::query()->withoutGlobalScopes()->whereKey($parents)->update([
                'root_type'   => $account->root_type,
                'report_type' => $account->report_type,
            ]);
        }
    }

    /**
     * Mengubah kategori arus kas saja, juga pada akun yang sudah punya transaksi (Finance Fase 5, Task 6.1). Lewat jalur
     * ini kolom lain tidak berubah; penguncian pada `update()` tidak diubah (di server hanya `account_type`).
     */
    public function updateCashFlowCategory(AccountCashFlowCategoryRequest $request, Account $account) {
        $category = $request->validated('cash_flow_category');

        DB::transaction(function () use ($account, $category): void {
            $account->fillForUpdate(['cash_flow_category' => $category]);
        });

        return redirect()->back()->with('success', __('finances/account.cash_flow.saved'));
    }

    protected function enforcePermission(string $method) {
        return $method === 'updateCashFlowCategory' ? 'write' : parent::enforcePermission($method);
    }

    /**
     * Remove the specified resource from storage.
     */
}
