<?php

namespace App\Http\Resources;

use App\Support\EquipmentStatus;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentResource extends JsonResource
{
    public function toArray($request): array
    {
        $due = $this->next_calibration_due_date;
        $isRetired = $this->equipment_operational_status === EquipmentStatus::RETIRED;
        $overdue = $due !== null && ! $isRetired && $due->copy()->startOfDay()->lt(now()->startOfDay());

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'branch_id' => $this->branch_id,
            'category_id' => $this->category_id,
            'organization' => $this->organization ? [
                'id' => $this->organization->id,
                'name' => $this->organization->name,
                'type' => $this->organization->type,
            ] : null,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
                'code' => $this->branch->code,
                'city' => $this->branch->city,
            ] : null,
            'category' => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ] : null,
            'name' => $this->name,
            'manufacturer' => $this->manufacturer,
            'model' => $this->model,
            'serial_number' => $this->serial_number,
            'asset_tag' => $this->asset_tag,
            'calibration_interval_months' => (int) $this->calibration_interval_months,
            'last_calibration_date' => $this->last_calibration_date ? $this->last_calibration_date->format('Y-m-d') : null,
            'next_calibration_due_date' => $due ? $due->format('Y-m-d') : null,
            'equipment_operational_status' => $this->equipment_operational_status,
            'notes' => $this->notes,
            'is_calibration_overdue' => $overdue,
            'days_until_due' => $due ? (int) now()->startOfDay()->diffInDays($due->copy()->startOfDay(), false) : null,
            'documents_count' => (int) ($this->documents_count ?? 0),
            'documents' => EquipmentDocumentResource::collection($this->whenLoaded('documents')),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
