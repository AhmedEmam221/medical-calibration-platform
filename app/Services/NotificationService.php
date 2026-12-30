<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Support\Roles;

/**
 * In-app notifications (polled by the React dashboard and Flutter app).
 * A push/email channel can be layered on later without touching callers.
 */
class NotificationService
{
    public function notify(User $user, string $type, string $title, string $body, array $data = []): ?Notification
    {
        if (! $user->is_active) {
            return null;
        }

        return Notification::create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => empty($data) ? null : $data,
        ]);
    }

    /**
     * @param  array<int, string>  $roles
     */
    public function notifyRoles(array $roles, string $type, string $title, string $body, array $data = [], ?int $exceptUserId = null): void
    {
        $query = User::whereIn('role', $roles)->where('is_active', true);

        if ($exceptUserId) {
            $query->where('id', '!=', $exceptUserId);
        }

        foreach ($query->get() as $user) {
            $this->notify($user, $type, $title, $body, $data);
        }
    }

    /**
     * Notifies every active customer user belonging to the organization.
     */
    public function notifyOrganizationCustomers(int $organizationId, string $type, string $title, string $body, array $data = [], ?int $exceptUserId = null): void
    {
        $query = User::where('organization_id', $organizationId)
            ->where('role', Roles::CUSTOMER)
            ->where('is_active', true);

        if ($exceptUserId) {
            $query->where('id', '!=', $exceptUserId);
        }

        foreach ($query->get() as $user) {
            $this->notify($user, $type, $title, $body, $data);
        }
    }
}
