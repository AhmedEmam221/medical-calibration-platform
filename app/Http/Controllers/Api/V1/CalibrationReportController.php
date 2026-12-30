<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\FinalApprovalRequest;
use App\Http\Requests\ReviewReportRequest;
use App\Http\Requests\StoreCalibrationReportRequest;
use App\Http\Requests\SubmitReportRequest;
use App\Http\Requests\UpdateReportDraftRequest;
use App\Http\Resources\CalibrationReportResource;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Services\CalibrationReportService;
use App\Services\DashboardService;
use App\Support\ReportResults;
use App\Support\ReportStatus;
use App\Support\ReviewDecision;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CalibrationReportController extends ApiController
{
    public function __construct(private CalibrationReportService $service)
    {
    }

    /** GET /reports */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', CalibrationReport::class);

        $filters = $this->validateFilters($request, [
            'status' => ['sometimes', 'string', Rule::in(ReportStatus::ALL)],
            'overall_result' => ['sometimes', 'string', Rule::in(ReportResults::ALL)],
            'equipment_id' => ['sometimes', 'integer'],
            'calibration_request_id' => ['sometimes', 'integer'],
            'engineer_id' => ['sometimes', 'integer'],
        ]);

        $query = CalibrationReport::query()->with(DashboardService::REPORT_RELATIONS);
        $user = $request->user();

        if ($user->isEngineer()) {
            $query->where('engineer_id', $user->id);
        } elseif ($user->isCustomer()) {
            $query->whereIn('status', ReportStatus::CUSTOMER_VISIBLE)
                ->whereHas('request', fn ($q) => $q->whereIn('organization_id', $user->organizationIds()));
        } elseif (isset($filters['engineer_id'])) {
            $query->where('engineer_id', (int) $filters['engineer_id']);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['overall_result'])) {
            $query->where('overall_result', $filters['overall_result']);
        }
        if (isset($filters['equipment_id'])) {
            $query->where('equipment_id', (int) $filters['equipment_id']);
        }
        if (isset($filters['calibration_request_id'])) {
            $query->where('calibration_request_id', (int) $filters['calibration_request_id']);
        }

        $paginator = $query->orderByDesc('id')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, CalibrationReportResource::class, 'Calibration reports retrieved.');
    }

    /**
     * GET /reports/pending-review?stage=technical|final
     *
     *  technical queue: SUBMITTED / UNDER_TECHNICAL_REVIEW (reports not authored by the caller)
     *  final queue:     TECHNICALLY_APPROVED (not technically approved by the caller)
     *
     * Default stage: technical_reviewer -> technical, final_approver -> final, admin -> both.
     */
    public function pendingReview(Request $request): JsonResponse
    {
        $this->authorize('viewPendingReview', CalibrationReport::class);

        $filters = $this->validateFilters($request, [
            'stage' => ['sometimes', 'string', Rule::in(['technical', 'final'])],
        ]);

        $user = $request->user();

        if (isset($filters['stage'])) {
            $stages = [$filters['stage']];
        } elseif ($user->hasRole(Roles::TECHNICAL_REVIEWER)) {
            $stages = ['technical'];
        } elseif ($user->hasRole(Roles::FINAL_APPROVER)) {
            $stages = ['final'];
        } else {
            $stages = ['technical', 'final'];
        }

        $query = CalibrationReport::query()
            ->with(DashboardService::REPORT_RELATIONS)
            ->where(function ($outer) use ($stages, $user) {
                if (in_array('technical', $stages, true)) {
                    $outer->orWhere(function ($q) use ($user) {
                        $q->whereIn('status', [ReportStatus::SUBMITTED, ReportStatus::UNDER_TECHNICAL_REVIEW])
                            ->where('engineer_id', '!=', $user->id);
                    });
                }

                if (in_array('final', $stages, true)) {
                    $outer->orWhere(function ($q) use ($user) {
                        $q->where('status', ReportStatus::TECHNICALLY_APPROVED)
                            ->where(function ($inner) use ($user) {
                                $inner->whereNull('technically_approved_by_id')
                                    ->orWhere('technically_approved_by_id', '!=', $user->id);
                            });
                    });
                }
            });

        $paginator = $query->orderBy('id')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated(
            $paginator,
            CalibrationReportResource::class,
            'Pending review reports retrieved.',
            ['stages' => $stages]
        );
    }

    /** POST /calibration-requests/{calibration_request}/reports */
    public function store(StoreCalibrationReportRequest $request, CalibrationRequest $calibrationRequest): JsonResponse
    {
        $this->authorize('create', [CalibrationReport::class, $calibrationRequest]);

        $report = $this->service->createReport($calibrationRequest, $request->user(), $request->validated());
        $report = $this->loadReport($report->id);

        return $this->respondResource(new CalibrationReportResource($report), 'Draft calibration report created.', 201);
    }

    /** GET /reports/{report} */
    public function show(CalibrationReport $report): JsonResponse
    {
        $this->authorize('view', $report);

        $report = $this->loadReport($report->id);

        return $this->respondResource(new CalibrationReportResource($report), 'Calibration report retrieved.');
    }

    /** PUT|PATCH /reports/{report}/draft */
    public function updateDraft(UpdateReportDraftRequest $request, CalibrationReport $report): JsonResponse
    {
        $this->authorize('updateDraft', $report);

        $validated = $request->validated();
        $expectedUpdatedAt = $validated['expected_updated_at'] ?? null;
        unset($validated['expected_updated_at']);

        $report = $this->service->updateDraft($report, $request->user(), $validated, $expectedUpdatedAt);
        $report = $this->loadReport($report->id);

        return $this->respondResource(new CalibrationReportResource($report), 'Draft saved.');
    }

    /** POST /reports/{report}/submit */
    public function submit(SubmitReportRequest $request, CalibrationReport $report): JsonResponse
    {
        $this->authorize('submit', $report);

        $validated = $request->validated();

        [$report, $replayed] = $this->service->submit(
            $report,
            $request->user(),
            $validated['idempotency_key'] ?? null,
            $validated['expected_updated_at'] ?? null
        );

        $report = $this->loadReport($report->id);
        $message = $replayed
            ? 'Report submission was already processed (idempotent replay).'
            : 'Report submitted for technical review.';

        return $this->respondResource(
            new CalibrationReportResource($report),
            $message,
            200,
            ['idempotent_replay' => $replayed]
        );
    }

    /** POST /reports/{report}/start-review  (SUBMITTED -> UNDER_TECHNICAL_REVIEW) */
    public function startReview(Request $request, CalibrationReport $report): JsonResponse
    {
        $this->authorize('startReview', $report);

        [$report, $replayed] = $this->service->startReview($report, $request->user());

        $report = $this->loadReport($report->id);
        $message = $replayed
            ? 'Technical review is already in progress for this report.'
            : 'Technical review started.';

        return $this->respondResource(
            new CalibrationReportResource($report),
            $message,
            200,
            ['idempotent_replay' => $replayed]
        );
    }

    /** POST /reports/{report}/review  (technical review decision) */
    public function review(ReviewReportRequest $request, CalibrationReport $report): JsonResponse
    {
        $this->authorize('review', $report);

        $validated = $request->validated();

        $this->service->reviewTechnical(
            $report,
            $request->user(),
            $validated['decision'],
            $validated['comments'] ?? null
        );

        $report = $this->loadReport($report->id);
        $message = $validated['decision'] === ReviewDecision::ACTION_APPROVE
            ? 'Report technically approved.'
            : 'Report returned for correction.';

        return $this->respondResource(new CalibrationReportResource($report), $message);
    }

    /** POST /reports/{report}/final-approval */
    public function finalApproval(FinalApprovalRequest $request, CalibrationReport $report): JsonResponse
    {
        $this->authorize('finalApproval', $report);

        $validated = $request->validated();

        $this->service->finalApproval(
            $report,
            $request->user(),
            $validated['decision'],
            $validated['comments'] ?? null
        );

        $report = $this->loadReport($report->id);
        $message = $validated['decision'] === ReviewDecision::ACTION_APPROVE
            ? 'Report finally approved and certificate issued.'
            : 'Report returned for correction at final approval.';

        return $this->respondResource(new CalibrationReportResource($report), $message);
    }

    private function loadReport(int $id): CalibrationReport
    {
        return CalibrationReport::with(DashboardService::REPORT_RELATIONS)->findOrFail($id);
    }
}
