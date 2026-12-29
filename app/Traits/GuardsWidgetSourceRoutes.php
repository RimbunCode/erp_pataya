<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Route per-record bawaan (hapus, hapus massal, komentar, tag, berkas, penerima tugas) pada kartu dan chart menyentuh
 * catatan kartu itu sendiri, tetapi memakai aturan yang sama dengan rincian dan ubah: kartu atas model sumber yang tidak
 * boleh dibaca pengguna ditolak (403), juga bila izin model Number Card atau Chart sendiri sudah dimiliki (SEC-18).
 *
 * Controller pemakai wajib punya `assertSourceReadable(<model>, Request): void`.
 */
trait GuardsWidgetSourceRoutes {
    /** @var list<string> */
    public const WIDGET_RECORD_ACTIONS = [
        'destroy', 'destroyMany',
        'addComment', 'editComment', 'removeComment',
        'addTag', 'removeTag',
        'addFile', 'removeFile',
        'addAssignee', 'removeAssignee',
    ];

    public function callAction($method, $parameters): mixed {
        if (\in_array($method, self::WIDGET_RECORD_ACTIONS, true)) {
            $this->assertRecordSourcesReadable(request());
        }

        // Tetap lewat induk: penjaga status dokumen ada di `Controller::callAction`.
        return parent::callAction($method, $parameters);
    }

    private function assertRecordSourcesReadable(Request $request): void {
        $model = $this->model;
        $key   = (new $model)->getKeyName();

        $ids = $request->route()?->getActionMethod() === 'destroyMany'
            ? (array) $request->input('ids', [])
            : [$request->route()?->parameter(lcfirst(class_basename($model)))];

        $ids = array_values(array_filter(array_map(
            fn ($id) => $id instanceof Model ? $id->getKey() : (\is_string($id) ? $id : null),
            $ids,
        )));
        if ($ids === []) {
            return;
        }

        foreach ($model::query()->whereIn($key, $ids)->get() as $record) {
            $this->assertSourceReadable($record, $request);
        }
    }
}
