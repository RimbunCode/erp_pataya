<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\Tag;
use App\Utils;
use Illuminate\Http\Request;

class TagController extends Controller {
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $tags = Tag::query();
        if (! Utils::isInertiaRequest($request)) {
            if ($request->has('search')) {
                $tags = $tags->where('name', 'like', "%{$request->search}%");
            }
            if ($request->has('limit')) {
                $tags = $tags->limit($request->limit ?? 10);
            }
            if ($request->has('excepts')) {
                $tags = $tags->whereNotIn('name', $request->excepts);
            }
            $tags = $tags->get();

            return response()->json($tags);
        }

        return $request->expectsJson() ? null : redirect()->route('dashboard');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        // Tidak ada halaman Tag.
        return redirect()->route('dashboard');
    }

    // Tag dikelola lewat dokumennya (`addTag`); tidak ada halaman atau aksi atas satu tag.
    public function store(Request $request) {
        abort(405);
    }

    public function show(string $id) {
        return redirect()->route('dashboard');
    }

    public function edit(string $id) {
        return redirect()->route('dashboard');
    }

    public function update(Request $request, string $id) {
        abort(405);
    }

    public function destroy(mixed $id) {
        abort(405);
    }
}
