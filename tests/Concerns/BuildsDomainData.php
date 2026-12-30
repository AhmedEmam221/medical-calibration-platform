<?php

namespace Tests\Concerns;

use App\Models\Branch;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\CalibrationReportService;
use App\Services\CalibrationRequestService;
use App\Support\EquipmentStatus;
use App\Support\ReportResults;
use App\Support\ReviewDecision;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait BuildsDomainData
{
    protected function makeCompany(array $attributes = []): Organization
    {
        return Organization::factory()->calibrationCompany()->create($attributes);
    }

    protected function makeCustomerOrg(array $attributes = []): Organization
    {
        return Organization::factory()->customer()->create($attributes);
    }

    protected function makeBranch(Organization $organization, array $attributes = []): Branch
    {
        return Branch::factory()->create(array_merge(['organization_id' => $organization->id], $attributes));
    }

    protected function makeCategory(array $attributes = []): EquipmentCategory
    {
        return EquipmentCategory::factory()->create($attributes);
    }

    protected function makeEquipment(Organization $organization, Branch $branch, array $attributes = []): Equipment
    {
        return Equipment::factory()->create(array_merge([
            'organization_id' => $organization->id,
            'branch_id' => $branch->id,
            'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
        ], $attributes));
    }

    protected function makeAdmin(array $attributes = []): User
    {
        return User::factory()->admin()->create($attributes);
    }

    protected function makeOps(array $attributes = []): User
    {
        return User::factory()->customerService()->create($attributes);
    }

    protected function makeEngineer(array $attributes = []): User
    {
        return User::factory()->engineer()->create($attributes);
    }

    protected function makeReviewer(array $attributes = []): User
    {
        return User::factory()->technicalReviewer()->create($attributes);
    }

    protected function makeApprover(array $attributes = []): User
    {
        return User::factory()->finalApprover()->create($attributes);
    }

    protected function makeCustomer(Organization $organization, ?Branch $branch = null, array $attributes = []): User
    {
        return User::factory()->customer()->create(array_merge([
            'organization_id' => $organization->id,
            'branch_id' => $branch ? $branch->id : null,
        ], $attributes));
    }

    protected function requestService(): CalibrationRequestService
    {
        return app(CalibrationRequestService::class);
    }

    protected function reportService(): CalibrationReportService
    {
        return app(CalibrationReportService::class);
    }

    /**
     * Creates a calibration request through the real service (customer requesters may omit organization_id).
     */
    protected function makeRequest(User $actor, Branch $branch, array $equipment, array $overrides = []): CalibrationRequest
    {
        $equipmentIds = array_map(fn (Equipment $item) => $item->id, $equipment);

        $data = array_merge([
            'organization_id' => $branch->organization_id,
            'branch_id' => $branch->id,
            'description' => 'Test calibration request.',
            'priority' => 'NORMAL',
            'equipment_ids' => $equipmentIds,
        ], $overrides);

        return $this->requestService()->create($actor, $data);
    }

    /**
     * NEW -> UNDER_REVIEW -> SCHEDULED (+ engineer assigned) -> IN_PROGRESS.
     */
    protected function makeInProgressRequest(User $ops, User $engineer, Branch $branch, array $equipment, ?User $requester = null): CalibrationRequest
    {
        $request = $this->makeRequest($requester ?? $ops, $branch, $equipment);
        $service = $this->requestService();

        $service->acknowledge($request, $ops);
        $service->schedule($request, $ops, [
            'scheduled_date' => Carbon::today()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'location' => 'Biomedical Workshop',
        ]);
        $service->assignEngineer($request, $ops, $engineer->id);
        $service->startWork($request->fresh(), $engineer);

        return $request->fresh();
    }

    /**
     * Request in SCHEDULED status with an engineer assigned.
     */
    protected function makeScheduledRequest(User $ops, User $engineer, Branch $branch, array $equipment): CalibrationRequest
    {
        $request = $this->makeRequest($ops, $branch, $equipment);
        $service = $this->requestService();

        $service->acknowledge($request, $ops);
        $service->schedule($request, $ops, [
            'scheduled_date' => Carbon::today()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'location' => 'Biomedical Workshop',
        ]);
        $service->assignEngineer($request, $ops, $engineer->id);

        return $request->fresh();
    }

    protected function reportPayload(Equipment $equipment, array $overrides = []): array
    {
        return array_merge([
            'equipment_id' => $equipment->id,
            'calibration_date' => Carbon::today()->toDateString(),
            'next_due_date' => Carbon::today()->addYear()->toDateString(),
            'overall_result' => ReportResults::PASS,
            'summary' => 'All measured parameters were within the manufacturer tolerance.',
            'environmental_conditions' => ['temperature_c' => 22.0, 'humidity_percent' => 48],
            'standards_used' => [
                ['name' => 'Fluke Biomedical ESA620', 'certificate_number' => 'STD-001', 'valid_until' => Carbon::today()->addMonths(6)->toDateString()],
            ],
            'measurements' => [
                ['parameter_name' => 'Output power', 'unit' => 'W', 'reference_value' => 100, 'measured_value' => 99.5, 'tolerance_min' => 95, 'tolerance_max' => 105],
                ['parameter_name' => 'Leakage current', 'unit' => 'uA', 'reference_value' => 10, 'measured_value' => 8.2, 'tolerance_min' => 0, 'tolerance_max' => 50],
            ],
        ], $overrides);
    }

    /**
     * Creates a draft report through the service (requires an IN_PROGRESS request).
     */
    protected function makeDraftReport(CalibrationRequest $request, User $engineer, Equipment $equipment, array $overrides = []): CalibrationReport
    {
        return $this->reportService()->createReport($request->fresh(), $engineer, $this->reportPayload($equipment, $overrides));
    }

    /**
     * Creates and submits a report through the service. Returns the fresh report.
     */
    protected function makeSubmittedReport(CalibrationRequest $request, User $engineer, Equipment $equipment, array $overrides = [], ?string $idempotencyKey = null): CalibrationReport
    {
        $report = $this->makeDraftReport($request, $engineer, $equipment, $overrides);
        [$submitted] = $this->reportService()->submit($report, $engineer, $idempotencyKey ?? 'key-'.Str::random(10));

        return $submitted->fresh();
    }

    /**
     * Moves a submitted report through technical review and returns it.
     */
    protected function approveTechnically(CalibrationReport $report, User $reviewer, string $comments = 'Meets acceptance criteria.'): CalibrationReport
    {
        $service = $this->reportService();
        $service->startReview($report->fresh(), $reviewer);
        $service->reviewTechnical($report->fresh(), $reviewer, ReviewDecision::ACTION_APPROVE, $comments);

        return $report->fresh();
    }

    /**
     * Full happy path for one equipment item: returns the fresh report in CERTIFICATE_ISSUED status.
     */
    protected function certifyEquipment(
        User $ops,
        User $engineer,
        User $reviewer,
        User $approver,
        Branch $branch,
        Equipment $equipment,
        ?User $requester = null
    ): CalibrationReport {
        $request = $this->makeInProgressRequest($ops, $engineer, $branch, [$equipment], $requester);
        $report = $this->makeSubmittedReport($request, $engineer, $equipment);
        $report = $this->approveTechnically($report, $reviewer);
        $this->reportService()->finalApproval($report->fresh(), $approver, ReviewDecision::ACTION_APPROVE, 'Approved for release.');

        return $report->fresh()->load('certificate');
    }
}
