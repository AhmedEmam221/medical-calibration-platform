<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CalibrationRequestResource;
use App\Models\CalibrationRequest;
use App\Services\CalibrationRequestService;
use App\Services\DashboardService;
use App\Support\CalibrationStatus;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EngineerTaskController extends ApiController
{
    public function __construct(private CalibrationRequestService $service)
    {
    }

    /**
     * GET /engineer/tasks
     * Engineers see requests they have ever been assigned to; admins see every request that has
     * at least one assignment (optionally filtered by engineer_id).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAsTask', CalibrationRequest::class);

        $filters = $this->validateFilters($request, [
            'status' => ['sometimes', 'string', Rule::in(CalibrationStatus::ALL)],
            'engineer_id' => ['sometimes', 'integer'],
            'scheduled_from' => ['sometimes', 'date'],
            'scheduled_to' => ['sometimes', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $user = $request->user();
        $query = CalibrationRequest::query()
            ->with(DashboardService::REQUEST_RELATIONS)
            ->whereHas('assignments');

        if ($user->isEngineer()) {
            $engineerId = (int) $user->id;
            $query->whereHas('assignments', fn ($q) => $q->where('engineer_id', $engineerId));
        } elseif (isset($filters['engineer_id'])) {
            $engineerId = (int) $filters['engineer_id'];
            $query->whereHas('assignments', fn ($q) => $q->where('engineer_id', $engineerId));
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['scheduled_from'])) {
            $query->whereDate('scheduled_date', '>=', Carbon::parse($filters['scheduled_from'])->toDateString());
        }
        if (isset($filters['scheduled_to'])) {
            $query->whereDate('scheduled_date', '<=', Carbon::parse($filters['scheduled_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderByDesc('id')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, CalibrationRequestResource::class, 'Engineer tasks retrieved.');
    }

    /** GET /engineer/tasks/{calibration_request} */
    public function show(CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('view', $calibrationRequest);

        $calibrationRequest = CalibrationRequest::with(DashboardService::REQUEST_RELATIONS)->findOrFail($calibrationRequest->id);

        return $this->respondResource(new CalibrationRequestResource($calibrationRequest), 'Engineer task retrieved.');
    }

    /** POST /engineer/tasks/{calibration_request}/start  (SCHEDULED -> IN_PROGRESS) */
    public function start(Request $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('start', $calibrationRequest);

        $this->service->startWork($calibrationRequest, $request->user());

        $calibrationRequest = CalibrationRequest::with(DashboardService::REQUEST_RELATIONS)->findOrFail($calibrationRequest->id);

        return $this->respondResource(new CalibrationRequestResource($calibrationRequest), 'Task started; calibration request moved to IN_PROGRESS.');
    }
}
