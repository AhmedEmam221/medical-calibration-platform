<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use Illuminate\Http\Resources\Json\JsonResource;

class CalibrationReportVersionResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'calibration_report_id' => $this->calibration_report_id,
            'version_number' => $this->version_number,
            'is_submitted' => (bool) $this->is_submitted,
            'submitted_at' => $this->submitted_at ? $this->submitted_at->toJSON() : null,
            'created_by' => $this->userSummary($this->createdBy),
            'calibration_date' => $this->calibration_date ? $this->calibration_date->format('Y-m-d') : null,
            'next_due_date' => $this->next_due_date ? $this->next_due_date->format('Y-m-d') : null,
            'overall_result' => $this->overall_result,
            'summary' => $this->summary,
            'environmental_conditions' => $this->environmental_conditions,
            'standards_used' => $this->standards_used,
            'measurements' => CalibrationMeasurementResource::collection($this->measurements)->resolve(),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
