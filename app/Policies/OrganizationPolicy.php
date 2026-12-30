<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use App\Support\Roles;

class OrganizationPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            Roles::ADMIN,
            Roles::CUSTOMER_SERVICE,
            Roles::TECHNICAL_REVIEWER,
            Roles::FINAL_APPROVER,
            Roles::CUSTOMER,
        ], true);
    }

    public function view(User $user, Organization $organization): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        return $user->isCustomer() && in_array((int) $organization->id, $user->organizationIds(), true);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function update(User $user, Organization $organization): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }
}
