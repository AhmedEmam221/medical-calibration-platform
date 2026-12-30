<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportReviewResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'calibration_report_id' => $this->calibration_report_id,
            'calibration_report_version_id' => $this->calibration_report_version_id,
            'stage' => $this->stage,
            'decision' => $this->decision,
            'comments' => $this->comments,
            'reviewer' => $this->userSummary($this->reviewer),
            'started_at' => $this->started_at ? $this->started_at->toJSON() : null,
            'decided_at' => $this->decided_at ? $this->decided_at->toJSON() : null,
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
