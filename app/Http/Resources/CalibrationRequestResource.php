<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use App\Support\ReportStatus;
use Illuminate\Http\Resources\Json\JsonResource;

class CalibrationRequestResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        $user = $request->user();
        $isCustomer = $user && $user->isCustomer();

        $items = $this->relationLoaded('items') ? $this->items : $this->items()->with('equipment')->get();

        $reports = ($this->relationLoaded('reports') ? $this->reports : $this->reports()->with(['currentVersion', 'certificate'])->get())
            ->filter(fn ($report) => ! $isCustomer || in_array($report->status, ReportStatus::CUSTOMER_VISIBLE, true))
            ->values();

        $appointment = $this->relationLoaded('appointment')
            ? $this->appointment
            : $this->appointment()->first();

        $assignment = $this->relationLoaded('activeAssignment')
            ? $this->activeAssignment
            : $this->activeAssignment()->with('engineer')->first();

        $certificates = $this->relationLoaded('certificates')
            ? $this->certificates
            : $this->certificates()->get();

        return [
            'id' => $this->id,
            'request_number' => $this->request_number,
            'organization_id' => $this->organization_id,
            'organization' => $this->organizationSummary($this->organization),
            'branch_id' => $this->branch_id,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
                'code' => $this->branch->code,
                'city' => $this->branch->city,
                'address' => $this->branch->address,
                'phone' => $this->branch->phone,
            ] : null,
            'requested_by' => $this->userSummary($this->requestedBy),
            'description' => $this->description,
            'priority' => $this->priority,
            'status' => $this->status,
            'scheduled_date' => $this->scheduled_date ? $this->scheduled_date->format('Y-m-d') : null,
            'appointment' => $appointment ? [
                'id' => $appointment->id,
                'scheduled_date' => $appointment->scheduled_date ? $appointment->scheduled_date->format('Y-m-d') : null,
                'start_time' => $this->timeHHMM($appointment->start_time),
                'end_time' => $this->timeHHMM($appointment->end_time),
                'location' => $appointment->location,
                'status' => $appointment->status,
                'notes' => $appointment->notes,
            ] : null,
            'active_assignment' => $assignment ? [
                'id' => $assignment->id,
                'engineer' => $this->userSummary($assignment->engineer),
                'assigned_at' => $assignment->assigned_at ? $assignment->assigned_at->toJSON() : null,
                'notes' => $assignment->notes,
            ] : null,
            'acknowledged_at' => $this->acknowledged_at ? $this->acknowledged_at->toJSON() : null,
            'acknowledged_by' => $this->userSummary($this->acknowledgedBy),
            'work_started_at' => $this->work_started_at ? $this->work_started_at->toJSON() : null,
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at ? $this->cancelled_at->toJSON() : null,
            'cancelled_by' => $this->userSummary($this->cancelledBy),
            'items_count' => $items->count(),
            'items' => $items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'equipment_id' => $item->equipment_id,
                    'notes' => $item->notes,
                    'equipment' => $item->equipment ? array_merge($this->equipmentSummary($item->equipment), [
                        'notes' => $item->equipment->notes,
                    ]) : null,
                ];
            })->values()->all(),
            'reports' => $reports->map(fn ($report) => $this->reportSummary($report))->values()->all(),
            'certificates' => $certificates->map(fn ($certificate) => $this->certificateSummary($certificate))->values()->all(),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
