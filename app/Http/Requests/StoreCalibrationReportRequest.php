<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

class StoreCalibrationReportRequest extends ReportContentRequest
{
    public function rules(): array
    {
        return array_merge([
            'equipment_id' => ['required', 'integer', 'exists:equipment,id'],
        ], $this->contentRules());
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateMeasurementTolerances($validator);
    }
}
