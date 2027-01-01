<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CustomerRequest;
use App\Models\Sales\Customer;
use App\Services\Sales\CustomerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CustomerController extends Controller {
    private CustomerService $customerService;

    /**
     * Display a listing of the resource.
     */
    public function __construct(Request $request, CustomerService $customerService) {
        $this->customerService = $customerService;
        parent::__construct($request, Customer::class);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        Customer::dataTable($request);

        return Inertia::render('Sales/Customers/Index', []);
    }

    public function create() {
        // Form hanya berupa dialog di daftar; `create=1` membukanya (DataTable2).
        return redirect()->route('customers.index', ['create' => 1]);
    }

    /** Cabang pelanggan ikut terhapus supaya tidak yatim (CRM-20). */
    protected function beforeDestroy(Model $data): void {
        $data->branches()->get()->each->delete();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(CustomerRequest $request) {
        $data = $request->validated();
        DB::beginTransaction();
        $data['country_id'] = $data['country']['code'];
        $customer           = Customer::create($data);
        $this->customerService->storeBranches($customer, $data['branches'] ?? []);
        DB::commit();

        return back()->with('id', $customer->id);
    }

    public function show(Customer $customer) {
        $this->setBreadcrumbs($customer);
        $customer->showDetail();

        return $this->renderShow(
            'Sales/Customers/Form',
            'customer',
            $customer->name,
            function () use ($customer) {
                $customer->loadRelations();

                return $customer;
            },
        );
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function update(CustomerRequest $request, Customer $customer) {
        $data = $request->validated();
        DB::transaction(function () use ($data, $customer): void {
            $data['country_id'] = $data['country']['code'];
            $customer->fillForUpdate($data);
            if (array_key_exists('branches', $data)) {
                $this->customerService->removeMissingBranches($customer, $data['branches'] ?? []);
            }
            $this->customerService->storeBranches($customer, $data['branches'] ?? []);
        });

        return back();
    }
}
