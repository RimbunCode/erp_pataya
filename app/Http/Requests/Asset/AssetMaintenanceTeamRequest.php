<?php

namespace App\Http\Requests\Asset;

use App\Models\Asset\Maintenance\AssetMaintenanceTeam;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetMaintenanceTeamRequest extends FormRequest {
    public function rules(): array {
        return [
            'team_name'         => ['required', 'string', 'max:255', Rule::unique(AssetMaintenanceTeam::class, 'team_name')->ignore($this->route('assetMaintenanceTeam'))],
            'manager.id'        => ['nullable', 'string', new ExistsExcludingTrashed('users')],
            'manager.*'         => ['nullable'],
            'branch.id'         => ['nullable', 'string', new ExistsExcludingTrashed('branches')],
            'branch.*'          => ['nullable'],
            'members'           => ['nullable', 'array'],
            'members.*.user.id' => ['required_with:members', 'string', new ExistsExcludingTrashed('users')],
            'members.*.user.*'  => ['nullable'],
        ];
    }
}
