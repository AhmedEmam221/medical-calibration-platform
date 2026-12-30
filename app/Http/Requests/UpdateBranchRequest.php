<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBranchRequest extends FormRequest
{
    public function rules(): array
    {
        $branch = $this->route('branch');
        $branchId = optional($branch)->id;
        $organizationId = optional($branch)->organization_id;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'nullable', 'string', 'max:32', 'alpha_dash',
                Rule::unique('branches', 'code')
                    ->where(fn ($query) => $query->where('organization_id', $organizationId))
                    ->ignore($branchId),
            ],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
