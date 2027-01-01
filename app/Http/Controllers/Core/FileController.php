<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Services\Core\FileAccess;
use App\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class FileController extends Controller {
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        if (! Utils::isInertiaRequest($request)) {
            $files = File::query();
            if ($request->has('search')) {
                $files->where(fn ($any) => $any->where('mime_type', 'folder')
                    ->orWhereAny(['name', 'extension'], 'like', "%{$request->search}%"));
            } else {
                $files->where('parent_id', $request->folder ?? null);
            }
            $files->where(function ($query) use ($request) {
                $query->where('created_by_id', $request->user()->id)
                    ->orWhereNull('created_by_id');
            });
            // PDF hasil generate melekat ke dokumennya, bukan isi pustaka.
            $files->whereNotIn('id', Fileable::query()->where('is_generated_pdf', true)->select('file_id'));

            FileAccess::constrainListing($files, $request->user(), session('currentBranch'), (clone $files)->select('files.id'));

            return response()->json($files->get());
        }

        // Dibuka langsung dari browser: endpoint ini hanya melayani pustaka berkas di dialog (T-LANG-17).
        return $request->expectsJson() ? null : redirect()->route('dashboard');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        // Tidak ada halaman File.
        return redirect()->route('dashboard');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request) {
        // TreeView (File use TreeView) sudah membungkus tiap create dalam
        // transaksi + lockForUpdate sendiri. Membungkus lagi dengan transaksi
        // luar menahan lock lama → deadlock/timeout. Biarkan per-create atomik.
        $uploaded = [];
        File::uploadFile($request, 'drafts', function ($file) use (&$uploaded) {
            $uploaded[] = ['id' => $file->id, 'name' => $file->name];
        }, ['is_draft' => true], useFolder: false);

        return response()->json($uploaded);
    }

    /**
     * Semua route `files/{file}/*` (pratinjau, rincian, komentar, lampiran, hapus) memakai aturan `FileAccess`;
     * penolakan 404 seragam.
     */
    public function callAction($method, $parameters): mixed {
        $value = request()->route()?->parameter('file');
        if ($value !== null) {
            $file = $value instanceof File ? $value : File::find($value);
            abort_unless($file !== null && FileAccess::allows($file, request()->user(), session('currentBranch'), viaLink: $method === 'preview'), 404);
        }

        return $this->{$method}(...array_values($parameters));
    }

    /** Berkas tidak punya halaman rincian. */
    public function show() {
        return redirect()->route('dashboard');
    }

    /** Berkas dilepas lewat dokumennya; tidak ada hapus langsung. */
    public function destroy(mixed $id) {
        abort(405);
    }

    /**
     * Display the specified resource.
     */
    public function preview(File $file) {
        if (! Storage::exists($file->path)) {
            abort(404);
        }

        return $file->toResponse();
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(File $file) {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, File $file) {
        //
    }
}
