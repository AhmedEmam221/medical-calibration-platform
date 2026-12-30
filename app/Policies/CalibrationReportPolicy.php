<?php

namespace App\Policies;

use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\User;
use App\Support\ReportStatus;
use App\Support\Roles;

class CalibrationReportPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CalibrationReport $report): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isEngineer()) {
            return (int) $report->engineer_id === (int) $user->id;
        }

        if ($user->isCustomer()) {
            $request = $report->request;

            return $request !== null
                && in_array((int) $request->organization_id, $user->organizationIds(), true)
                && in_array($report->status, ReportStatus::CUSTOMER_VISIBLE, true);
        }

        return false;
    }

    /**
     * Called as: $this->authorize('create', [CalibrationReport::class, $calibrationRequest])
     */
    public function create(User $user, CalibrationRequest $request): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isEngineer() && $user->isActiveAssignee((int) $request->id);
    }

    /** Only the author engineer may edit the working draft. */
    public function updateDraft(User $user, CalibrationReport $report): bool
    {
        return (int) $report->engineer_id === (int) $user->id;
    }

    /** Only the author engineer may submit. */
    public function submit(User $user, CalibrationReport $report): bool
    {
        return (int) $report->engineer_id === (int) $user->id;
    }

    /** Technical reviewers and admins. Self-review is rejected in the service (SELF_APPROVAL_FORBIDDEN). */
    public function startReview(User $user, CalibrationReport $report): bool
    {
        return $user->hasRole(Roles::TECHNICAL_REVIEWER, Roles::ADMIN);
    }

    public function review(User $user, CalibrationReport $report): bool
    {
        return $user->hasRole(Roles::TECHNICAL_REVIEWER, Roles::ADMIN);
    }

    /** Final approvers and admins. Separation of duties is enforced in the service. */
    public function finalApproval(User $user, CalibrationReport $report): bool
    {
        return $user->hasRole(Roles::FINAL_APPROVER, Roles::ADMIN);
    }

    public function viewPendingReview(User $user): bool
    {
        return $user->hasRole(Roles::TECHNICAL_REVIEWER, Roles::FINAL_APPROVER, Roles::ADMIN);
    }
}
