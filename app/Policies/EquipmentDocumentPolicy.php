<?php

namespace App\Policies;

use App\Models\EquipmentDocument;
use App\Models\User;
use App\Support\Roles;

class EquipmentDocumentPolicy
{
    public function view(User $user, EquipmentDocument $document): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isCustomer()) {
            return in_array((int) $document->equipment->organization_id, $user->organizationIds(), true);
        }

        if ($user->isEngineer()) {
            return $user->isAssignedToEquipment((int) $document->equipment_id);
        }

        return false;
    }

    public function delete(User $user, EquipmentDocument $document): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }
}
