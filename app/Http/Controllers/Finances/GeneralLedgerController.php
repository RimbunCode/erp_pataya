<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Models\Finances\GeneralLedger;
use App\Models\Scopes\DataTableScope;
use Illuminate\Http\Request;
use Inertia\Inertia;

class GeneralLedgerController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, GeneralLedger::class);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        GeneralLedger::dataTable($request);

        return Inertia::render('Finances/GeneralLedger', [
        ]);
    }

    public function show(GeneralLedger $generalLedger) {
        // Aturan cabang yang sama dengan daftar: baris cabang lain tidak bisa dibuka lewat id.
        $visible = GeneralLedger::query()->whereKey($generalLedger->getKey());
        DataTableScope::applyBranchFilter($visible);
        abort_unless($visible->exists(), 404);

        $this->setBreadcrumbs($generalLedger);
        $generalLedger->showDetail();

        return Inertia::render('Finances/GeneralLedgers/Show', [
            'generalLedger' => function () use ($generalLedger) {
                $generalLedger->loadRelations([], withTrashed: true);

                return $generalLedger;
            },
        ]);
    }
}
