<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;
use App\Support\Roles;

class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Branch $branch): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isCustomer()) {
            return in_array((int) $branch->organization_id, $user->organizationIds(), true);
        }

        if ($user->isEngineer()) {
            return $user->isAssignedToBranch((int) $branch->id);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function update(User $user, Branch $branch): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }
}
