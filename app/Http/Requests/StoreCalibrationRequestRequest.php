<?php

namespace App\Http\Requests;

use App\Support\RequestPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCalibrationRequestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Required for staff; optional for customers (defaults to their own organization).
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'priority' => ['sometimes', 'string', Rule::in(RequestPriority::ALL)],
            'equipment_ids' => ['required', 'array', 'min:1', 'max:50'],
            'equipment_ids.*' => ['required', 'integer', 'distinct', 'exists:equipment,id'],
        ];
    }
}
