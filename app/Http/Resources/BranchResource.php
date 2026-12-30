<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BranchResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'organization' => $this->organization ? [
                'id' => $this->organization->id,
                'name' => $this->organization->name,
                'type' => $this->organization->type,
            ] : null,
            'name' => $this->name,
            'code' => $this->code,
            'address' => $this->address,
            'city' => $this->city,
            'phone' => $this->phone,
            'contact_person' => $this->contact_person,
            'is_active' => (bool) $this->is_active,
            'equipment_count' => (int) ($this->equipment_count ?? 0),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
