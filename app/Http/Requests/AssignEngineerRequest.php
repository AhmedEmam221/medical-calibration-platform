<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignEngineerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'engineer_id' => ['required', 'integer', 'exists:users,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
