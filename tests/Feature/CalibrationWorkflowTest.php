<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CalibrationMeasurement;
use App\Models\CalibrationReport;
use App\Models\CalibrationReportVersion;
use App\Models\CalibrationRequest;
use App\Models\CertificateRecord;
use App\Models\Equipment;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\ReportReview;
use App\Models\User;
use App\Support\EquipmentStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class CalibrationWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $org;
    private Branch $branch;
    private Equipment $equipment;
    private User $admin;
    private User $ops;
    private User $engineer;
    private User $engineer2;
    private User $reviewer;
    private User $reviewer2;
    private User $approver;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('certificates');
        Storage::fake('equipment_documents');

        $this->company = $this->makeCompany();
        $this->org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->branch = $this->makeBranch($this->org, ['name' => 'Main Hospital']);

        $this->equipment = $this->makeEquipment($this->org, $this->branch, [
            'name' => 'Defibrillator',
            'serial_number' => 'SN-DEF-100',
            'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
        ]);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->engineer2 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->reviewer2 = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id]);
        $this->customer = $this->makeCustomer($this->org, $this->branch);
    }

    public function test_full_happy_path_from_draft_to_certificate_issuance(): void
    {
        $this->equipment->update(['equipment_operational_status' => EquipmentStatus::OUT_OF_SERVICE]);

        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment], $this->customer);

        // ---------------------------------------------------------------- create draft
        Sanctum::actingAs($this->engineer);

        $create = $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment));

        $create->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.calibration_request_id', $request->id)
            ->assertJsonPath('data.equipment_id', $this->equipment->id)
            ->assertJsonPath('data.engineer_id', $this->engineer->id)
            ->assertJsonPath('data.submission_count', 0)
            ->assertJsonPath('data.current_version.version_number', 1)
            ->assertJsonPath('data.current_version.is_submitted', false)
            ->assertJsonCount(1, 'data.versions')
            ->assertJsonCount(2, 'data.current_version.measurements')
            ->assertJsonPath('data.current_version.measurements.0.parameter_name', 'Output power')
            ->assertJsonPath('data.current_version.measurements.0.deviation', -0.5)
            ->assertJsonPath('data.current_version.measurements.0.passed', true)
            ->assertJsonPath('data.current_version.measurements.1.deviation', -1.8)
            ->assertJsonPath('data.current_version.measurements.1.passed', true)
            ->assertJsonPath('data.permissions.can_edit', true)
            ->assertJsonPath('data.permissions.can_submit', true)
            ->assertJsonPath('data.permissions.can_start_review', false)
            ->assertJsonPath('data.permissions.can_review', false)
            ->assertJsonPath('data.permissions.can_final_approve', false);

        $reportId = $create->json('data.id');
        // Creating a draft does not change the request status; it stays IN_PROGRESS until submission.
        $this->assertSame('IN_PROGRESS', $request->fresh()->status);

        // A second report for the same equipment on the same request is rejected.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REPORT_ALREADY_EXISTS');

        // ---------------------------------------------------------------- submit
        $submit = $this->postJson("/api/v1/reports/{$reportId}/submit", ['idempotency_key' => 'happy-submit-1']);

        $submit->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.submission_count', 1)
            ->assertJsonPath('data.current_version.is_submitted', true)
            ->assertJsonPath('meta.idempotent_replay', false);
        $this->assertNotNull($submit->json('data.submitted_at'));
        $this->assertNotNull($submit->json('data.last_submitted_at'));
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'report.submitted',
            'auditable_type' => CalibrationReport::class,
            'auditable_id' => $reportId,
            'user_id' => $this->engineer->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->reviewer->id,
            'type' => 'report.submitted',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->admin->id,
            'type' => 'report.submitted',
        ]);

        // ---------------------------------------------------------- start review
        Sanctum::actingAs($this->reviewer);

        $this->getJson("/api/v1/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_start_review', true)
            ->assertJsonPath('data.permissions.can_review', false)
            ->assertJsonPath('data.permissions.can_edit', false);

        $start = $this->postJson("/api/v1/reports/{$reportId}/start-review");

        $start->assertOk()
            ->assertJsonPath('data.status', 'UNDER_TECHNICAL_REVIEW')
            ->assertJsonPath('meta.idempotent_replay', false);
        $this->assertSame('TECHNICAL_REVIEW', $request->fresh()->status);

        $this->getJson("/api/v1/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_start_review', false)
            ->assertJsonPath('data.permissions.can_review', true);

        // Returning the report requires comments.
        $this->postJson("/api/v1/reports/{$reportId}/review", ['decision' => 'return'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['comments']]]);

        // ------------------------------------------------------ technical approval
        $review = $this->postJson("/api/v1/reports/{$reportId}/review", [
            'decision' => 'approve',
            'comments' => 'All results within tolerance and traceable.',
        ]);

        $review->assertOk()
            ->assertJsonPath('data.status', 'TECHNICALLY_APPROVED')
            ->assertJsonPath('data.technically_approved_by.id', $this->reviewer->id)
            ->assertJsonPath('data.technically_approved_by.role', 'technical_reviewer');
        $this->assertNotNull($review->json('data.technically_approved_at'));
        $this->assertSame('TECHNICALLY_APPROVED', $request->fresh()->status);

        $technicalReview = collect($review->json('data.reviews'))->firstWhere('stage', 'TECHNICAL');
        $this->assertSame('APPROVED', $technicalReview['decision']);
        $this->assertSame('All results within tolerance and traceable.', $technicalReview['comments']);
        $this->assertSame($this->reviewer->id, $technicalReview['reviewer']['id']);
        $this->assertNotNull($technicalReview['decided_at']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'report.technically_approved', 'auditable_id' => $reportId, 'user_id' => $this->reviewer->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer->id, 'type' => 'report.technically_approved']);

        // Reporting engineer and other roles cannot record the technical decision.
        Sanctum::actingAs($this->engineer);
        $this->postJson("/api/v1/reports/{$reportId}/review", ['decision' => 'approve'])->assertStatus(403);

        // A technical reviewer cannot final-approve.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$reportId}/final-approval", ['decision' => 'approve'])->assertStatus(403);

        // ---------------------------------------------------------- final approval
        Sanctum::actingAs($this->approver);

        $this->getJson("/api/v1/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_final_approve', true);

        $final = $this->postJson("/api/v1/reports/{$reportId}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Released for clinical use.',
        ]);

        $final->assertOk()
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED')
            ->assertJsonPath('data.final_approved_by.id', $this->approver->id)
            ->assertJsonPath('data.certificate.status', 'ISSUED')
            ->assertJsonPath('data.certificate.equipment.id', $this->equipment->id)
            ->assertJsonPath('data.certificate.organization.id', $this->org->id)
            ->assertJsonPath('data.certificate.issued_by.id', $this->approver->id)
            ->assertJsonPath('data.permissions.can_final_approve', false);
        $this->assertNotNull($final->json('data.final_approved_at'));

        $certificateId = $final->json('data.certificate.id');
        $certificateNumber = $final->json('data.certificate.certificate_number');
        $this->assertMatchesRegularExpression('/^CERT-'.now()->year.'-\d{5}$/', $certificateNumber);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $final->json('data.certificate.verification_code'));

        $finalReview = collect($final->json('data.reviews'))->firstWhere('stage', 'FINAL');
        $this->assertSame('APPROVED', $finalReview['decision']);
        $this->assertSame('Released for clinical use.', $finalReview['comments']);
        $this->assertSame($this->approver->id, $finalReview['reviewer']['id']);

        // Request, audit trail and certificate PDF.
        $this->assertSame('CERTIFICATE_ISSUED', $request->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.final_approved', 'auditable_id' => $reportId, 'user_id' => $this->approver->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'certificate.issued', 'auditable_type' => CertificateRecord::class, 'auditable_id' => $certificateId, 'user_id' => $this->approver->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'equipment.calibration_dates_updated', 'auditable_type' => Equipment::class, 'auditable_id' => $this->equipment->id]);

        $certificate = CertificateRecord::findOrFail($certificateId);
        $this->assertNotEmpty($certificate->file_path);
        Storage::disk('certificates')->assertExists($certificate->file_path);
        $pdf = Storage::disk('certificates')->get($certificate->file_path);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString($certificateNumber, $pdf);

        // Equipment calibration dates are updated, but operational status is never auto-changed.
        $this->equipment->refresh();
        $this->assertSame(Carbon::today()->toDateString(), $this->equipment->last_calibration_date->format('Y-m-d'));
        $this->assertSame(Carbon::today()->addYear()->toDateString(), $this->equipment->next_calibration_due_date->format('Y-m-d'));
        $this->assertSame(EquipmentStatus::OUT_OF_SERVICE, $this->equipment->equipment_operational_status);

        // The notification for the customer organization was created.
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'certificate.issued']);

        // ------------------------------------------------------- approved report is locked
        Sanctum::actingAs($this->engineer);
        $this->putJson("/api/v1/reports/{$reportId}/draft", $this->reportPayload($this->equipment, ['summary' => 'Silent edit attempt.']))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REPORT_LOCKED')
            ->assertJsonPath('error.details.current_status', 'CERTIFICATE_ISSUED');

        $this->postJson("/api/v1/reports/{$reportId}/submit", ['idempotency_key' => 'another-key'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // No silent edit happened: the submitted version and its measurements are unchanged.
        $report = CalibrationReport::findOrFail($reportId);
        $this->assertSame(1, $report->versions()->count());
        $this->assertSame(1, $report->submission_count);
        $this->assertNotSame('Silent edit attempt.', $report->currentVersion->summary);

        // A second final approval / technical review on a locked report is rejected.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$reportId}/review", ['decision' => 'approve'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$reportId}/final-approval", ['decision' => 'approve'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // ------------------------------------------------------- customer visibility
        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED')
            ->assertJsonPath('data.permissions.can_edit', false)
            ->assertJsonPath('data.permissions.can_submit', false)
            ->assertJsonPath('data.certificate.certificate_number', $certificateNumber);

        $requestDetail = $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $requestDetail->assertJsonPath('data.status', 'CERTIFICATE_ISSUED')
            ->assertJsonCount(1, 'data.reports')
            ->assertJsonPath('data.reports.0.status', 'CERTIFICATE_ISSUED')
            ->assertJsonPath('data.reports.0.certificate.id', $certificateId)
            ->assertJsonCount(1, 'data.certificates')
            ->assertJsonPath('data.certificates.0.certificate_number', $certificateNumber);

        $this->getJson("/api/v1/certificates/{$certificateId}")
            ->assertOk()
            ->assertJsonPath('data.id', $certificateId)
            ->assertJsonPath('data.certificate_number', $certificateNumber)
            ->assertJsonPath('data.equipment.id', $this->equipment->id);
        $this->getJson('/api/v1/certificates')->assertOk()->assertJsonPath('meta.total', 1);

        // Download returns a PDF; if the stored file is missing it is regenerated on demand.
        Storage::disk('certificates')->delete($certificate->file_path);
        Storage::disk('certificates')->assertMissing($certificate->file_path);

        $download = $this->get("/api/v1/certificates/{$certificateId}/download");
        $download->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $download->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $download->headers->get('content-disposition'));
        $this->assertStringContainsString($certificateNumber.'.pdf', (string) $download->headers->get('content-disposition'));

        $downloaded = file_get_contents($download->baseResponse->getFile()->getPathname());
        $this->assertStringStartsWith('%PDF-', $downloaded);
        Storage::disk('certificates')->assertExists($certificate->fresh()->file_path);
    }

    public function test_self_approval_and_separation_of_duties_are_enforced(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);

        // Engineer authors and submits a report.
        Sanctum::actingAs($this->engineer);
        $report = $this->makeSubmittedReport($request, $this->engineer, $this->equipment, [], 'sod-key-1');

        // The engineer cannot start or record a review of their own report (role check happens first).
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(403);
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])->assertStatus(403);
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve'])->assertStatus(403);

        // An admin may author a report (allowed by policy), but then may not review or approve it.
        $secondRequest = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $adminReport = CalibrationReport::findOrFail($this->reportService()->createReport($secondRequest, $this->admin, $this->reportPayload($this->equipment))->id);
        $this->reportService()->submit($adminReport, $this->admin, 'admin-submit-1');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/reports/{$adminReport->id}/start-review")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'SELF_APPROVAL_FORBIDDEN');

        // Another reviewer claims and approves it technically.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$adminReport->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$adminReport->id}/review", [
            'decision' => 'approve',
            'comments' => 'Technically approved by reviewer.',
        ])->assertOk();

        // The author (admin) cannot give final approval to their own report either.
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/reports/{$adminReport->id}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Trying to approve my own report.',
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'SELF_APPROVAL_FORBIDDEN');

        $this->assertSame('TECHNICALLY_APPROVED', $adminReport->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 0);

        // A different final approver succeeds.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$adminReport->id}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Final approval.',
        ])->assertOk()->assertJsonPath('data.status', 'CERTIFICATE_ISSUED');
        $this->assertDatabaseCount('certificate_records', 1);

        // Separation of duties: an admin who technically approved a report authored by an engineer
        // may not also give the final approval, even though the admin role could normally do both.
        $thirdRequest = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $thirdReport = $this->makeSubmittedReport($thirdRequest, $this->engineer, $this->equipment, [], 'sod-key-2');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/reports/{$thirdReport->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$thirdReport->id}/review", [
            'decision' => 'approve',
            'comments' => 'Technically approved by admin.',
        ])->assertOk();

        $this->postJson("/api/v1/reports/{$thirdReport->id}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Trying to approve my own technical approval.',
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'SEPARATION_OF_DUTIES_VIOLATION');

        $this->assertSame('TECHNICALLY_APPROVED', $thirdReport->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 1);

        // Another admin (neither the author nor the technical approver) can perform the final approval.
        $admin2 = $this->makeAdmin(['organization_id' => $this->company->id]);
        Sanctum::actingAs($admin2);
        $this->postJson("/api/v1/reports/{$thirdReport->id}/final-approval", ['decision' => 'approve', 'comments' => 'OK'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED');

        $this->assertDatabaseCount('certificate_records', 2);
    }

    public function test_pending_review_queues_are_filtered_by_role_stage_and_author(): void
    {
        // R1: SUBMITTED by engineer 1.
        $request1 = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $r1 = $this->makeSubmittedReport($request1, $this->engineer, $this->equipment, [], 'queue-key-1');

        // R2: SUBMITTED by engineer 2, technically approved by reviewer 1.
        $equipment2 = $this->makeEquipment($this->org, $this->branch, ['name' => 'Patient Monitor', 'serial_number' => 'SN-MON-200']);
        $request2 = $this->makeInProgressRequest($this->ops, $this->engineer2, $this->branch, [$equipment2]);
        $r2 = $this->makeSubmittedReport($request2, $this->engineer2, $equipment2, [], 'queue-key-2');
        $r2 = $this->approveTechnically($r2, $this->reviewer);

        // Technical reviewer: default queue is the technical queue (excludes own authoring, includes submitted/under review).
        Sanctum::actingAs($this->reviewer);
        $technical = $this->getJson('/api/v1/reports/pending-review')->assertOk();
        $this->assertSame(['technical'], $technical->json('meta.stages'));
        $this->assertSame([$r1->id], array_column($technical->json('data'), 'id'));

        // Explicitly asking for the final stage excludes reports the reviewer technically approved.
        $finalOfReviewer = $this->getJson('/api/v1/reports/pending-review?stage=final')->assertOk();
        $this->assertSame([], array_column($finalOfReviewer->json('data'), 'id'));

        // Another technical reviewer sees the same technical queue and may claim R1.
        Sanctum::actingAs($this->reviewer2);
        $this->postJson("/api/v1/reports/{$r1->id}/start-review")->assertOk();
        $stillQueued = $this->getJson('/api/v1/reports/pending-review?stage=technical')->assertOk();
        $this->assertSame([$r1->id], array_column($stillQueued->json('data'), 'id'));

        // Final approver: default queue is the final queue only.
        Sanctum::actingAs($this->approver);
        $final = $this->getJson('/api/v1/reports/pending-review')->assertOk();
        $this->assertSame(['final'], $final->json('meta.stages'));
        $this->assertSame([$r2->id], array_column($final->json('data'), 'id'));

        // The final approver can also inspect the technical queue explicitly.
        $techByApprover = $this->getJson('/api/v1/reports/pending-review?stage=technical')->assertOk();
        $this->assertSame([$r1->id], array_column($techByApprover->json('data'), 'id'));

        // Admin: default queue covers both stages.
        Sanctum::actingAs($this->admin);
        $both = $this->getJson('/api/v1/reports/pending-review')->assertOk();
        $this->assertSame(['technical', 'final'], $both->json('meta.stages'));
        $this->assertEqualsCanonicalizing([$r1->id, $r2->id], array_column($both->json('data'), 'id'));

        // Invalid stage is rejected.
        $this->getJson('/api/v1/reports/pending-review?stage=unknown')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Operations, engineers and customers cannot access review queues.
        foreach ([$this->ops, $this->engineer, $this->customer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/reports/pending-review')->assertStatus(403);
        }
    }

    public function test_idempotent_submission_replay_and_start_review_conflicts(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $report = $this->makeDraftReport($request, $this->engineer, $this->equipment);

        Sanctum::actingAs($this->engineer);

        $first = $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'submit-key-abc']);
        $first->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.submission_count', 1)
            ->assertJsonPath('meta.idempotent_replay', false);

        $replay = $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'submit-key-abc']);
        $replay->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.submission_count', 1)
            ->assertJsonPath('meta.idempotent_replay', true);
        $this->assertStringContainsString('idempotent', strtolower($replay->json('message')));

        // Replaying must not duplicate audit events, reviews or notifications.
        $this->assertSame(1, AuditLog::where('action', 'report.submitted')->where('auditable_id', $report->id)->count());
        $this->assertSame(1, Notification::where('user_id', $this->reviewer->id)->where('type', 'report.submitted')->count());
        $this->assertSame(1, $report->fresh()->submission_count);

        // A different key (or no key) while the report is already submitted is a state conflict.
        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'another-key'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'SUBMITTED');

        $this->postJson("/api/v1/reports/{$report->id}/submit")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // Start review: first call claims the report, the same reviewer's retry is a replay.
        Sanctum::actingAs($this->reviewer);
        $started = $this->postJson("/api/v1/reports/{$report->id}/start-review");
        $started->assertOk()
            ->assertJsonPath('data.status', 'UNDER_TECHNICAL_REVIEW')
            ->assertJsonPath('meta.idempotent_replay', false);

        $startReplay = $this->postJson("/api/v1/reports/{$report->id}/start-review");
        $startReplay->assertOk()
            ->assertJsonPath('data.status', 'UNDER_TECHNICAL_REVIEW')
            ->assertJsonPath('meta.idempotent_replay', true);

        $this->assertSame(1, ReportReview::where('calibration_report_id', $report->id)->where('stage', 'TECHNICAL')->count());
        $this->assertSame(1, AuditLog::where('action', 'report.review_started')->where('auditable_id', $report->id)->count());

        // A different reviewer cannot claim a report that is already under review.
        Sanctum::actingAs($this->reviewer2);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REVIEW_ALREADY_IN_PROGRESS')
            ->assertJsonPath('error.details.reviewer_id', $this->reviewer->id);

        // Customers and operations cannot start reviews.
        Sanctum::actingAs($this->ops);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(403);
    }

    public function test_review_not_started_and_report_incomplete_errors(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $report = $this->makeDraftReport($request, $this->engineer, $this->equipment);

        // A report whose measurements were lost cannot be submitted.
        Sanctum::actingAs($this->engineer);
        CalibrationMeasurement::where('calibration_report_version_id', $report->current_version_id)->delete();

        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'incomplete-1'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REPORT_INCOMPLETE');
        $this->assertSame('DRAFT', $report->fresh()->status);

        // Restore a measurement but blank the summary.
        $report->currentVersion->measurements()->create([
            'parameter_name' => 'Output power',
            'measured_value' => 100,
            'sequence' => 0,
        ]);
        CalibrationReportVersion::whereKey($report->current_version_id)->update(['summary' => '   ']);

        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'incomplete-2'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REPORT_INCOMPLETE');

        // Fix the summary and submit.
        CalibrationReportVersion::whereKey($report->current_version_id)->update(['summary' => 'Fixed summary text.']);
        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'complete-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED');

        // Reviewing without having started the review is rejected.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'SUBMITTED');

        // Simulate a report stuck in UNDER_TECHNICAL_REVIEW without a pending review record.
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertOk();
        ReportReview::where('calibration_report_id', $report->id)->delete();

        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'REVIEW_NOT_STARTED');

        // Invalid decision values are rejected by validation.
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['decision']]]);
    }

    public function test_return_for_correction_preserves_prior_version_and_requires_a_new_submission_key(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment], $this->customer);

        Sanctum::actingAs($this->engineer);
        $report = $this->makeDraftReport($request, $this->engineer, $this->equipment);
        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'cycle-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED');

        // Reviewer returns the report with comments.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertOk();

        $returned = $this->postJson("/api/v1/reports/{$report->id}/review", [
            'decision' => 'return',
            'comments' => 'Leakage current measurement is missing its unit and needs re-testing.',
        ]);
        $returned->assertOk()
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.technically_approved_by', null);

        $review = collect($returned->json('data.reviews'))->firstWhere('stage', 'TECHNICAL');
        $this->assertSame('RETURNED', $review['decision']);
        $this->assertSame('Leakage current measurement is missing its unit and needs re-testing.', $review['comments']);
        $this->assertSame($this->reviewer->id, $review['reviewer']['id']);

        $this->assertSame('RETURNED_FOR_CORRECTION', $request->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.returned_for_correction', 'auditable_id' => $report->id, 'user_id' => $this->reviewer->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer->id, 'type' => 'report.returned_for_correction']);

        // The author may edit again, but must create a revision before resubmitting.
        Sanctum::actingAs($this->engineer);
        $this->getJson("/api/v1/reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.permissions.can_edit', true)
            ->assertJsonPath('data.permissions.can_submit', false);

        foreach (['cycle-2', null] as $payload) {
            $this->postJson("/api/v1/reports/{$report->id}/submit", $payload === null ? [] : ['idempotency_key' => $payload])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'REVISION_REQUIRED');
        }

        // Retrying the original key of the already processed submission (no new draft) is a harmless replay
        // that reports the current state; nothing is submitted twice.
        $replay = $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'cycle-1']);
        $replay->assertOk()
            ->assertJsonPath('meta.idempotent_replay', true)
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.submission_count', 1);

        // Updating the draft creates version 2 and never modifies the submitted version 1.
        $correctedMeasurements = [
            ['parameter_name' => 'Output power', 'unit' => 'W', 'reference_value' => 100, 'measured_value' => 99.5, 'tolerance_min' => 95, 'tolerance_max' => 105],
            ['parameter_name' => 'Leakage current', 'unit' => 'uA', 'reference_value' => 10, 'measured_value' => 65, 'tolerance_min' => 0, 'tolerance_max' => 50],
        ];

        $update = $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Re-tested after replacing the mains cable; leakage still above limit.',
            'overall_result' => 'FAIL',
            'measurements' => $correctedMeasurements,
        ]));

        $update->assertOk()
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.current_version.version_number', 2)
            ->assertJsonPath('data.current_version.is_submitted', false)
            ->assertJsonPath('data.current_version.measurements.1.deviation', 55)
            ->assertJsonPath('data.current_version.measurements.1.passed', false)
            ->assertJsonPath('data.current_version.measurements.0.passed', true)
            ->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.permissions.can_submit', true);

        // Version 1 remains submitted with its original content and measurements.
        $version1 = CalibrationReportVersion::where('calibration_report_id', $report->id)->where('version_number', 1)->firstOrFail();
        $this->assertTrue($version1->is_submitted);
        $this->assertSame('All measured parameters were within the manufacturer tolerance.', $version1->summary);
        $this->assertSame('PASS', $version1->overall_result);
        $v1Measurements = CalibrationMeasurement::where('calibration_report_version_id', $version1->id)->orderBy('sequence')->get();
        $this->assertCount(2, $v1Measurements);
        $this->assertSame(8.2, $v1Measurements[1]->measured_value);
        $this->assertTrue($v1Measurements[1]->passed);

        $version2 = CalibrationReportVersion::where('calibration_report_id', $report->id)->where('version_number', 2)->firstOrFail();
        $this->assertFalse($version2->is_submitted);
        $this->assertSame('FAIL', $version2->overall_result);

        // A second draft update edits version 2 in place (still only 2 versions).
        $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Re-tested after replacing the mains cable; leakage within limit after repair.',
            'overall_result' => 'PASS',
            'measurements' => [
                ['parameter_name' => 'Output power', 'unit' => 'W', 'reference_value' => 100, 'measured_value' => 99.5, 'tolerance_min' => 95, 'tolerance_max' => 105],
                ['parameter_name' => 'Leakage current', 'unit' => 'uA', 'reference_value' => 10, 'measured_value' => 12, 'tolerance_min' => 0, 'tolerance_max' => 50],
            ],
        ]))->assertOk()
            ->assertJsonPath('data.current_version.version_number', 2)
            ->assertJsonCount(2, 'data.versions');

        $this->assertSame(2, $report->versions()->count());

        // Reusing the old idempotency key for the new revision is rejected.
        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'cycle-1'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED')
            ->assertJsonPath('error.details.current_status', 'RETURNED_FOR_CORRECTION');

        // Submitting the revision with a fresh key succeeds.
        $resubmit = $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'cycle-2']);
        $resubmit->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.submission_count', 2)
            ->assertJsonPath('data.current_version.version_number', 2)
            ->assertJsonPath('data.current_version.is_submitted', true)
            ->assertJsonPath('meta.idempotent_replay', false);
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        // The reviewed version reference is preserved on the earlier review record.
        $firstReview = ReportReview::where('calibration_report_id', $report->id)->where('stage', 'TECHNICAL')->orderBy('id')->firstOrFail();
        $this->assertSame($version1->id, $firstReview->calibration_report_version_id);

        // Technical approval and final approval of the corrected report.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$report->id}/review", [
            'decision' => 'approve',
            'comments' => 'Corrected measurements acceptable.',
        ])->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');

        Sanctum::actingAs($this->approver);
        $final = $this->postJson("/api/v1/reports/{$report->id}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Final approval after correction.',
        ]);
        $final->assertOk()
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED')
            ->assertJsonPath('data.overall_result', 'PASS')
            ->assertJsonPath('data.current_version.version_number', 2)
            ->assertJsonCount(2, 'data.versions');

        $this->assertSame(2, $report->fresh()->submission_count);
        $this->assertSame(2, AuditLog::where('action', 'report.submitted')->where('auditable_id', $report->id)->count());

        $reportAfter = $report->fresh();
        $this->assertSame($version2->id, $reportAfter->current_version_id);
        $this->assertSame($version2->id, $reportAfter->currentVersion->id);
        $this->assertSame($reportAfter->id, $reportAfter->certificate->calibration_report_id);
        $pdf = Storage::disk('certificates')->get($reportAfter->certificate->file_path);
        $this->assertStringContainsString('Leakage current', $pdf);
        // The certificate shows the corrected (version 2) measurement value, not the original one.
        $this->assertStringContainsString('65', $pdf);
    }

    public function test_final_approval_return_resets_technical_approval_and_requires_full_reapproval(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);

        $report = $this->makeSubmittedReport($request, $this->engineer, $this->equipment, [], 'final-return-1');
        $report = $this->approveTechnically($report, $this->reviewer, 'Technical review OK.');
        $this->assertSame('TECHNICALLY_APPROVED', $report->status);
        $this->assertSame($this->reviewer->id, $report->technically_approved_by_id);

        // Returning at final approval requires comments.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'return'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['comments']]]);

        $returned = $this->postJson("/api/v1/reports/{$report->id}/final-approval", [
            'decision' => 'return',
            'comments' => 'Next due date is wrong for a 6-month calibration interval.',
        ]);

        $returned->assertOk()
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.technically_approved_by', null)
            ->assertJsonPath('data.certificate', null);
        $this->assertNull($returned->json('data.technically_approved_at'));

        $fresh = $report->fresh();
        $this->assertNull($fresh->technically_approved_at);
        $this->assertNull($fresh->technically_approved_by_id);
        $this->assertSame('RETURNED_FOR_CORRECTION', $request->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.final_returned', 'auditable_id' => $report->id, 'user_id' => $this->approver->id]);

        $finalReturnReview = ReportReview::where('calibration_report_id', $report->id)->where('stage', 'FINAL')->firstOrFail();
        $this->assertSame('RETURNED', $finalReturnReview->decision);
        $this->assertSame($this->approver->id, $finalReturnReview->reviewer_id);
        $this->assertSame('Next due date is wrong for a 6-month calibration interval.', $finalReturnReview->comments);
        $this->assertNotNull($finalReturnReview->decided_at);

        // Engineer corrects the draft (new version) and resubmits with a new key.
        Sanctum::actingAs($this->engineer);
        $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'next_due_date' => Carbon::today()->addMonths(6)->toDateString(),
        ]))->assertOk()
            ->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION')
            ->assertJsonPath('data.current_version.version_number', 2);

        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'final-return-2'])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.submission_count', 2);
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        // Without a new technical approval the final approver cannot approve.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve', 'comments' => 'Too early.'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // Full technical review is required again.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$report->id}/review", [
            'decision' => 'approve',
            'comments' => 'Corrected due date verified.',
        ])->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');

        Sanctum::actingAs($this->approver);
        $final = $this->postJson("/api/v1/reports/{$report->id}/final-approval", [
            'decision' => 'approve',
            'comments' => 'Approved after correction.',
        ]);

        $final->assertOk()
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED')
            ->assertJsonPath('data.certificate.status', 'ISSUED');
        $this->assertSame('CERTIFICATE_ISSUED', $request->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 1);

        $this->equipment->refresh();
        $this->assertSame(Carbon::today()->addMonths(6)->toDateString(), $this->equipment->next_calibration_due_date->format('Y-m-d'));

        // Review history in chronological order: technical approval, final return,
        // second technical approval, final approval.
        $reviews = ReportReview::where('calibration_report_id', $report->id)->orderBy('id')->get();
        $this->assertCount(4, $reviews);
        $this->assertSame(['TECHNICAL', 'FINAL', 'TECHNICAL', 'FINAL'], $reviews->pluck('stage')->all());
        $this->assertSame(['APPROVED', 'RETURNED', 'APPROVED', 'APPROVED'], $reviews->pluck('decision')->all());
    }

    public function test_multi_item_request_status_is_derived_from_item_reports_and_issues_one_certificate_per_equipment(): void
    {
        $equipment2 = $this->makeEquipment($this->org, $this->branch, [
            'name' => 'Patient Monitor',
            'serial_number' => 'SN-MON-300',
            'equipment_operational_status' => EquipmentStatus::MAINTENANCE,
        ]);

        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment, $equipment2], $this->customer);

        // --------------------------------------------------------- two drafts
        Sanctum::actingAs($this->engineer);
        $report1 = $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(201)->json('data');
        $report2 = $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($equipment2, [
            'summary' => 'Monitor passed all electrical safety and performance checks.',
        ]))->assertStatus(201)->json('data');

        $r1 = $report1['id'];
        $r2 = $report2['id'];

        // Submit item 1 -> request REPORT_SUBMITTED.
        $this->postJson("/api/v1/reports/{$r1}/submit", ['idempotency_key' => 'multi-r1-submit'])
            ->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        // Item 2 is still a draft; request stays REPORT_SUBMITTED.
        $this->postJson("/api/v1/reports/{$r2}/submit", ['idempotency_key' => 'multi-r2-submit'])
            ->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        // ------------------------------------------------- technical reviews
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$r1}/start-review")->assertOk();
        $this->assertSame('TECHNICAL_REVIEW', $request->fresh()->status);

        $this->postJson("/api/v1/reports/{$r1}/review", ['decision' => 'approve', 'comments' => 'Item 1 OK.'])
            ->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');
        // Item 2 is not yet technically approved -> request falls back to REPORT_SUBMITTED.
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        $this->postJson("/api/v1/reports/{$r2}/start-review")->assertOk();
        $this->assertSame('TECHNICAL_REVIEW', $request->fresh()->status);

        $this->postJson("/api/v1/reports/{$r2}/review", ['decision' => 'approve', 'comments' => 'Item 2 OK.'])
            ->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');
        // All items technically approved -> TECHNICALLY_APPROVED.
        $this->assertSame('TECHNICALLY_APPROVED', $request->fresh()->status);

        // --------------------------------------------------- final approvals
        Sanctum::actingAs($this->approver);
        $final1 = $this->postJson("/api/v1/reports/{$r1}/final-approval", ['decision' => 'approve', 'comments' => 'Release item 1.']);
        $final1->assertOk()->assertJsonPath('data.status', 'CERTIFICATE_ISSUED');

        // Only one of two items certified -> request remains TECHNICALLY_APPROVED.
        $this->assertSame('TECHNICALLY_APPROVED', $request->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 1);

        // Only equipment 1 had its calibration dates updated.
        $this->equipment->refresh();
        $equipment2->refresh();
        $this->assertSame(Carbon::today()->toDateString(), $this->equipment->last_calibration_date->format('Y-m-d'));
        $this->assertNull($equipment2->last_calibration_date);
        $this->assertSame(EquipmentStatus::MAINTENANCE, $equipment2->equipment_operational_status);

        $final2 = $this->postJson("/api/v1/reports/{$r2}/final-approval", ['decision' => 'approve', 'comments' => 'Release item 2.']);
        $final2->assertOk()->assertJsonPath('data.status', 'CERTIFICATE_ISSUED');

        // Once every item is certified the request becomes CERTIFICATE_ISSUED.
        $this->assertSame('CERTIFICATE_ISSUED', $request->fresh()->status);
        $this->assertDatabaseCount('certificate_records', 2);

        $cert1 = $final1->json('data.certificate');
        $cert2 = $final2->json('data.certificate');
        $this->assertNotSame($cert1['certificate_number'], $cert2['certificate_number']);
        $this->assertNotSame($cert1['verification_code'], $cert2['verification_code']);

        // Customer sees both reports and both certificates on the request.
        Sanctum::actingAs($this->customer);
        $detail = $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $this->assertCount(2, $detail->json('data.reports'));
        $this->assertCount(2, $detail->json('data.certificates'));

        $certificates = $this->getJson('/api/v1/certificates')->assertOk();
        $this->assertSame(2, $certificates->json('meta.total'));
        $this->assertEqualsCanonicalizing(
            [$this->equipment->id, $equipment2->id],
            array_column(array_column($certificates->json('data'), 'equipment'), 'id')
        );
    }

    public function test_partial_technical_return_on_multi_item_request(): void
    {
        $equipment2 = $this->makeEquipment($this->org, $this->branch, ['name' => 'Patient Monitor', 'serial_number' => 'SN-MON-301']);
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment, $equipment2]);

        Sanctum::actingAs($this->engineer);
        $r1 = $this->makeSubmittedReport($request, $this->engineer, $this->equipment, [], 'partial-1');
        $r2 = $this->makeSubmittedReport($request, $this->engineer, $equipment2, [], 'partial-2');

        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$r1->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$r1->id}/review", ['decision' => 'return', 'comments' => 'Item 1 needs correction.'])
            ->assertOk()->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION');
        $this->assertSame('RETURNED_FOR_CORRECTION', $request->fresh()->status);

        // Item 2 can still be reviewed while item 1 waits for correction.
        $this->postJson("/api/v1/reports/{$r2->id}/start-review")->assertOk();
        $this->assertSame('RETURNED_FOR_CORRECTION', $request->fresh()->status);
        $this->postJson("/api/v1/reports/{$r2->id}/review", ['decision' => 'approve', 'comments' => 'Item 2 OK.'])
            ->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');
        $this->assertSame('RETURNED_FOR_CORRECTION', $request->fresh()->status);

        // After item 1 is corrected and resubmitted the request is back in review flow.
        Sanctum::actingAs($this->engineer);
        $this->putJson("/api/v1/reports/{$r1->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Corrected summary for item 1 with all tolerances verified.',
        ]))->assertOk()->assertJsonPath('data.current_version.version_number', 2);
        $this->postJson("/api/v1/reports/{$r1->id}/submit", ['idempotency_key' => 'partial-1-rev2'])
            ->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->assertSame('REPORT_SUBMITTED', $request->fresh()->status);

        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$r1->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$r1->id}/review", ['decision' => 'approve', 'comments' => 'Item 1 corrected.'])
            ->assertOk()->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');
        $this->assertSame('TECHNICALLY_APPROVED', $request->fresh()->status);
    }

    public function test_draft_editing_and_report_creation_rules(): void
    {
        $request = $this->makeScheduledRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $otherEquipment = $this->makeEquipment($this->org, $this->branch, ['name' => 'Not On Request', 'serial_number' => 'SN-OTHER-900']);

        // Reports can only be created once the work has started.
        Sanctum::actingAs($this->engineer);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'SCHEDULED');

        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")->assertOk();

        // Equipment must be part of the request.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($otherEquipment))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['equipment_id']]]);

        // Report content validation.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", [
            'equipment_id' => $this->equipment->id,
            'calibration_date' => Carbon::tomorrow()->toDateString(),
            'next_due_date' => Carbon::yesterday()->toDateString(),
            'overall_result' => 'MAYBE',
            'summary' => 'abc',
            'measurements' => [],
        ])->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['calibration_date', 'next_due_date', 'overall_result', 'summary', 'measurements']]]);

        // Tolerance range must be coherent; measurement values are required.
        $payload = $this->reportPayload($this->equipment, [
            'measurements' => [
                ['parameter_name' => 'Output power', 'measured_value' => 99, 'tolerance_min' => 105, 'tolerance_max' => 95],
            ],
        ]);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $payload)
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['measurements.0.tolerance_max']]]);

        // Engineer 2 cannot create a report on a request they are not assigned to.
        Sanctum::actingAs($this->engineer2);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(403);

        // Author creates the draft and can update it via PUT and PATCH.
        Sanctum::actingAs($this->engineer);
        $reportId = $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(201)->json('data.id');

        $this->putJson("/api/v1/reports/{$reportId}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Updated summary for the draft.',
            'overall_result' => 'INCONCLUSIVE',
        ]))->assertOk()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.overall_result', 'INCONCLUSIVE')
            ->assertJsonPath('data.current_version.summary', 'Updated summary for the draft.')
            ->assertJsonPath('data.current_version.version_number', 1)
            ->assertJsonCount(1, 'data.versions');

        $this->patchJson("/api/v1/reports/{$reportId}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Patched summary for the draft.',
            'environmental_conditions' => ['temperature_c' => 21.5, 'humidity_percent' => 50],
            'standards_used' => [],
        ]))->assertOk()
            ->assertJsonPath('data.current_version.summary', 'Patched summary for the draft.')
            ->assertJsonPath('data.current_version.environmental_conditions.temperature_c', 21.5)
            ->assertJsonPath('data.current_version.standards_used', null);

        // Other engineers, operations and customers cannot edit or submit the draft.
        foreach ([$this->engineer2, $this->ops, $this->customer] as $user) {
            Sanctum::actingAs($user);
            $this->putJson("/api/v1/reports/{$reportId}/draft", $this->reportPayload($this->equipment))
                ->assertStatus(403);
            $this->postJson("/api/v1/reports/{$reportId}/submit")
                ->assertStatus(403);
        }

        // Ops and customers may still read the report.
        Sanctum::actingAs($this->ops);
        $this->getJson("/api/v1/reports/{$reportId}")->assertOk()->assertJsonPath('data.status', 'DRAFT');

        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/reports/{$reportId}")->assertStatus(403);
    }

    public function test_stale_writes_are_rejected_with_conflict_and_current_timestamp(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 10:00:00'));

        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $report = $this->makeDraftReport($request, $this->engineer, $this->equipment);

        Sanctum::actingAs($this->engineer);
        $loaded = $this->getJson("/api/v1/reports/{$report->id}")->assertOk();
        $originalUpdatedAt = $loaded->json('data.updated_at');
        $this->assertSame('2026-06-15T10:00:00.000000Z', $originalUpdatedAt);

        // Another client saves the draft five seconds later.
        $this->travelTo(Carbon::parse('2026-06-15 10:00:05'));
        $saved = $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Saved by client A.',
            'expected_updated_at' => $originalUpdatedAt,
        ]));
        $saved->assertOk();
        $newUpdatedAt = $saved->json('data.updated_at');
        $this->assertSame('2026-06-15T10:00:05.000000Z', $newUpdatedAt);

        // A second client still holding the original timestamp gets 409 STALE_WRITE.
        $this->travelTo(Carbon::parse('2026-06-15 10:00:09'));
        $stale = $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Stale overwrite attempt.',
            'expected_updated_at' => $originalUpdatedAt,
        ]));

        $stale->assertStatus(409)
            ->assertJsonPath('error.code', 'STALE_WRITE')
            ->assertJsonPath('error.details.entity', 'calibration_report')
            ->assertJsonPath('error.details.current_updated_at', $newUpdatedAt)
            ->assertJsonPath('error.details.expected_updated_at', $originalUpdatedAt);

        // Nothing was overwritten.
        $this->assertSame('Saved by client A.', $report->fresh()->currentVersion->summary);

        // Refreshing the timestamp resolves the conflict.
        $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Saved by client B after reload.',
            'expected_updated_at' => $newUpdatedAt,
        ]))->assertOk()->assertJsonPath('data.current_version.summary', 'Saved by client B after reload.');

        // Submit also supports the optimistic-concurrency guard.
        $staleSubmit = $this->postJson("/api/v1/reports/{$report->id}/submit", [
            'idempotency_key' => 'submit-after-save',
            'expected_updated_at' => $originalUpdatedAt,
        ]);
        $staleSubmit->assertStatus(409)->assertJsonPath('error.code', 'STALE_WRITE');
        $this->assertSame('DRAFT', $report->fresh()->status);

        $latestUpdatedAt = $report->fresh()->updated_at->toJSON();
        $this->travelTo(Carbon::parse('2026-06-15 10:00:20'));
        $this->postJson("/api/v1/reports/{$report->id}/submit", [
            'idempotency_key' => 'submit-after-save',
            'expected_updated_at' => $latestUpdatedAt,
        ])->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('meta.idempotent_replay', false);

        // An invalid timestamp is a validation error.
        $this->postJson("/api/v1/reports/{$report->id}/submit", [
            'idempotency_key' => 'submit-after-save',
            'expected_updated_at' => 'not-a-date',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['expected_updated_at']]]);

        Carbon::setTestNow();
    }
}
