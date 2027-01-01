<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Models\Finances\GeneralLedger;
use App\Models\Scopes\DataTableScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

class GeneralLedgerController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, GeneralLedger::class);

        $this->guardLedgerBranch($request);
    }

    /** Buku besar hanya-baca: barisnya dibuat sistem sebagai jejak transaksi, tidak dihapus satu per satu maupun massal. */
    public function destroy(mixed $id): never {
        abort(405);
    }

    public function destroyMany(Request $request): never {
        abort(405);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        GeneralLedger::dataTable($request);

        return Inertia::render('Finances/GeneralLedger', [
        ]);
    }

    public function show(GeneralLedger $generalLedger) {
        $this->setBreadcrumbs($generalLedger);
        $generalLedger->showDetail();

        return Inertia::render('Finances/GeneralLedgers/Show', [
            'generalLedger' => function () use ($generalLedger) {
                $generalLedger->loadRelations([], withTrashed: true);

                return $generalLedger;
            },
        ]);
    }

    /**
     * Aturan cabang yang sama dengan daftar berlaku untuk setiap route yang menunjuk satu baris (rincian, ubah, hapus,
     * komentar, tag, berkas, penerima tugas) dan hapus massal: baris cabang lain dijawab 404 seperti baris yang tidak
     * ada, sebelum validasi isian dan sebelum apa pun berubah. Pemeriksaan izin modul tetap lebih dulu (konstruktor
     * induk).
     */
    private function guardLedgerBranch(Request $request): void {
        $route = Route::getCurrentRoute();
        if ($route === null) {
            return;
        }

        $ids = [];
        if ($route->hasParameter('generalLedger')) {
            $value = $route->parameter('generalLedger');
            $ids[] = $value instanceof Model ? $value->getKey() : $value;
        }
        if ($route->getActionMethod() === 'destroyMany' && \is_array($request->input('ids'))) {
            // Batas yang sama dengan validasi hapus massal; ditolak di sini supaya daftar id panjang tidak sampai ke query.
            abort_if(\count($request->input('ids')) > 500, 422);
            $ids = [...$ids, ...$request->input('ids')];
        }
        if ($ids === []) {
            return;
        }

        $ids = \array_values(\array_unique(\array_map(fn ($id): string => \is_scalar($id) ? (string) $id : '', $ids)));
        abort_if(\in_array('', $ids, true), 404);

        $visible = GeneralLedger::query()->whereKey($ids);
        DataTableScope::applyBranchFilter($visible);
        abort_unless($visible->count() === \count($ids), 404);
    }
}
