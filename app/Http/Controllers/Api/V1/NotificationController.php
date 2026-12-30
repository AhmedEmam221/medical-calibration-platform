<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends ApiController
{
    /** GET /notifications */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->validateFilters($request, [
            'unread' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        $query = Notification::query()->where('user_id', $user->id);

        if (! empty($filters['unread']) && (bool) $filters['unread']) {
            $query->whereNull('read_at');
        }

        $paginator = $query->orderByDesc('id')->paginate($this->perPage($request, 20))->withQueryString();

        $unreadCount = Notification::where('user_id', $user->id)->whereNull('read_at')->count();

        return $this->respondPaginated($paginator, NotificationResource::class, 'Notifications retrieved.', [
            'unread_count' => $unreadCount,
        ]);
    }

    /** POST /notifications/{notification}/read */
    public function markRead(Notification $notification): JsonResponse
    {
        $this->authorize('update', $notification);

        if ($notification->read_at === null) {
            $notification->read_at = now();
            $notification->save();
        }

        return $this->respondResource(new NotificationResource($notification), 'Notification marked as read.');
    }

    /** POST /notifications/read-all */
    public function markAllRead(Request $request): JsonResponse
    {
        $updated = Notification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return $this->respond(['updated' => $updated], 'All notifications marked as read.');
    }
}
