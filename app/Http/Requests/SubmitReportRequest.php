<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitReportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Same value on retries of the same submission -> idempotent replay (HTTP 200).
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:100'],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
