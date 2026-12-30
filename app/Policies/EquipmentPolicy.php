<?php

namespace App\Policies;

use App\Models\Equipment;
use App\Models\User;
use App\Support\Roles;

class EquipmentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Equipment $equipment): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isCustomer()) {
            return in_array((int) $equipment->organization_id, $user->organizationIds(), true);
        }

        if ($user->isEngineer()) {
            return $user->isAssignedToEquipment((int) $equipment->id);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function update(User $user, Equipment $equipment): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    /** Uploading documents: operations/admin or the engineer assigned to the equipment. */
    public function uploadDocument(User $user, Equipment $equipment): bool
    {
        if ($user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE)) {
            return true;
        }

        return $user->isEngineer() && $user->isAssignedToEquipment((int) $equipment->id);
    }
}
