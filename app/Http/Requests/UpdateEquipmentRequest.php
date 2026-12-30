<?php

namespace App\Http\Requests;

use App\Models\Branch;
use App\Support\EquipmentStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateEquipmentRequest extends FormRequest
{
    public function rules(): array
    {
        $equipment = $this->route('equipment');
        $equipmentId = optional($equipment)->id;
        $organizationId = (int) optional($equipment)->organization_id;

        return [
            'branch_id' => ['sometimes', 'required', 'integer', 'exists:branches,id'],
            'category_id' => ['sometimes', 'required', 'integer', 'exists:equipment_categories,id'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'manufacturer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'serial_number' => [
                'sometimes', 'required', 'string', 'max:120',
                Rule::unique('equipment', 'serial_number')
                    ->where(fn ($query) => $query->where('organization_id', $organizationId))
                    ->ignore($equipmentId),
            ],
            'asset_tag' => ['sometimes', 'nullable', 'string', 'max:120'],
            'calibration_interval_months' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'last_calibration_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'next_calibration_due_date' => ['sometimes', 'nullable', 'date'],
            'equipment_operational_status' => ['sometimes', 'string', Rule::in(EquipmentStatus::ALL)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $equipment = $this->route('equipment');

            if ($this->has('branch_id')) {
                $branch = Branch::find($this->input('branch_id'));
                if ($branch && (int) $branch->organization_id !== (int) $equipment->organization_id) {
                    $validator->errors()->add('branch_id', 'The selected branch does not belong to the equipment organization.');
                }
            }

            $last = $this->has('last_calibration_date')
                ? $this->input('last_calibration_date')
                : optional($equipment->last_calibration_date)->format('Y-m-d');

            $next = $this->has('next_calibration_due_date')
                ? $this->input('next_calibration_due_date')
                : optional($equipment->next_calibration_due_date)->format('Y-m-d');

            if ($last && $next && Carbon::parse($next)->lt(Carbon::parse($last))) {
                $validator->errors()->add('next_calibration_due_date', 'The next calibration due date must be on or after the last calibration date.');
            }
        });
    }
}
