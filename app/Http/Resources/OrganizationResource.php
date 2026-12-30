<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'code' => $this->code,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'country' => $this->country,
            'contact_person' => $this->contact_person,
            'is_active' => (bool) $this->is_active,
            'branches_count' => (int) ($this->branches_count ?? 0),
            'equipment_count' => (int) ($this->equipment_count ?? 0),
            'branches' => BranchResource::collection($this->whenLoaded('branches')),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
