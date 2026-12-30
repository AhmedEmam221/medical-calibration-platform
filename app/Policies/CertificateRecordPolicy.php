<?php

namespace App\Policies;

use App\Models\CertificateRecord;
use App\Models\User;

class CertificateRecordPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CertificateRecord $certificate): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->isCustomer()) {
            return in_array((int) $certificate->organization_id, $user->organizationIds(), true);
        }

        if ($user->isEngineer()) {
            return $user->isAssignedToRequest((int) $certificate->calibration_request_id);
        }

        return false;
    }

    public function download(User $user, CertificateRecord $certificate): bool
    {
        return $this->view($user, $certificate);
    }
}
