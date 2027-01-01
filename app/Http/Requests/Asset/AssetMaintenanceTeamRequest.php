<?php

namespace App\Http\Requests\Asset;

use App\Models\Asset\Maintenance\AssetMaintenanceTeam;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableCompanyBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetMaintenanceTeamRequest extends FormRequest {
    public function rules(): array {
        return [
            'team_name'         => ['required', 'string', 'max:255', Rule::unique(AssetMaintenanceTeam::class, 'team_name')->ignore($this->route('assetMaintenanceTeam'))],
            'manager'           => ['nullable', 'array', 'required_array_keys:id'],
            'manager.id'        => ['nullable', 'string', new ExistsExcludingTrashed('users')],
            'manager.*'         => ['nullable'],
            'branch'            => ['nullable', 'array', 'required_array_keys:id'],
            'branch.id'         => ['nullable', 'string', new ExistsExcludingTrashed('branches'), new UsableCompanyBranch($this->route('assetMaintenanceTeam')?->branch_id)],
            'branch.*'          => ['nullable'],
            'members'           => ['nullable', 'array'],
            'members.*.user.id' => ['required_with:members', 'string', new ExistsExcludingTrashed('users')],
            'members.*.user.*'  => ['nullable'],
        ];
    }
}
