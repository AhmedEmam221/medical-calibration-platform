<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use App\Support\EquipmentStatus;
use App\Support\ReviewDecision;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $orgA;
    private Organization $orgB;
    private Branch $branchA;
    private Branch $branchB;
    private User $admin;
    private User $ops;
    private User $engineer1;
    private User $engineer2;
    private User $reviewer;
    private User $approver;
    private User $customerA;
    private User $customerB;

    /** @var array<string, Equipment> */
    private array $eq = [];

    /** @var array<string, CalibrationRequest> */
    private array $req = [];

    /** @var array<string, CalibrationReport> */
    private array $rep = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
        Storage::fake('certificates');

        $this->company = $this->makeCompany();
        $this->orgA = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->orgB = $this->makeCustomerOrg(['name' => 'Alexandria Diagnostics Lab']);
        $this->branchA = $this->makeBranch($this->orgA, ['name' => 'Main Hospital']);
        $this->branchB = $this->makeBranch($this->orgB, ['name' => 'Alexandria Lab']);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer1 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->engineer2 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id]);
        $this->customerA = $this->makeCustomer($this->orgA, $this->branchA);
        $this->customerB = $this->makeCustomer($this->orgB, $this->branchB);

        $this->buildDashboardFixture();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buildDashboardFixture(): void
    {
        $today = Carbon::today();
        $due = fn (int $days) => $today->copy()->addDays($days)->toDateString();

        $makeEquipment = function (string $key, Organization $organization, Branch $branch, array $attributes = []): void {
            $this->eq[$key] = $this->makeEquipment($organization, $branch, array_merge([
                'name' => 'Equipment '.$key,
                'serial_number' => 'SN-'.$key.'-0001',
                'asset_tag' => 'AST-'.$key,
            ], $attributes));
        };

        // Customer A (9 items)
        $makeEquipment('A1', $this->orgA, $this->branchA, ['next_calibration_due_date' => $due(-10)]);
        $makeEquipment('A2', $this->orgA, $this->branchA, ['next_calibration_due_date' => $due(10)]);
        $makeEquipment('A3', $this->orgA, $this->branchA, [
            'next_calibration_due_date' => $due(-3),
            'equipment_operational_status' => EquipmentStatus::MAINTENANCE,
        ]);
        $makeEquipment('A4', $this->orgA, $this->branchA, ['next_calibration_due_date' => $due(20)]);
        $makeEquipment('A5', $this->orgA, $this->branchA, ['next_calibration_due_date' => $due(-30)]);
        $makeEquipment('A6', $this->orgA, $this->branchA, [
            'equipment_operational_status' => EquipmentStatus::OUT_OF_SERVICE,
        ]);
        $makeEquipment('A7', $this->orgA, $this->branchA);
        $makeEquipment('A8', $this->orgA, $this->branchA);
        $makeEquipment('A9', $this->orgA, $this->branchA);

        // Customer B (2 items)
        $makeEquipment('B1', $this->orgB, $this->branchB, ['next_calibration_due_date' => $due(5)]);
        $makeEquipment('B2', $this->orgB, $this->branchB, ['next_calibration_due_date' => $due(-2)]);

        // ---------------------------------------------------------------- org A requests

        // req1: full happy path -> CERTIFICATE_ISSUED (equipment A1 becomes due in one year).
        $issuedReport = $this->certifyEquipment(
            $this->ops,
            $this->engineer1,
            $this->reviewer,
            $this->approver,
            $this->branchA,
            $this->eq['A1'],
            $this->customerA
        );
        $this->rep['issued'] = $issuedReport;
        $this->req['issued'] = CalibrationRequest::findOrFail($issuedReport->calibration_request_id);

        // req2: IN_PROGRESS with a DRAFT report.
        $this->req['draft'] = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branchA, [$this->eq['A2']]);
        $this->rep['draft'] = $this->makeDraftReport($this->req['draft'], $this->engineer1, $this->eq['A2']);

        // req3: SCHEDULED, no engineer assigned yet.
        $request = $this->makeRequest($this->ops, $this->branchA, [$this->eq['A3']]);
        $this->requestService()->acknowledge($request, $this->ops);
        $this->requestService()->schedule($request, $this->ops, [
            'scheduled_date' => $today->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'location' => 'Biomedical Workshop',
        ]);
        $this->req['unassigned'] = $request->fresh();

        // req4: REPORT_SUBMITTED (engineer 2).
        $this->req['submitted'] = $this->makeInProgressRequest($this->ops, $this->engineer2, $this->branchA, [$this->eq['A4']]);
        $this->rep['submitted'] = $this->makeSubmittedReport($this->req['submitted'], $this->engineer2, $this->eq['A4']);

        // req5: CANCELLED. The equipment is retired afterwards so overdue counts must ignore it.
        $request = $this->makeRequest($this->ops, $this->branchA, [$this->eq['A5']]);
        $this->requestService()->cancel($request, $this->ops, 'Duplicate request.');
        $this->eq['A5']->update(['equipment_operational_status' => EquipmentStatus::RETIRED]);
        $this->req['cancelled'] = $request->fresh();

        // req6: TECHNICAL_REVIEW (engineer 1 author, reviewer started the review).
        $this->req['techReview'] = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branchA, [$this->eq['A6']]);
        $report = $this->makeSubmittedReport($this->req['techReview'], $this->engineer1, $this->eq['A6']);
        $this->reportService()->startReview($report->fresh(), $this->reviewer);
        $this->rep['techReview'] = $report->fresh();

        // req7: TECHNICALLY_APPROVED.
        $this->req['techApproved'] = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branchA, [$this->eq['A7']]);
        $report = $this->makeSubmittedReport($this->req['techApproved'], $this->engineer1, $this->eq['A7']);
        $this->rep['techApproved'] = $this->approveTechnically($report, $this->reviewer);

        // req8: RETURNED_FOR_CORRECTION (engineer 2 author).
        $this->req['returned'] = $this->makeInProgressRequest($this->ops, $this->engineer2, $this->branchA, [$this->eq['A8']]);
        $report = $this->makeSubmittedReport($this->req['returned'], $this->engineer2, $this->eq['A8']);
        $this->reportService()->startReview($report->fresh(), $this->reviewer);
        $this->reportService()->reviewTechnical(
            $report->fresh(),
            $this->reviewer,
            ReviewDecision::ACTION_RETURN,
            'Recheck the leakage current measurement.'
        );
        $this->rep['returned'] = $report->fresh();

        // req9: NEW request created by customer A (for the newly calibrated equipment A1).
        $this->req['new'] = $this->makeRequest($this->customerA, $this->branchA, [$this->eq['A1']]);

        // req10: SCHEDULED and assigned to engineer 1.
        $this->req['scheduled'] = $this->makeScheduledRequest($this->ops, $this->engineer1, $this->branchA, [$this->eq['A9']]);

        // ---------------------------------------------------------------- org B requests

        // reqB1: IN_PROGRESS with a DRAFT report (engineer 2, customer B).
        $this->req['otherOrg'] = $this->makeInProgressRequest(
            $this->ops,
            $this->engineer2,
            $this->branchB,
            [$this->eq['B1']],
            $this->customerB
        );
        $this->rep['otherDraft'] = $this->makeDraftReport($this->req['otherOrg'], $this->engineer2, $this->eq['B1']);

        // Deterministic appointment slots (unique date/time per request) so ordering,
        // limits and organization scoping of upcoming_appointments can be asserted exactly.
        $appointmentPlan = [
            ['issued', 3, '08:00', '09:00'],
            ['draft', 0, '08:00', '09:00'],
            ['unassigned', 0, '10:00', '11:00'],
            ['submitted', 2, '08:00', '09:00'],
            ['techReview', 5, '08:00', '09:00'],
            ['techApproved', 6, '08:00', '09:00'],
            ['returned', 7, '08:00', '09:00'],
            ['scheduled', 1, '08:00', '09:00'],
            ['otherOrg', 0, '07:00', '08:00'],
        ];

        foreach ($appointmentPlan as [$key, $offset, $startTime, $endTime]) {
            Appointment::where('calibration_request_id', $this->req[$key]->id)
                ->where('status', Appointment::STATUS_SCHEDULED)
                ->update([
                    'scheduled_date' => $today->copy()->addDays($offset)->toDateString(),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
        }

        // Refresh cached models so they reflect the direct appointment updates above.
        foreach ($this->req as $key => $request) {
            $this->req[$key] = $request->fresh();
        }
        foreach ($this->rep as $key => $report) {
            $this->rep[$key] = $report->fresh();
        }
    }

    public function test_admin_dashboard_returns_platform_wide_aggregates(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/dashboard/admin');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Admin dashboard retrieved.')
            ->assertJsonPath('data.requests.total', 11)
            ->assertJsonPath('data.requests.open', 9)
            ->assertJsonPath('data.requests.by_status', [
                'NEW' => 1,
                'UNDER_REVIEW' => 0,
                'SCHEDULED' => 2,
                'IN_PROGRESS' => 2,
                'REPORT_SUBMITTED' => 1,
                'TECHNICAL_REVIEW' => 1,
                'TECHNICALLY_APPROVED' => 1,
                'FINAL_APPROVED' => 0,
                'CERTIFICATE_ISSUED' => 1,
                'RETURNED_FOR_CORRECTION' => 1,
                'CANCELLED' => 1,
            ])
            ->assertJsonPath('data.requests.unassigned_scheduled', 1)
            ->assertJsonPath('data.reports.awaiting_technical_review', 1)
            ->assertJsonPath('data.reports.under_technical_review', 1)
            ->assertJsonPath('data.reports.awaiting_final_approval', 1)
            ->assertJsonPath('data.reports.returned_for_correction', 1)
            ->assertJsonPath('data.equipment.total', 11)
            ->assertJsonPath('data.equipment.by_status', [
                'operational' => 8,
                'maintenance' => 1,
                'out_of_service' => 1,
                'retired' => 1,
            ])
            ->assertJsonPath('data.equipment.overdue_calibration', 2)
            ->assertJsonPath('data.equipment.due_within_30_days', 3)
            ->assertJsonPath('data.certificates.total', 1)
            ->assertJsonPath('data.certificates.issued', 1)
            ->assertJsonPath('data.organizations.total', 3)
            ->assertJsonPath('data.organizations.customers', 2)
            ->assertJsonPath('data.engineers.active', 2)
            ->assertJsonCount(5, 'data.recent_requests')
            ->assertJsonCount(3, 'data.upcoming_calibrations');

        // Most recent requests first, across all organizations.
        $this->assertSame([
            $this->req['otherOrg']->id,
            $this->req['scheduled']->id,
            $this->req['new']->id,
            $this->req['returned']->id,
            $this->req['techApproved']->id,
        ], array_column($response->json('data.recent_requests'), 'id'));

        $response->assertJsonPath('data.recent_requests.0.status', 'IN_PROGRESS')
            ->assertJsonPath('data.recent_requests.0.organization.id', $this->orgB->id)
            ->assertJsonPath('data.recent_requests.0.organization.name', 'Alexandria Diagnostics Lab')
            ->assertJsonPath('data.recent_requests.0.items_count', 1);

        // Soonest due first; retired equipment and items due in more than 30 days are excluded.
        $this->assertSame(
            [$this->eq['B1']->id, $this->eq['A2']->id, $this->eq['A4']->id],
            array_column($response->json('data.upcoming_calibrations'), 'id')
        );

        $response->assertJsonPath('data.upcoming_calibrations.0.next_calibration_due_date', '2026-06-20')
            ->assertJsonPath('data.upcoming_calibrations.0.is_calibration_overdue', false)
            ->assertJsonPath('data.upcoming_calibrations.1.next_calibration_due_date', '2026-06-25')
            ->assertJsonPath('data.upcoming_calibrations.1.days_until_due', 10)
            ->assertJsonPath('data.upcoming_calibrations.2.next_calibration_due_date', '2026-07-05')
            ->assertJsonPath('data.upcoming_calibrations.2.days_until_due', 20);
    }

    public function test_customer_dashboard_is_scoped_to_the_customers_organization(): void
    {
        Sanctum::actingAs($this->customerA);

        $response = $this->getJson('/api/v1/dashboard/customer');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Customer dashboard retrieved.')
            ->assertJsonPath('data.requests.total', 10)
            ->assertJsonPath('data.requests.open', 8)
            ->assertJsonPath('data.requests.by_status', [
                'NEW' => 1,
                'UNDER_REVIEW' => 0,
                'SCHEDULED' => 2,
                'IN_PROGRESS' => 1,
                'REPORT_SUBMITTED' => 1,
                'TECHNICAL_REVIEW' => 1,
                'TECHNICALLY_APPROVED' => 1,
                'FINAL_APPROVED' => 0,
                'CERTIFICATE_ISSUED' => 1,
                'RETURNED_FOR_CORRECTION' => 1,
                'CANCELLED' => 1,
            ])
            ->assertJsonPath('data.equipment.total', 9)
            ->assertJsonPath('data.equipment.by_status', [
                'operational' => 6,
                'maintenance' => 1,
                'out_of_service' => 1,
                'retired' => 1,
            ])
            ->assertJsonPath('data.equipment.overdue_calibration', 1)
            ->assertJsonPath('data.equipment.due_within_30_days', 2)
            ->assertJsonPath('data.certificates.total', 1)
            ->assertJsonPath('data.certificates.issued', 1)
            ->assertJsonCount(5, 'data.recent_requests')
            ->assertJsonCount(1, 'data.recent_certificates')
            ->assertJsonCount(5, 'data.upcoming_appointments')
            ->assertJsonCount(2, 'data.upcoming_calibrations');

        // Org A requests only: the newest five by id.
        $this->assertSame([
            $this->req['scheduled']->id,
            $this->req['new']->id,
            $this->req['returned']->id,
            $this->req['techApproved']->id,
            $this->req['techReview']->id,
        ], array_column($response->json('data.recent_requests'), 'id'));

        $response->assertJsonPath('data.recent_requests.0.status', 'SCHEDULED')
            ->assertJsonPath('data.recent_requests.1.status', 'NEW')
            ->assertJsonPath('data.recent_requests.2.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.recent_requests.3.status', 'TECHNICALLY_APPROVED')
            ->assertJsonPath('data.recent_requests.4.status', 'TECHNICAL_REVIEW');

        // Certificate of the org A request only.
        $certificate = $this->rep['issued']->certificate;
        $response->assertJsonPath('data.recent_certificates.0.id', $certificate->id)
            ->assertJsonPath('data.recent_certificates.0.calibration_request_id', $this->req['issued']->id)
            ->assertJsonPath('data.recent_certificates.0.equipment.id', $this->eq['A1']->id)
            ->assertJsonPath('data.recent_certificates.0.organization.id', $this->orgA->id)
            ->assertJsonPath('data.recent_certificates.0.status', 'ISSUED');

        // Upcoming appointments: soonest first, org A only (the org B appointment on the same day
        // at 07:00 would otherwise sort first), limited to five.
        $this->assertSame([
            $this->req['draft']->id,
            $this->req['unassigned']->id,
            $this->req['scheduled']->id,
            $this->req['submitted']->id,
            $this->req['issued']->id,
        ], array_column($response->json('data.upcoming_appointments'), 'calibration_request_id'));

        $response->assertJsonPath('data.upcoming_appointments.0.scheduled_date', '2026-06-15')
            ->assertJsonPath('data.upcoming_appointments.0.start_time', '08:00')
            ->assertJsonPath('data.upcoming_appointments.0.end_time', '09:00')
            ->assertJsonPath('data.upcoming_appointments.0.location', 'Biomedical Workshop')
            ->assertJsonPath('data.upcoming_appointments.0.branch.id', $this->branchA->id)
            ->assertJsonPath('data.upcoming_appointments.0.branch.name', 'Main Hospital')
            ->assertJsonPath('data.upcoming_appointments.1.id', $this->req['unassigned']->appointments()->first()->id)
            ->assertJsonPath('data.upcoming_appointments.1.start_time', '10:00')
            ->assertJsonPath('data.upcoming_appointments.1.scheduled_date', '2026-06-15')
            ->assertJsonPath('data.upcoming_appointments.2.scheduled_date', '2026-06-16')
            ->assertJsonPath('data.upcoming_appointments.3.scheduled_date', '2026-06-17')
            ->assertJsonPath('data.upcoming_appointments.4.scheduled_date', '2026-06-18');

        // Upcoming calibrations: org A only (org B item due 2026-06-20 is excluded).
        $this->assertSame(
            [$this->eq['A2']->id, $this->eq['A4']->id],
            array_column($response->json('data.upcoming_calibrations'), 'id')
        );

        $response->assertJsonPath('data.upcoming_calibrations.0.next_calibration_due_date', '2026-06-25')
            ->assertJsonPath('data.upcoming_calibrations.1.next_calibration_due_date', '2026-07-05');
    }

    public function test_customer_dashboard_for_a_second_customer_never_leaks_other_organizations(): void
    {
        Sanctum::actingAs($this->customerB);

        $response = $this->getJson('/api/v1/dashboard/customer');

        $response->assertOk()
            ->assertJsonPath('data.requests.total', 1)
            ->assertJsonPath('data.requests.open', 1)
            ->assertJsonPath('data.requests.by_status.IN_PROGRESS', 1)
            ->assertJsonPath('data.requests.by_status.NEW', 0)
            ->assertJsonPath('data.equipment.total', 2)
            ->assertJsonPath('data.equipment.by_status.operational', 2)
            ->assertJsonPath('data.equipment.overdue_calibration', 1)
            ->assertJsonPath('data.equipment.due_within_30_days', 1)
            ->assertJsonPath('data.certificates.total', 0)
            ->assertJsonPath('data.certificates.issued', 0)
            ->assertJsonCount(1, 'data.recent_requests')
            ->assertJsonCount(0, 'data.recent_certificates')
            ->assertJsonCount(1, 'data.upcoming_appointments')
            ->assertJsonCount(1, 'data.upcoming_calibrations');

        $response->assertJsonPath('data.recent_requests.0.id', $this->req['otherOrg']->id)
            ->assertJsonPath('data.recent_requests.0.organization.id', $this->orgB->id)
            // Org B's appointment is at 07:00 on 2026-06-15; org A's appointments are not visible.
            ->assertJsonPath('data.upcoming_appointments.0.calibration_request_id', $this->req['otherOrg']->id)
            ->assertJsonPath('data.upcoming_appointments.0.start_time', '07:00')
            ->assertJsonPath('data.upcoming_calibrations.0.id', $this->eq['B1']->id)
            ->assertJsonPath('data.upcoming_calibrations.0.next_calibration_due_date', '2026-06-20');
    }

    public function test_engineer_dashboard_returns_only_the_engineers_own_tasks_and_reports(): void
    {
        Sanctum::actingAs($this->engineer1);

        $response = $this->getJson('/api/v1/dashboard/engineer');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Engineer dashboard retrieved.')
            ->assertJsonPath('data.tasks.total', 5)
            ->assertJsonPath('data.tasks.active', 4)
            ->assertJsonPath('data.tasks.completed', 1)
            ->assertJsonPath('data.tasks.by_status', [
                'NEW' => 0,
                'UNDER_REVIEW' => 0,
                'SCHEDULED' => 1,
                'IN_PROGRESS' => 1,
                'REPORT_SUBMITTED' => 0,
                'TECHNICAL_REVIEW' => 1,
                'TECHNICALLY_APPROVED' => 1,
                'FINAL_APPROVED' => 0,
                'CERTIFICATE_ISSUED' => 1,
                'RETURNED_FOR_CORRECTION' => 0,
                'CANCELLED' => 0,
            ])
            ->assertJsonPath('data.reports.total', 4)
            ->assertJsonPath('data.reports.drafts', 1)
            ->assertJsonPath('data.reports.by_status', [
                'DRAFT' => 1,
                'SUBMITTED' => 0,
                'UNDER_TECHNICAL_REVIEW' => 1,
                'RETURNED_FOR_CORRECTION' => 0,
                'TECHNICALLY_APPROVED' => 1,
                'FINAL_APPROVED' => 0,
                'CERTIFICATE_ISSUED' => 1,
            ])
            ->assertJsonCount(1, 'data.scheduled_visits')
            ->assertJsonCount(4, 'data.active_tasks')
            ->assertJsonCount(1, 'data.editable_reports');

        // Scheduled visits: only requests in SCHEDULED status actively assigned to engineer 1.
        $response->assertJsonPath('data.scheduled_visits.0.id', $this->req['scheduled']->id)
            ->assertJsonPath('data.scheduled_visits.0.status', 'SCHEDULED');

        // Active tasks: newest first; engineer 2's work and the certificate-issued task are excluded.
        $this->assertSame([
            $this->req['scheduled']->id,
            $this->req['techApproved']->id,
            $this->req['techReview']->id,
            $this->req['draft']->id,
        ], array_column($response->json('data.active_tasks'), 'id'));

        $response->assertJsonPath('data.active_tasks.0.status', 'SCHEDULED')
            ->assertJsonPath('data.active_tasks.1.status', 'TECHNICALLY_APPROVED')
            ->assertJsonPath('data.active_tasks.2.status', 'TECHNICAL_REVIEW')
            ->assertJsonPath('data.active_tasks.3.status', 'IN_PROGRESS');

        // Editable reports: only the engineer's own DRAFT / RETURNED_FOR_CORRECTION reports.
        $response->assertJsonPath('data.editable_reports.0.id', $this->rep['draft']->id)
            ->assertJsonPath('data.editable_reports.0.status', 'DRAFT')
            ->assertJsonPath('data.editable_reports.0.engineer_id', $this->engineer1->id)
            ->assertJsonPath('data.editable_reports.0.permissions.can_edit', true)
            ->assertJsonPath('data.editable_reports.0.permissions.can_submit', true);
    }

    public function test_engineer_dashboard_for_the_second_engineer_reflects_only_their_assignment(): void
    {
        Sanctum::actingAs($this->engineer2);

        $response = $this->getJson('/api/v1/dashboard/engineer');

        $response->assertOk()
            // engineer 2 is assigned to req4 (REPORT_SUBMITTED), req8 (RETURNED_FOR_CORRECTION) and reqB1 (IN_PROGRESS).
            ->assertJsonPath('data.tasks.total', 3)
            ->assertJsonPath('data.tasks.active', 3)
            ->assertJsonPath('data.tasks.completed', 0)
            ->assertJsonPath('data.tasks.by_status.IN_PROGRESS', 1)
            ->assertJsonPath('data.tasks.by_status.REPORT_SUBMITTED', 1)
            ->assertJsonPath('data.tasks.by_status.RETURNED_FOR_CORRECTION', 1)
            ->assertJsonPath('data.tasks.by_status.SCHEDULED', 0)
            ->assertJsonPath('data.tasks.by_status.CERTIFICATE_ISSUED', 0)
            // Reports authored by engineer 2: r4 (SUBMITTED), r8 (RETURNED_FOR_CORRECTION), rB1 (DRAFT).
            ->assertJsonPath('data.reports.total', 3)
            ->assertJsonPath('data.reports.drafts', 2)
            ->assertJsonPath('data.reports.by_status.DRAFT', 1)
            ->assertJsonPath('data.reports.by_status.SUBMITTED', 1)
            ->assertJsonPath('data.reports.by_status.RETURNED_FOR_CORRECTION', 1)
            ->assertJsonPath('data.reports.by_status.UNDER_TECHNICAL_REVIEW', 0)
            ->assertJsonPath('data.reports.by_status.TECHNICALLY_APPROVED', 0)
            ->assertJsonPath('data.reports.by_status.CERTIFICATE_ISSUED', 0)
            ->assertJsonCount(0, 'data.scheduled_visits')
            ->assertJsonCount(3, 'data.active_tasks')
            ->assertJsonCount(2, 'data.editable_reports');

        // Newest active task first: reqB1 (11), req8 (8), req4 (4).
        $this->assertSame([
            $this->req['otherOrg']->id,
            $this->req['returned']->id,
            $this->req['submitted']->id,
        ], array_column($response->json('data.active_tasks'), 'id'));

        // Editable reports ordered by updated_at desc; both drafts are returned with can_edit = true.
        $editableIds = array_column($response->json('data.editable_reports'), 'id');
        sort($editableIds);
        $expectedEditableIds = [$this->rep['returned']->id, $this->rep['otherDraft']->id];
        sort($expectedEditableIds);
        $this->assertSame($expectedEditableIds, $editableIds);

        $editableById = [];
        foreach ($response->json('data.editable_reports') as $editableReport) {
            $editableById[$editableReport['id']] = $editableReport;
        }

        $draft = $editableById[$this->rep['otherDraft']->id];
        $this->assertSame('DRAFT', $draft['status']);
        $this->assertSame($this->engineer2->id, $draft['engineer_id']);
        $this->assertTrue($draft['permissions']['can_edit']);
        $this->assertTrue($draft['permissions']['can_submit']);

        $returned = $editableById[$this->rep['returned']->id];
        $this->assertSame('RETURNED_FOR_CORRECTION', $returned['status']);
        $this->assertSame($this->engineer2->id, $returned['engineer_id']);
        $this->assertTrue($returned['permissions']['can_edit']);
        // The returned report still points at its submitted version, so the engineer must save
        // a corrected draft (PUT /reports/{id}/draft) before it can be submitted again.
        $this->assertFalse($returned['permissions']['can_submit']);
    }

    public function test_each_dashboard_endpoint_is_restricted_to_its_dedicated_role(): void
    {
        $allowed = [
            '/api/v1/dashboard/admin' => $this->admin,
            '/api/v1/dashboard/customer' => $this->customerA,
            '/api/v1/dashboard/engineer' => $this->engineer1,
        ];

        foreach ($allowed as $url => $user) {
            Sanctum::actingAs($user);

            $this->getJson($url)->assertOk()->assertJsonPath('success', true);
        }

        $forbidden = [
            ['/api/v1/dashboard/admin', $this->ops],
            ['/api/v1/dashboard/admin', $this->engineer1],
            ['/api/v1/dashboard/admin', $this->reviewer],
            ['/api/v1/dashboard/admin', $this->approver],
            ['/api/v1/dashboard/admin', $this->customerA],
            ['/api/v1/dashboard/customer', $this->admin],
            ['/api/v1/dashboard/customer', $this->ops],
            ['/api/v1/dashboard/customer', $this->engineer1],
            ['/api/v1/dashboard/customer', $this->reviewer],
            ['/api/v1/dashboard/customer', $this->approver],
            ['/api/v1/dashboard/engineer', $this->admin],
            ['/api/v1/dashboard/engineer', $this->ops],
            ['/api/v1/dashboard/engineer', $this->reviewer],
            ['/api/v1/dashboard/engineer', $this->approver],
            ['/api/v1/dashboard/engineer', $this->customerA],
        ];

        $requiredRole = [
            '/api/v1/dashboard/admin' => 'admin',
            '/api/v1/dashboard/customer' => 'customer',
            '/api/v1/dashboard/engineer' => 'field_engineer',
        ];

        foreach ($forbidden as [$url, $user]) {
            Sanctum::actingAs($user);

            $response = $this->getJson($url);

            $response->assertStatus(403)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'FORBIDDEN')
                ->assertJsonPath('error.details.required_roles', [$requiredRole[$url]])
                ->assertJsonPath('error.details.your_role', $user->role);
        }
    }

    public function test_dashboards_require_authentication(): void
    {
        foreach (['/api/v1/dashboard/admin', '/api/v1/dashboard/customer', '/api/v1/dashboard/engineer'] as $url) {
            $this->getJson($url)
                ->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }
}
