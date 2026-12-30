<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

class UpdateReportDraftRequest extends ReportContentRequest
{
    public function rules(): array
    {
        return array_merge([
            // Optional optimistic-concurrency token (the report's updated_at from the last read).
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ], $this->contentRules());
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateMeasurementTolerances($validator);
    }
}
