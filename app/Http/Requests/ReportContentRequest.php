<?php

namespace App\Http\Requests;

use App\Support\ReportResults;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class ReportContentRequest extends FormRequest
{
    /**
     * Validation rules for the content of a calibration report version.
     */
    protected function contentRules(): array
    {
        return [
            'calibration_date' => ['required', 'date', 'before_or_equal:today'],
            'next_due_date' => ['required', 'date', 'after:calibration_date'],
            'overall_result' => ['required', 'string', Rule::in(ReportResults::ALL)],
            'summary' => ['required', 'string', 'min:5', 'max:5000'],

            'environmental_conditions' => ['sometimes', 'nullable', 'array'],
            'environmental_conditions.temperature_c' => ['sometimes', 'nullable', 'numeric', 'between:-50,100'],
            'environmental_conditions.humidity_percent' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],

            'standards_used' => ['sometimes', 'nullable', 'array', 'max:20'],
            'standards_used.*.name' => ['required', 'string', 'max:255'],
            'standards_used.*.certificate_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'standards_used.*.valid_until' => ['sometimes', 'nullable', 'date'],

            'measurements' => ['required', 'array', 'min:1', 'max:200'],
            'measurements.*.parameter_name' => ['required', 'string', 'max:255'],
            'measurements.*.unit' => ['sometimes', 'nullable', 'string', 'max:32'],
            'measurements.*.reference_value' => ['sometimes', 'nullable', 'numeric', 'between:-1000000000,1000000000'],
            'measurements.*.measured_value' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'measurements.*.tolerance_min' => ['sometimes', 'nullable', 'numeric', 'between:-1000000000,1000000000'],
            'measurements.*.tolerance_max' => ['sometimes', 'nullable', 'numeric', 'between:-1000000000,1000000000'],
            'measurements.*.remarks' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function validateMeasurementTolerances(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $measurements = $this->input('measurements');

            if (! is_array($measurements)) {
                return;
            }

            foreach ($measurements as $index => $measurement) {
                if (! is_array($measurement)) {
                    continue;
                }

                $min = $measurement['tolerance_min'] ?? null;
                $max = $measurement['tolerance_max'] ?? null;

                if ($min !== null && $max !== null && is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
                    $validator->errors()->add(
                        "measurements.{$index}.tolerance_max",
                        'The tolerance max must be greater than or equal to tolerance min.'
                    );
                }
            }
        });
    }
}
