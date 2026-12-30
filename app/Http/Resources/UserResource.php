<?php

namespace App\Http\Resources;

use App\Support\Roles;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'role_label' => Roles::LABELS[$this->role] ?? $this->role,
            'phone' => $this->phone,
            'job_title' => $this->job_title,
            'is_active' => (bool) $this->is_active,
            'organization_id' => $this->organization_id,
            'branch_id' => $this->branch_id,
            'organization' => $this->organization ? [
                'id' => $this->organization->id,
                'name' => $this->organization->name,
                'type' => $this->organization->type,
                'code' => $this->organization->code,
            ] : null,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'organization_ids' => $this->organizationIds(),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
