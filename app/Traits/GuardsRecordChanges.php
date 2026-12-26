<?php

namespace App\Traits;

use App\Http\Controllers\Controller;
use App\Models\Core\File;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Untuk controller yang modelnya mengabaikan izin peran (`$ignorePermission`): melepas lampiran, tag, dan penugasan
 * mengubah datanya, jadi memakai pemeriksaan yang sama dengan mengubah datanya sendiri.
 *
 * @mixin Controller
 */
trait GuardsRecordChanges {
    abstract protected function authorizeRecordChange(Model $record): void;

    public function removeFile(Request $request, $param, File $id) {
        $this->authorizeRecordChange($this->model::findOrFail($param));

        return parent::removeFile($request, $param, $id);
    }

    public function removeTag(Request $request, $param, Tag $id) {
        $this->authorizeRecordChange($this->model::findOrFail($param));

        return parent::removeTag($request, $param, $id);
    }

    public function removeAssignee(Request $request, $param, Todo $id) {
        $this->authorizeRecordChange($this->model::findOrFail($param));

        return parent::removeAssignee($request, $param, $id);
    }
}
