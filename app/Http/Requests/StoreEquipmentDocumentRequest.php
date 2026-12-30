<?php

namespace App\Http\Requests;

use App\Models\EquipmentDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEquipmentDocumentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'document_type' => ['sometimes', 'string', Rule::in(EquipmentDocument::TYPES)],
            // Max 5 MB; only PDF, images and Word documents.
            'file' => [
                'required',
                'file',
                'max:5120',
                'mimes:pdf,jpg,jpeg,png,doc,docx',
                'mimetypes:application/pdf,image/jpeg,image/png,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ],
        ];
    }
}
