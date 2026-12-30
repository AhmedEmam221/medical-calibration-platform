<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\CalibrationMeasurement;
use App\Models\CalibrationReport;
use App\Models\CalibrationReportVersion;
use App\Models\CalibrationRequest;
use App\Models\ReportReview;
use App\Models\User;
use App\Support\CalibrationStatus;
use App\Support\ReportStatus;
use App\Support\ReviewDecision;
use App\Support\ReviewStage;
use App\Support\Roles;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CalibrationReportService
{
    public function __construct(
        private WorkflowService $workflow,
        private AuditService $audit,
        private NotificationService $notifications,
        private CertificateService $certificates
    ) {
    }

    /**
     * Creates a DRAFT report (version 1) for one equipment item of a calibration request.
     */
    public function createReport(CalibrationRequest $request, User $actor, array $data): CalibrationReport
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            $request = $this->lockRequest($request->id);

            if (! $actor->isAdmin() && ! $actor->isActiveAssignee($request->id)) {
                throw ApiException::forbidden('Only the assigned engineer can create reports for this request.', 'FORBIDDEN');
            }

            $allowedStatuses = [
                CalibrationStatus::IN_PROGRESS,
                CalibrationStatus::REPORT_SUBMITTED,
                CalibrationStatus::TECHNICAL_REVIEW,
                CalibrationStatus::TECHNICALLY_APPROVED,
                CalibrationStatus::RETURNED_FOR_CORRECTION,
            ];

            if (! in_array($request->status, $allowedStatuses, true)) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Reports can only be created after work has started (current request status: {$request->status}).",
                    [
                        'entity' => 'calibration_request',
                        'current_status' => $request->status,
                        'allowed_current_statuses' => $allowedStatuses,
                    ]
                );
            }

            $equipmentId = (int) $data['equipment_id'];

            if (! $request->items()->where('equipment_id', $equipmentId)->exists()) {
                throw ValidationException::withMessages([
                    'equipment_id' => ['The selected equipment is not part of this calibration request.'],
                ]);
            }

            if (CalibrationReport::where('calibration_request_id', $request->id)->where('equipment_id', $equipmentId)->exists()) {
                throw ApiException::conflict(
                    'REPORT_ALREADY_EXISTS',
                    'A calibration report already exists for this equipment on this request.',
                    ['calibration_request_id' => $request->id, 'equipment_id' => $equipmentId]
                );
            }

            $report = CalibrationReport::create([
                'calibration_request_id' => $request->id,
                'equipment_id' => $equipmentId,
                'engineer_id' => $actor->id,
                'status' => ReportStatus::DRAFT,
                'submission_count' => 0,
            ]);

            $version = $report->versions()->create(array_merge([
                'version_number' => 1,
                'created_by_id' => $actor->id,
                'is_submitted' => false,
            ], $this->versionFields($data)));

            $this->replaceMeasurements($version, $data['measurements'] ?? []);

            $report->current_version_id = $version->id;
            $this->syncHeader($report, $version);
            $report->save();

            $this->audit->log('report.created', $report, [], [
                'calibration_request_id' => $request->id,
                'equipment_id' => $equipmentId,
                'engineer_id' => $actor->id,
                'status' => $report->status,
                'version_number' => $version->version_number,
                'overall_result' => $report->overall_result,
                'measurements_count' => count($data['measurements'] ?? []),
            ], "Draft report created for {$request->request_number}.", $actor);

            return $report->fresh();
        });
    }

    /**
     * Creates or updates the working draft of a report (DRAFT or RETURNED_FOR_CORRECTION).
     * Submitted versions are never modified: correcting a returned report creates a new version.
     */
    public function updateDraft(CalibrationReport $report, User $actor, array $data, ?string $expectedUpdatedAt = null): CalibrationReport
    {
        return DB::transaction(function () use ($report, $actor, $data, $expectedUpdatedAt) {
            $report = $this->lockReport($report->id);

            if ((int) $report->engineer_id !== (int) $actor->id) {
                throw ApiException::forbidden('Only the engineer who authored this report can edit its draft.', 'FORBIDDEN');
            }

            $this->assertNotStale($report, $expectedUpdatedAt);

            if (! in_array($report->status, ReportStatus::EDITABLE, true)) {
                throw ApiException::conflict(
                    'REPORT_LOCKED',
                    "Reports in {$report->status} status can no longer be edited.",
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'allowed_current_statuses' => ReportStatus::EDITABLE,
                    ]
                );
            }

            // versions() carries a default ascending order; clear it before asking for the latest one.
            $latest = $report->versions()->reorder()->orderByDesc('version_number')->first();

            // Only one unsubmitted working version may exist at a time.
            $version = ($latest && ! $latest->is_submitted) ? $latest : null;
            $createdNewVersion = false;

            if (! $version) {
                $version = $report->versions()->create([
                    'version_number' => ($latest ? $latest->version_number : 0) + 1,
                    'created_by_id' => $actor->id,
                    'is_submitted' => false,
                ]);
                $createdNewVersion = true;
            }

            $version->fill($this->versionFields($data));
            $version->save();

            $this->replaceMeasurements($version, $data['measurements'] ?? []);

            $report->current_version_id = $version->id;
            $this->syncHeader($report, $version);
            $report->save();
            $report->touch();

            $this->audit->log('report.draft_updated', $report, [], [
                'status' => $report->status,
                'version_number' => $version->version_number,
                'new_version' => $createdNewVersion,
                'overall_result' => $report->overall_result,
                'calibration_date' => $report->calibration_date ? $report->calibration_date->format('Y-m-d') : null,
                'next_due_date' => $report->next_due_date ? $report->next_due_date->format('Y-m-d') : null,
                'measurements_count' => count($data['measurements'] ?? []),
            ], $createdNewVersion
                ? "New draft version {$version->version_number} created for report #{$report->id}."
                : "Draft version {$version->version_number} updated for report #{$report->id}.", $actor);

            return $report->fresh();
        });
    }

    /**
     * Submits the current working draft for technical review.
     *
     * Idempotency: a repeated submit with the same idempotency_key as the latest successful
     * submission is acknowledged with the current report state (meta.idempotent_replay = true)
     * as long as no new unsubmitted draft version exists. A new submission cycle after a
     * return-for-correction must use a new idempotency key (or omit it).
     *
     * @return array{0: CalibrationReport, 1: bool} [report, replayed]
     */
    public function submit(CalibrationReport $report, User $actor, ?string $idempotencyKey = null, ?string $expectedUpdatedAt = null): array
    {
        return DB::transaction(function () use ($report, $actor, $idempotencyKey, $expectedUpdatedAt) {
            $report = $this->lockReport($report->id);
            $report->load(['currentVersion.measurements', 'request', 'equipment']);

            if ((int) $report->engineer_id !== (int) $actor->id) {
                throw ApiException::forbidden('Only the engineer who authored this report can submit it.', 'FORBIDDEN');
            }

            $key = ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey : null;
            $hasUnsubmittedDraft = $report->currentVersion && ! $report->currentVersion->is_submitted;

            // Idempotent replay of an already acknowledged submission.
            if ($key !== null
                && $report->last_submission_key === $key
                && $report->submission_count > 0
                && ! $hasUnsubmittedDraft) {
                return [$report->fresh(), true];
            }

            // A new submission cycle (e.g. after a return for correction + draft update)
            // must not reuse the idempotency key of the previous submission.
            if ($key !== null && $report->last_submission_key === $key) {
                throw ApiException::conflict(
                    'IDEMPOTENCY_KEY_REUSED',
                    'This idempotency_key was already used for a previous submission. Use a new idempotency_key when submitting a new version.',
                    [
                        'entity' => 'calibration_report',
                        'report_id' => $report->id,
                        'current_status' => $report->status,
                        'updated_at' => $report->updated_at->toJSON(),
                    ]
                );
            }

            if (! in_array($report->status, ReportStatus::EDITABLE, true)) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Report cannot be submitted from {$report->status} status.",
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'target_status' => ReportStatus::SUBMITTED,
                        'allowed_transitions' => ReportStatus::allowedTransitionsFrom($report->status),
                        'updated_at' => $report->updated_at->toJSON(),
                    ]
                );
            }

            if ($report->status === ReportStatus::RETURNED_FOR_CORRECTION && ! $hasUnsubmittedDraft) {
                throw ApiException::conflict(
                    'REVISION_REQUIRED',
                    'This report was returned for correction. Update the draft (PUT /reports/{id}/draft) before resubmitting.',
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'updated_at' => $report->updated_at->toJSON(),
                    ]
                );
            }

            $this->assertNotStale($report, $expectedUpdatedAt);

            $version = $report->currentVersion;
            if (! $version || $version->measurements->count() === 0) {
                throw ApiException::unprocessable('REPORT_INCOMPLETE', 'The report must contain at least one measurement before it can be submitted.');
            }
            if (! $version->summary || trim($version->summary) === '' || ! $version->calibration_date || ! $version->next_due_date || ! $version->overall_result) {
                throw ApiException::unprocessable('REPORT_INCOMPLETE', 'The report is missing required content (summary, calibration date, next due date or overall result).');
            }

            $fromReportStatus = $report->status;

            $this->workflow->transitionReport($report, ReportStatus::SUBMITTED);
            $version->is_submitted = true;
            $version->submitted_at = now();
            $version->save();

            $report->submitted_at = now();
            $report->last_submitted_at = now();
            $report->submission_count = $report->submission_count + 1;
            $report->last_submission_key = $key;
            $report->save();

            $request = $this->lockRequest($report->calibration_request_id);
            $fromRequestStatus = $request->status;
            $sync = $this->workflow->syncRequestStatus($request);

            $this->audit->log('report.submitted', $report, [
                'status' => $fromReportStatus,
                'request_status' => $fromRequestStatus,
            ], [
                'status' => $report->status,
                'request_status' => $request->status,
                'version_number' => $version->version_number,
                'submission_count' => $report->submission_count,
                'overall_result' => $report->overall_result,
                'idempotency_key_used' => $key !== null,
            ], "Report #{$report->id} (version {$version->version_number}) submitted for {$request->request_number}.", $actor);

            $this->notifications->notifyRoles(
                [Roles::TECHNICAL_REVIEWER, Roles::ADMIN],
                'report.submitted',
                'Report submitted for technical review',
                "{$request->request_number} - {$report->equipment->name}: report submitted by {$actor->name}.",
                [
                    'report_id' => $report->id,
                    'request_id' => $request->id,
                    'request_number' => $request->request_number,
                    'equipment_id' => $report->equipment_id,
                ],
                $actor->id
            );

            return [$report->fresh(), false];
        });
    }

    /**
     * SUBMITTED -> UNDER_TECHNICAL_REVIEW. A technical reviewer (or admin) claims the report.
     *
     * @return array{0: CalibrationReport, 1: bool} [report, replayed]
     */
    public function startReview(CalibrationReport $report, User $actor): array
    {
        return DB::transaction(function () use ($report, $actor) {
            $report = $this->lockReport($report->id);
            $report->load(['request', 'equipment']);

            if ((int) $report->engineer_id === (int) $actor->id) {
                throw ApiException::forbidden('You cannot review a report you authored.', 'SELF_APPROVAL_FORBIDDEN');
            }

            if ($report->status === ReportStatus::UNDER_TECHNICAL_REVIEW) {
                $pending = $report->reviews()
                    ->reorder('id', 'desc')
                    ->where('stage', ReviewStage::TECHNICAL)
                    ->where('decision', ReviewDecision::PENDING)
                    ->first();

                if ($pending && (int) $pending->reviewer_id === (int) $actor->id) {
                    return [$report->fresh(), true];
                }

                throw ApiException::conflict(
                    'REVIEW_ALREADY_IN_PROGRESS',
                    'This report is already under technical review by another reviewer.',
                    ['reviewer_id' => $pending ? $pending->reviewer_id : null]
                );
            }

            if ($report->status !== ReportStatus::SUBMITTED) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Technical review can only be started for SUBMITTED reports (current status: {$report->status}).",
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'target_status' => ReportStatus::UNDER_TECHNICAL_REVIEW,
                        'allowed_transitions' => ReportStatus::allowedTransitionsFrom($report->status),
                    ]
                );
            }

            $fromReportStatus = $report->status;
            $this->workflow->transitionReport($report, ReportStatus::UNDER_TECHNICAL_REVIEW);

            $review = ReportReview::create([
                'calibration_report_id' => $report->id,
                'calibration_report_version_id' => $report->current_version_id,
                'reviewer_id' => $actor->id,
                'stage' => ReviewStage::TECHNICAL,
                'decision' => ReviewDecision::PENDING,
                'started_at' => now(),
            ]);

            $request = $this->lockRequest($report->calibration_request_id);
            $fromRequestStatus = $request->status;
            $sync = $this->workflow->syncRequestStatus($request);

            $this->audit->log('report.review_started', $report, [
                'status' => $fromReportStatus,
                'request_status' => $fromRequestStatus,
            ], [
                'status' => $report->status,
                'request_status' => $request->status,
                'review_id' => $review->id,
                'version_number' => $report->currentVersion ? $report->currentVersion->version_number : null,
            ], "Technical review started for report #{$report->id}.", $actor);

            $engineer = User::find($report->engineer_id);
            if ($engineer) {
                $this->notifications->notify(
                    $engineer,
                    'report.review_started',
                    'Technical review started',
                    "{$actor->name} started the technical review of your report for {$report->equipment->name} ({$request->request_number}).",
                    ['report_id' => $report->id, 'request_id' => $request->id, 'request_number' => $request->request_number]
                );
            }

            return [$report->fresh(), false];
        });
    }

    /**
     * Technical review decision: approve -> TECHNICALLY_APPROVED, return -> RETURNED_FOR_CORRECTION.
     */
    public function reviewTechnical(CalibrationReport $report, User $actor, string $decision, ?string $comments): CalibrationReport
    {
        return DB::transaction(function () use ($report, $actor, $decision, $comments) {
            $report = $this->lockReport($report->id);
            $report->load(['request', 'equipment', 'currentVersion']);

            if ((int) $report->engineer_id === (int) $actor->id) {
                throw ApiException::forbidden('You cannot review or approve a report you authored.', 'SELF_APPROVAL_FORBIDDEN');
            }

            if ($report->status !== ReportStatus::UNDER_TECHNICAL_REVIEW) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "A technical review decision can only be recorded while the report is UNDER_TECHNICAL_REVIEW (current status: {$report->status}).",
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'allowed_transitions' => ReportStatus::allowedTransitionsFrom($report->status),
                    ]
                );
            }

            $pending = $report->reviews()
                ->reorder('id', 'desc')
                ->where('stage', ReviewStage::TECHNICAL)
                ->where('decision', ReviewDecision::PENDING)
                ->first();

            if (! $pending) {
                throw ApiException::conflict('REVIEW_NOT_STARTED', 'Technical review has not been started for this report. Call POST /api/v1/reports/{id}/start-review first.');
            }

            $approve = $decision === ReviewDecision::ACTION_APPROVE;
            $fromReportStatus = $report->status;

            if ($approve) {
                $this->workflow->transitionReport($report, ReportStatus::TECHNICALLY_APPROVED);
                $report->technically_approved_at = now();
                $report->technically_approved_by_id = $actor->id;
                $report->save();
            } else {
                $this->workflow->transitionReport($report, ReportStatus::RETURNED_FOR_CORRECTION);
            }

            $pending->reviewer_id = $actor->id;
            $pending->decision = $approve ? ReviewDecision::APPROVED : ReviewDecision::RETURNED;
            $pending->comments = $comments;
            $pending->decided_at = now();
            $pending->save();

            $request = $this->lockRequest($report->calibration_request_id);
            $fromRequestStatus = $request->status;
            $sync = $this->workflow->syncRequestStatus($request);

            $action = $approve ? 'report.technically_approved' : 'report.returned_for_correction';
            $this->audit->log($action, $report, [
                'status' => $fromReportStatus,
                'request_status' => $fromRequestStatus,
            ], [
                'status' => $report->status,
                'request_status' => $request->status,
                'review_id' => $pending->id,
                'decision' => $pending->decision,
                'comments' => $comments,
                'version_number' => $report->currentVersion ? $report->currentVersion->version_number : null,
            ], $approve
                ? "Report #{$report->id} technically approved."
                : "Report #{$report->id} returned for correction.", $actor);

            $this->notifyEngineerAndOperations($report, $request, $type = $approve ? 'report.technically_approved' : 'report.returned_for_correction',
                $approve ? 'Report technically approved' : 'Report returned for correction',
                $approve
                    ? "Your report for {$report->equipment->name} ({$request->request_number}) passed technical review."
                    : "Your report for {$report->equipment->name} ({$request->request_number}) was returned for correction: {$comments}",
                ['comments' => $comments, 'review_id' => $pending->id],
                $actor
            );

            return $report->fresh();
        });
    }

    /**
     * Final approval decision.
     *  approve -> report FINAL_APPROVED -> certificate issued -> CERTIFICATE_ISSUED
     *  return  -> report RETURNED_FOR_CORRECTION (requires a new revision and re-approval)
     */
    public function finalApproval(CalibrationReport $report, User $actor, string $decision, ?string $comments): CalibrationReport
    {
        return DB::transaction(function () use ($report, $actor, $decision, $comments) {
            $report = $this->lockReport($report->id);
            $report->load(['request', 'equipment', 'currentVersion.measurements', 'currentVersion']);

            if ((int) $report->engineer_id === (int) $actor->id) {
                throw ApiException::forbidden('You cannot approve a report you authored.', 'SELF_APPROVAL_FORBIDDEN');
            }

            if ($report->technically_approved_by_id !== null && (int) $report->technically_approved_by_id === (int) $actor->id) {
                throw ApiException::forbidden(
                    'Final approval must be performed by a different person than the one who technically approved the report.',
                    'SEPARATION_OF_DUTIES_VIOLATION'
                );
            }

            if ($report->status !== ReportStatus::TECHNICALLY_APPROVED || $report->technically_approved_by_id === null) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Final approval can only be recorded for TECHNICALLY_APPROVED reports (current status: {$report->status}).",
                    [
                        'entity' => 'calibration_report',
                        'current_status' => $report->status,
                        'allowed_transitions' => ReportStatus::allowedTransitionsFrom($report->status),
                    ]
                );
            }

            $request = $this->lockRequest($report->calibration_request_id);
            $approve = $decision === ReviewDecision::ACTION_APPROVE;
            $fromReportStatus = $report->status;
            $fromRequestStatus = $request->status;

            $review = ReportReview::create([
                'calibration_report_id' => $report->id,
                'calibration_report_version_id' => $report->current_version_id,
                'reviewer_id' => $actor->id,
                'stage' => ReviewStage::FINAL,
                'decision' => $approve ? ReviewDecision::APPROVED : ReviewDecision::RETURNED,
                'comments' => $comments,
                'started_at' => now(),
                'decided_at' => now(),
            ]);

            if (! $approve) {
                $this->workflow->transitionReport($report, ReportStatus::RETURNED_FOR_CORRECTION);
                $report->technically_approved_at = null;
                $report->technically_approved_by_id = null;
                $report->save();

                $sync = $this->workflow->syncRequestStatus($request);

                $this->audit->log('report.final_returned', $report, [
                    'status' => $fromReportStatus,
                    'request_status' => $fromRequestStatus,
                ], [
                    'status' => $report->status,
                    'request_status' => $request->status,
                    'review_id' => $review->id,
                    'comments' => $comments,
                ], "Report #{$report->id} returned for correction at final approval.", $actor);

                $this->notifyEngineerAndOperations(
                    $report,
                    $request,
                    'report.final_returned',
                    'Report returned for correction at final approval',
                    "Your report for {$report->equipment->name} ({$request->request_number}) was returned at final approval: {$comments}",
                    ['comments' => $comments, 'review_id' => $review->id],
                    $actor
                );

                return $report->fresh();
            }

            // 1. Report: TECHNICALLY_APPROVED -> FINAL_APPROVED
            $this->workflow->transitionReport($report, ReportStatus::FINAL_APPROVED);
            $report->final_approved_at = now();
            $report->final_approved_by_id = $actor->id;
            $report->save();

            // 2. Issue the certificate (creates record + PDF, updates equipment calibration dates only).
            $certificate = $this->certificates->issue($report, $actor, $request);

            // 3. Report: FINAL_APPROVED -> CERTIFICATE_ISSUED
            $this->workflow->transitionReport($report, ReportStatus::CERTIFICATE_ISSUED);
            $report->save();

            // 4. Request status: FINAL_APPROVED -> CERTIFICATE_ISSUED once every report is certified.
            if ($this->workflow->allReportsCertified($request)) {
                $this->workflow->transitionRequest($request, CalibrationStatus::FINAL_APPROVED);
                $this->workflow->transitionRequest($request, CalibrationStatus::CERTIFICATE_ISSUED);
                $sync = ['from' => $fromRequestStatus, 'to' => $request->status, 'changed' => $fromRequestStatus !== $request->status];
            } else {
                $sync = $this->workflow->syncRequestStatus($request);
            }

            $this->audit->log('report.final_approved', $report, [
                'status' => $fromReportStatus,
                'request_status' => $fromRequestStatus,
            ], [
                'status' => $report->status,
                'request_status' => $request->status,
                'review_id' => $review->id,
                'comments' => $comments,
                'certificate_id' => $certificate->id,
                'certificate_number' => $certificate->certificate_number,
            ], "Report #{$report->id} finally approved; certificate {$certificate->certificate_number} issued.", $actor);

            $this->audit->log('certificate.issued', $certificate, [], [
                'certificate_number' => $certificate->certificate_number,
                'verification_code' => $certificate->verification_code,
                'calibration_report_id' => $report->id,
                'calibration_request_id' => $request->id,
                'equipment_id' => $report->equipment_id,
                'organization_id' => $request->organization_id,
                'status' => $certificate->status,
            ], "Certificate {$certificate->certificate_number} issued.", $actor);

            // 5. Notifications: engineer, operations and the customer organization.
            $this->notifyEngineerAndOperations(
                $report,
                $request,
                'report.final_approved',
                'Report finally approved & certificate issued',
                "Report for {$report->equipment->name} ({$request->request_number}) received final approval. Certificate {$certificate->certificate_number} has been issued.",
                ['certificate_id' => $certificate->id, 'certificate_number' => $certificate->certificate_number],
                $actor
            );

            $this->notifications->notifyOrganizationCustomers(
                $request->organization_id,
                'certificate.issued',
                'Calibration certificate issued',
                "Certificate {$certificate->certificate_number} has been issued for {$report->equipment->name} (request {$request->request_number}).",
                [
                    'certificate_id' => $certificate->id,
                    'certificate_number' => $certificate->certificate_number,
                    'request_id' => $request->id,
                    'equipment_id' => $report->equipment_id,
                ],
                $actor->id
            );

            return $report->fresh();
        });
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                           */
    /* ------------------------------------------------------------------ */

    private function assertNotStale(CalibrationReport $report, ?string $expectedUpdatedAt): void
    {
        if ($expectedUpdatedAt === null) {
            return;
        }

        try {
            $expected = Carbon::parse($expectedUpdatedAt);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'expected_updated_at' => ['The expected_updated_at value is not a valid timestamp.'],
            ]);
        }

        if ($report->updated_at->ne($expected)) {
            throw ApiException::conflict(
                'STALE_WRITE',
                'The report was modified by another request. Reload the latest version and try again.',
                [
                    'entity' => 'calibration_report',
                    'report_id' => $report->id,
                    'current_status' => $report->status,
                    'current_updated_at' => $report->updated_at->toJSON(),
                    'expected_updated_at' => $expectedUpdatedAt,
                ]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function versionFields(array $data): array
    {
        $environmental = $data['environmental_conditions'] ?? null;
        if (is_array($environmental) && count(array_filter($environmental, fn ($v) => $v !== null && $v !== '')) === 0) {
            $environmental = null;
        }

        $standards = $data['standards_used'] ?? null;
        if (is_array($standards) && count($standards) === 0) {
            $standards = null;
        }

        return [
            'calibration_date' => $data['calibration_date'],
            'next_due_date' => $data['next_due_date'],
            'overall_result' => $data['overall_result'],
            'summary' => $data['summary'],
            'environmental_conditions' => $environmental,
            'standards_used' => $standards,
        ];
    }

    private function syncHeader(CalibrationReport $report, CalibrationReportVersion $version): void
    {
        $report->overall_result = $version->overall_result;
        $report->calibration_date = $version->calibration_date;
        $report->next_due_date = $version->next_due_date;
    }

    /**
     * Replaces the measurements of a working draft and derives deviation/passed server-side.
     */
    private function replaceMeasurements(CalibrationReportVersion $version, array $measurements): void
    {
        CalibrationMeasurement::where('calibration_report_version_id', $version->id)->delete();

        foreach (array_values($measurements) as $index => $row) {
            $reference = isset($row['reference_value']) && $row['reference_value'] !== null ? (float) $row['reference_value'] : null;
            $measured = isset($row['measured_value']) && $row['measured_value'] !== null ? (float) $row['measured_value'] : null;
            $toleranceMin = isset($row['tolerance_min']) && $row['tolerance_min'] !== null ? (float) $row['tolerance_min'] : null;
            $toleranceMax = isset($row['tolerance_max']) && $row['tolerance_max'] !== null ? (float) $row['tolerance_max'] : null;

            $deviation = ($reference !== null && $measured !== null) ? round($measured - $reference, 6) : null;

            $passed = null;
            if ($measured !== null && ($toleranceMin !== null || $toleranceMax !== null)) {
                $passed = ($toleranceMin === null || $measured >= $toleranceMin)
                    && ($toleranceMax === null || $measured <= $toleranceMax);
            }

            $version->measurements()->create([
                'parameter_name' => $row['parameter_name'],
                'unit' => isset($row['unit']) ? $row['unit'] : null,
                'reference_value' => $reference,
                'measured_value' => $measured,
                'tolerance_min' => $toleranceMin,
                'tolerance_max' => $toleranceMax,
                'deviation' => $deviation,
                'passed' => $passed,
                'remarks' => isset($row['remarks']) ? $row['remarks'] : null,
                'sequence' => $index,
            ]);
        }
    }

    private function notifyEngineerAndOperations(
        CalibrationReport $report,
        CalibrationRequest $request,
        string $type,
        string $title,
        string $body,
        array $extra = [],
        ?User $except = null
    ): void {
        $payload = array_merge([
            'report_id' => $report->id,
            'request_id' => $request->id,
            'request_number' => $request->request_number,
            'equipment_id' => $report->equipment_id,
        ], $extra);

        $engineer = User::find($report->engineer_id);
        if ($engineer) {
            $this->notifications->notify($engineer, $type, $title, $body, $payload);
        }

        $this->notifications->notifyRoles(
            [Roles::CUSTOMER_SERVICE, Roles::ADMIN],
            $type,
            $title,
            $body,
            $payload,
            $except ? $except->id : null
        );
    }

    private function lockReport(int $id): CalibrationReport
    {
        return CalibrationReport::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function lockRequest(int $id): CalibrationRequest
    {
        return CalibrationRequest::whereKey($id)->lockForUpdate()->firstOrFail();
    }
}
