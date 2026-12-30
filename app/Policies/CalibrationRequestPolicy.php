<?php

namespace App\Policies;

use App\Models\CalibrationRequest;
use App\Models\User;
use App\Support\Roles;

class CalibrationRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CalibrationRequest $request): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isCustomer()) {
            return in_array((int) $request->organization_id, $user->organizationIds(), true);
        }

        if ($user->isEngineer()) {
            return $user->isAssignedToRequest((int) $request->id);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE, Roles::CUSTOMER);
    }

    public function acknowledge(User $user, CalibrationRequest $request): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function schedule(User $user, CalibrationRequest $request): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function assignEngineer(User $user, CalibrationRequest $request): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    /**
     * Who may attempt cancellation. Status rules are enforced in CalibrationRequestService
     * (409 INVALID_STATE_TRANSITION) so clients get a precise error.
     */
    public function cancel(User $user, CalibrationRequest $request): bool
    {
        if ($user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE)) {
            return true;
        }

        return $user->isCustomer() && in_array((int) $request->organization_id, $user->organizationIds(), true);
    }

    /** Start work on a scheduled task (assigned engineer or admin). */
    public function start(User $user, CalibrationRequest $request): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isEngineer() && $user->isActiveAssignee((int) $request->id);
    }

    /** Engineer task list/details: field engineers and admins only. */
    public function viewAsTask(User $user): bool
    {
        return $user->hasRole(Roles::FIELD_ENGINEER, Roles::ADMIN);
    }
}
