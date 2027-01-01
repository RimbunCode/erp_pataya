<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Services\Core\Notification\NotificationText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;

class NotificationController extends Controller {
    public function __construct(Request $request) {
        $this->ignorePermission = true;
        parent::__construct($request);
    }

    public function index(Request $request): JsonResponse|RedirectResponse {
        // Navigasi browser tidak boleh menampilkan JSON mentah (T-SETTINGS-22).
        if (! $request->expectsJson()) {
            return redirect()->route('dashboard');
        }

        $user = $request->user();

        $notifications = $user->notifications()->latest()->limit(20)->get()
            ->each(fn (DatabaseNotification $notification) => $notification->data = NotificationText::translate($notification->data));

        return response()->json([
            'notifications' => $notifications,
            'unread_count'  => $user->unreadNotifications()->count(),
        ]);
    }

    public function markAsRead(Request $request, string $id): JsonResponse {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        $data = $notification->data;

        return response()->json([
            'documentType' => $data['documentType'] ?? null,
            'documentId'   => $data['documentId'] ?? null,
            'url'          => $this->documentUrl($data['documentType'] ?? null, $data['documentId'] ?? null),
        ]);
    }

    /** Halaman rincian dokumen; cabang dan izinnya diperiksa halaman tujuan. */
    private function documentUrl(mixed $type, mixed $id): ?string {
        if (! \is_string($type) || ! \is_string($id) || ! is_subclass_of($type, Model::class)) {
            return null;
        }
        $name = ((new $type)->route ?? null) . '.show';

        return Route::has($name) ? route($name, $id) : null;
    }

    public function markAllAsRead(Request $request): JsonResponse {
        $request->user()->unreadNotifications->markAsRead();

        return response()->json(['success' => true]);
    }
}
