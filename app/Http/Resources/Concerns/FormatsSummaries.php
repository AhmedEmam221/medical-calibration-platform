<?php

namespace App\Http\Resources\Concerns;

trait FormatsSummaries
{
    protected function userSummary($user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $user->phone,
        ];
    }

    protected function organizationSummary($organization): ?array
    {
        if (! $organization) {
            return null;
        }

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'type' => $organization->type,
            'code' => $organization->code,
        ];
    }

    protected function branchSummary($branch): ?array
    {
        if (! $branch) {
            return null;
        }

        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'code' => $branch->code,
            'city' => $branch->city,
        ];
    }

    protected function equipmentSummary($equipment): ?array
    {
        if (! $equipment) {
            return null;
        }

        return [
            'id' => $equipment->id,
            'organization_id' => $equipment->organization_id,
            'branch_id' => $equipment->branch_id,
            'category_id' => $equipment->category_id,
            'name' => $equipment->name,
            'manufacturer' => $equipment->manufacturer,
            'model' => $equipment->model,
            'serial_number' => $equipment->serial_number,
            'asset_tag' => $equipment->asset_tag,
            'calibration_interval_months' => $equipment->calibration_interval_months,
            'last_calibration_date' => $equipment->last_calibration_date ? $equipment->last_calibration_date->format('Y-m-d') : null,
            'next_calibration_due_date' => $equipment->next_calibration_due_date ? $equipment->next_calibration_due_date->format('Y-m-d') : null,
            'equipment_operational_status' => $equipment->equipment_operational_status,
        ];
    }

    protected function requestSummary($request): ?array
    {
        if (! $request) {
            return null;
        }

        return [
            'id' => $request->id,
            'request_number' => $request->request_number,
            'status' => $request->status,
            'organization_id' => $request->organization_id,
            'branch_id' => $request->branch_id,
        ];
    }

    protected function certificateSummary($certificate): ?array
    {
        if (! $certificate) {
            return null;
        }

        return [
            'id' => $certificate->id,
            'certificate_number' => $certificate->certificate_number,
            'status' => $certificate->status,
            'issued_at' => $certificate->issued_at ? $certificate->issued_at->toJSON() : null,
            'equipment_id' => $certificate->equipment_id,
        ];
    }

    protected function reportSummary($report): array
    {
        return [
            'id' => $report->id,
            'equipment_id' => $report->equipment_id,
            'engineer_id' => $report->engineer_id,
            'status' => $report->status,
            'overall_result' => $report->overall_result,
            'calibration_date' => $report->calibration_date ? $report->calibration_date->format('Y-m-d') : null,
            'next_due_date' => $report->next_due_date ? $report->next_due_date->format('Y-m-d') : null,
            'current_version_number' => $report->currentVersion ? $report->currentVersion->version_number : null,
            'certificate' => $this->certificateSummary($report->certificate),
            'updated_at' => $report->updated_at ? $report->updated_at->toJSON() : null,
        ];
    }

    protected function timeHHMM($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 5);
    }
}
