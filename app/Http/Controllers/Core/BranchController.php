<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\BranchRequest;
use App\Models\Core\Branch;
use App\Services\Core\BranchAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class BranchController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, Branch::class);
    }

    protected function exceptPermission(string $method) {
        if ($method == 'switch') {
            return true;
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        Branch::whereNull('branchable_type')
            ->whereNull('branchable_id')
            ->dataTable($request);

        return Inertia::render('Settings/Branches/Index');
    }

    public function switch(Request $request, string $id) {
        abort_unless(BranchAccess::canSwitchTo($request->user(), $id), 403);

        $from = $request->session()->get('currentBranch');
        $request->session()->put('currentBranch', $id);
        $request->session()->forget(BranchAccess::FALLBACK_SESSION_KEY);

        // Konfirmasi pindah cabang dari halaman dokumen: tujuan hanya path internal (bukan open redirect).
        $redirect = BranchAccess::internalRedirect($request->input('redirect'));
        Log::info('Cabang aktif dipindah oleh pengguna', ['user_id' => $request->user()->getKey(), 'from_branch_id' => $from, 'branch_id' => $id, 'source' => $redirect !== null ? 'confirmation' : 'menu']);

        return $redirect !== null ? redirect($redirect) : back();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        // Form hanya berupa dialog di daftar; `create=1` membukanya (DataTable2).
        return redirect()->route('branches.index', ['create' => 1]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(BranchRequest $request) {
        $data   = $this->branchData($request, keepOwner: true);
        $branch = DB::transaction(fn () => Branch::create($data));

        return back()->with('id', $branch->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(Branch $branch) {
        if ($branch->branchable_type) {
            abort(404);
        }
        $this->setBreadcrumbs($branch);
        $branch->showDetail();

        return Inertia::render('Settings/Branches/Show', [
            'branch' => function () use ($branch) {
                $branch->loadRelations();

                return $branch;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(BranchRequest $request, Branch $branch) {
        if ($branch->branchable_type) {
            abort(404);
        }
        $data = $this->branchData($request, keepOwner: false);
        DB::transaction(fn () => $branch->fillForUpdate($data));

        return back();
    }

    /**
     * Kepemilikan (`branchable_*`) hanya diterima saat membuat cabang (alamat pelanggan dari form lain; pasangan tipe dan id
     * sudah diperiksa `BranchRequest`). Saat mengubah, kepemilikan tidak pernah diterima dari klien, supaya cabang utama tidak
     * bisa diubah menjadi alamat pelanggan dan lolos dari larangan menonaktifkan cabang utama.
     *
     * @return array<string, mixed>
     */
    private function branchData(BranchRequest $request, bool $keepOwner): array {
        $data = $keepOwner ? $request->validated() : Arr::except($request->validated(), ['branchable_type', 'branchable_id']);
        if (isset($data['shipping_country'])) {
            $data['shipping_country_id'] = $data['shipping_country']['code'];
        }
        if (isset($data['billing_country'])) {
            $data['billing_country_id'] = $data['billing_country']['code'];
        }

        return $data;
    }

    protected function beforeDestroy(Model $data): void {
        // Alamat pelanggan/pemasok bukan cabang perusahaan: sama dengan rincian dan ubah, tidak ada di rute ini.
        abort_if($data->branchable_type !== null, 404);
        abort_if($data->is_main_branch, 403);
    }
}
