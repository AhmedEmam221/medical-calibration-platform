<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use App\Support\ReportStatus;
use App\Support\Roles;
use Illuminate\Http\Resources\Json\JsonResource;

class CalibrationReportResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        $user = $request->user();
        $isAuthor = $user && (int) $user->id === (int) $this->engineer_id;
        $currentVersion = $this->currentVersion;
        $editable = in_array($this->status, ReportStatus::EDITABLE, true);

        $versions = $this->relationLoaded('versions')
            ? $this->versions
            : $this->versions()->with(['measurements', 'createdBy'])->get();

        $reviews = $this->relationLoaded('reviews')
            ? $this->reviews
            : $this->reviews()->with('reviewer')->get();

        $isTechnicalReviewer = $user && $user->hasRole(Roles::TECHNICAL_REVIEWER, Roles::ADMIN);
        $isFinalApprover = $user && $user->hasRole(Roles::FINAL_APPROVER, Roles::ADMIN);

        return [
            'id' => $this->id,
            'calibration_request_id' => $this->calibration_request_id,
            'request' => $this->request ? [
                'id' => $this->request->id,
                'request_number' => $this->request->request_number,
                'status' => $this->request->status,
                'organization_id' => $this->request->organization_id,
                'branch_id' => $this->request->branch_id,
                'organization' => $this->organizationSummary($this->request->organization),
                'branch' => $this->branchSummary($this->request->branch),
            ] : null,
            'equipment_id' => $this->equipment_id,
            'equipment' => $this->equipmentSummary($this->equipment),
            'engineer_id' => $this->engineer_id,
            'engineer' => $this->userSummary($this->engineer),
            'status' => $this->status,
            'overall_result' => $this->overall_result,
            'calibration_date' => $this->calibration_date ? $this->calibration_date->format('Y-m-d') : null,
            'next_due_date' => $this->next_due_date ? $this->next_due_date->format('Y-m-d') : null,
            'current_version_id' => $this->current_version_id,
            'current_version' => $currentVersion ? new CalibrationReportVersionResource($currentVersion) : null,
            'versions' => CalibrationReportVersionResource::collection($versions)->resolve(),
            'submission_count' => (int) $this->submission_count,
            'submitted_at' => $this->submitted_at ? $this->submitted_at->toJSON() : null,
            'last_submitted_at' => $this->last_submitted_at ? $this->last_submitted_at->toJSON() : null,
            'technically_approved_at' => $this->technically_approved_at ? $this->technically_approved_at->toJSON() : null,
            'technically_approved_by' => $this->userSummary($this->technicallyApprovedBy),
            'final_approved_at' => $this->final_approved_at ? $this->final_approved_at->toJSON() : null,
            'final_approved_by' => $this->userSummary($this->finalApprovedBy),
            'certificate' => $this->certificate ? (new CertificateRecordResource($this->certificate))->resolve() : null,
            'reviews' => ReportReviewResource::collection($reviews)->resolve(),
            'permissions' => [
                'can_edit' => $isAuthor && $editable,
                'can_submit' => $isAuthor && $editable && $currentVersion !== null && ! $currentVersion->is_submitted,
                'can_start_review' => ! $isAuthor && $isTechnicalReviewer && $this->status === ReportStatus::SUBMITTED,
                'can_review' => ! $isAuthor && $isTechnicalReviewer && $this->status === ReportStatus::UNDER_TECHNICAL_REVIEW,
                'can_final_approve' => ! $isAuthor
                    && $isFinalApprover
                    && $this->status === ReportStatus::TECHNICALLY_APPROVED
                    && (int) $this->technically_approved_by_id !== (int) ($user ? $user->id : 0),
            ],
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
