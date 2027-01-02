<?php

namespace App\Http\Requests\Asset;

use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Rules\UsableCompanyBranch;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class AssetMaintenanceRequest extends FormRequest {
    /**
     * Form mengirim relasi sebagai objek LinkModel (`asset`, `maintenance_team`, `tasks.*.assign_to`); ambil id-nya.
     */
    protected function prepareForValidation(): void {
        if ($this->filled('asset.id')) {
            $this->merge(['asset_id' => $this->input('asset.id')]);
        }
        // Key `maintenance_team` yang dikirim kosong berarti tim dikosongkan.
        if ($this->has('maintenance_team')) {
            $this->merge(['maintenance_team_id' => $this->input('maintenance_team.id')]);
        }
        if (\is_array($tasks = $this->input('tasks'))) {
            $this->merge(['tasks' => array_map(
                function ($task) {
                    if (! \is_array($task)) {
                        return $task;
                    }
                    if (\array_key_exists('certificate_required', $task) && $task['certificate_required'] === null) {
                        unset($task['certificate_required']);
                    }

                    return \array_key_exists('assign_to', $task) ? [...$task, 'assign_to_id' => $task['assign_to']['id'] ?? null] : $task;
                },
                $tasks,
            )]);
        }
    }

    public function rules(): array {
        return [
            'asset_id'                     => ['required', 'string', new ExistsExcludingTrashed('assets')],
            'maintenance_team'             => ['nullable', 'array', 'required_array_keys:id'],
            'maintenance_team_id'          => ['bail', 'nullable', 'string', new ExistsExcludingTrashed('asset_maintenance_teams'), $this->usableTeam(...)],
            'tasks'                        => ['nullable', 'array'],
            'tasks.*.id'                   => ['nullable', 'string'],
            'tasks.*.task_name'            => ['required_with:tasks', 'string', 'max:255'],
            'tasks.*.maintenance_type'     => ['required_with:tasks', 'string', 'max:255'],
            'tasks.*.periodicity'          => ['required_with:tasks', 'integer', 'min:1', 'max:36500'],
            'tasks.*.next_due_date'        => ['required_with:tasks', 'date', ...InputBounds::DATE],
            'tasks.*.assign_to'            => ['nullable', 'array', 'required_array_keys:id'],
            'tasks.*.assign_to_id'         => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser([$this->route('task')?->assign_to_id, ...$this->route('assetMaintenance')?->tasks()->pluck('assign_to_id')->all() ?? []])],
            'tasks.*.certificate_required' => ['nullable', 'boolean'],
            'tasks.*.description'          => ['nullable', 'string', 'max:16000'],
        ];
    }

    /** Tim harus tanpa cabang atau di cabang yang boleh dipakai pengguna; tim yang sudah tersimpan tetap diterima. */
    private function usableTeam(string $attribute, mixed $value, Closure $fail): void {
        $branchId = DB::table('asset_maintenance_teams')->where('id', $value)->value('branch_id');
        if ($branchId !== null && $value !== $this->route('assetMaintenance')?->maintenance_team_id) {
            (new UsableCompanyBranch)->validate($attribute, $branchId, $fail);
        }
    }
}
