<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentDocumentResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'equipment_id' => $this->equipment_id,
            'title' => $this->title,
            'document_type' => $this->document_type,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'file_size' => (int) $this->file_size,
            'uploaded_by' => $this->userSummary($this->uploadedBy),
            'download_url' => url('/api/v1/equipment-documents/'.$this->id.'/download'),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
