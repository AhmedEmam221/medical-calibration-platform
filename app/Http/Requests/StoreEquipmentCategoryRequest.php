<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreEquipmentCategoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'unique:equipment_categories,name'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
