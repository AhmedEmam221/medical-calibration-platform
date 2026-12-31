<?php

namespace App\Policies;

use App\Models\User;
use App\Support\Roles;

class UserPolicy
{
    /**
     * Listing engineers is limited to the roles that manage engineer assignments.
     * There is no general user directory: EngineerController only returns field_engineer users.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }
}
