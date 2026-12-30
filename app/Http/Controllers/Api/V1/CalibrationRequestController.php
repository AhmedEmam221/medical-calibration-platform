<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\AssignEngineerRequest;
use App\Http\Requests\CancelCalibrationRequestRequest;
use App\Http\Requests\ScheduleCalibrationRequestRequest;
use App\Http\Requests\StoreCalibrationRequestRequest;
use App\Http\Resources\CalibrationRequestResource;
use App\Models\CalibrationRequest;
use App\Services\CalibrationRequestService;
use App\Services\DashboardService;
use App\Support\CalibrationStatus;
use App\Support\RequestPriority;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CalibrationRequestController extends ApiController
{
    public function __construct(private CalibrationRequestService $service)
    {
    }

    /** GET /calibration-requests */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', CalibrationRequest::class);

        $filters = $this->validateFilters($request, [
            'status' => ['sometimes', 'string', Rule::in(CalibrationStatus::ALL)],
            'priority' => ['sometimes', 'string', Rule::in(RequestPriority::ALL)],
            'organization_id' => ['sometimes', 'integer'],
            'branch_id' => ['sometimes', 'integer'],
            'scheduled_from' => ['sometimes', 'date'],
            'scheduled_to' => ['sometimes', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = CalibrationRequest::query()->with(DashboardService::REQUEST_RELATIONS);
        $user = $request->user();

        if ($user->isCustomer()) {
            $query->whereIn('organization_id', $user->organizationIds());
        } elseif ($user->isEngineer()) {
            $query->whereHas('assignments', fn ($q) => $q->where('engineer_id', $user->id));
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        if (isset($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }
        if (isset($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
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

        return $this->respondPaginated($paginator, CalibrationRequestResource::class, 'Calibration requests retrieved.');
    }

    /** POST /calibration-requests */
    public function store(StoreCalibrationRequestRequest $request): JsonResponse
    {
        $this->authorize('create', CalibrationRequest::class);

        $calibrationRequest = $this->service->create($request->user(), $request->validated());
        $calibrationRequest = $this->loadRequest($calibrationRequest->id);

        return $this->respondResource(new CalibrationRequestResource($calibrationRequest), 'Calibration request created.', 201);
    }

    /** GET /calibration-requests/{calibration_request} */
    public function show(CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('view', $calibrationRequest);

        $calibrationRequest = $this->loadRequest($calibrationRequest->id);

        return $this->respondResource(new CalibrationRequestResource($calibrationRequest), 'Calibration request retrieved.');
    }

    /** POST /calibration-requests/{calibration_request}/acknowledge  (NEW -> UNDER_REVIEW) */
    public function acknowledge(Request $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('acknowledge', $calibrationRequest);

        $this->service->acknowledge($calibrationRequest, $request->user());

        return $this->respondResource(
            new CalibrationRequestResource($this->loadRequest($calibrationRequest->id)),
            'Calibration request acknowledged and moved to UNDER_REVIEW.'
        );
    }

    /** POST /calibration-requests/{calibration_request}/schedule  (UNDER_REVIEW -> SCHEDULED, or reschedule) */
    public function schedule(ScheduleCalibrationRequestRequest $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('schedule', $calibrationRequest);

        $this->service->schedule($calibrationRequest, $request->user(), $request->validated());

        return $this->respondResource(
            new CalibrationRequestResource($this->loadRequest($calibrationRequest->id)),
            'Calibration request scheduled.'
        );
    }

    /** POST /calibration-requests/{calibration_request}/assign-engineer  (SCHEDULED only) */
    public function assignEngineer(AssignEngineerRequest $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('assignEngineer', $calibrationRequest);

        $validated = $request->validated();

        $this->service->assignEngineer(
            $calibrationRequest,
            $request->user(),
            (int) $validated['engineer_id'],
            $validated['notes'] ?? null
        );

        return $this->respondResource(
            new CalibrationRequestResource($this->loadRequest($calibrationRequest->id)),
            'Engineer assigned to calibration request.'
        );
    }

    /** POST /calibration-requests/{calibration_request}/cancel */
    public function cancel(CancelCalibrationRequestRequest $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('cancel', $calibrationRequest);

        $this->service->cancel($calibrationRequest, $request->user(), $request->validated()['cancellation_reason']);

        return $this->respondResource(
            new CalibrationRequestResource($this->loadRequest($calibrationRequest->id)),
            'Calibration request cancelled.'
        );
    }

    private function loadRequest(int $id): CalibrationRequest
    {
        return CalibrationRequest::with(DashboardService::REQUEST_RELATIONS)->findOrFail($id);
    }
}
