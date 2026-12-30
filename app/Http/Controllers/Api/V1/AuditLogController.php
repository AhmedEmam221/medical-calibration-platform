<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends ApiController
{
    /** GET /audit-logs — admin only */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AuditLog::class);

        $filters = $this->validateFilters($request, [
            'action' => ['sometimes', 'nullable', 'string', 'max:80'],
            'user_id' => ['sometimes', 'integer'],
            'auditable_type' => ['sometimes', 'nullable', 'string', 'max:191'],
            'auditable_id' => ['sometimes', 'integer'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = AuditLog::query()->with('user');

        if (! empty($filters['action'])) {
            $action = $filters['action'];
            // Exact match, or prefix match when the value ends with "*" (e.g. "report.*").
            if (substr($action, -1) === '*') {
                $query->where('action', 'like', substr($action, 0, -1).'%');
            } else {
                $query->where('action', $action);
            }
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['auditable_type'])) {
            $type = $filters['auditable_type'];
            // Accept either a short model name ("CalibrationReport") or a fully-qualified class name.
            if (strpos($type, '\\') === false) {
                $type = 'App\\Models\\'.$type;
            }
            $query->where('auditable_type', $type);
        }
        if (isset($filters['auditable_id'])) {
            $query->where('auditable_id', (int) $filters['auditable_id']);
        }
        if (isset($filters['date_from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (isset($filters['date_to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where('description', 'like', "%{$search}%");
        }

        $paginator = $query->orderByDesc('id')->paginate($this->perPage($request, 20))->withQueryString();

        return $this->respondPaginated($paginator, AuditLogResource::class, 'Audit logs retrieved.');
    }
}
