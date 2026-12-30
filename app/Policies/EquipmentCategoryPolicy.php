<?php

namespace App\Policies;

use App\Models\EquipmentCategory;
use App\Models\User;
use App\Support\Roles;

class EquipmentCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }

    public function update(User $user, EquipmentCategory $category): bool
    {
        return $user->hasRole(Roles::ADMIN, Roles::CUSTOMER_SERVICE);
    }
}
