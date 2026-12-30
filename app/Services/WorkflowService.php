<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Support\CalibrationStatus;
use App\Support\ReportStatus;

/**
 * Single source of truth for workflow state transitions.
 * Every status change in the application goes through this class.
 */
class WorkflowService
{
    public function transitionRequest(CalibrationRequest $request, string $to): CalibrationRequest
    {
        $from = $request->status;

        if ($from === $to) {
            return $request;
        }

        if (! CalibrationStatus::canTransition($from, $to)) {
            throw ApiException::conflict(
                'INVALID_STATE_TRANSITION',
                "Calibration request cannot move from {$from} to {$to}.",
                [
                    'entity' => 'calibration_request',
                    'current_status' => $from,
                    'target_status' => $to,
                    'allowed_transitions' => CalibrationStatus::allowedTransitionsFrom($from),
                ]
            );
        }

        $request->status = $to;
        $request->save();

        return $request;
    }

    public function transitionReport(CalibrationReport $report, string $to): CalibrationReport
    {
        $from = $report->status;

        if ($from === $to) {
            return $report;
        }

        if (! ReportStatus::canTransition($from, $to)) {
            throw ApiException::conflict(
                'INVALID_STATE_TRANSITION',
                "Calibration report cannot move from {$from} to {$to}.",
                [
                    'entity' => 'calibration_report',
                    'current_status' => $from,
                    'target_status' => $to,
                    'allowed_transitions' => ReportStatus::allowedTransitionsFrom($from),
                ]
            );
        }

        $report->status = $to;
        $report->save();

        return $report;
    }

    /**
     * Computes what the request status should be, based on the current statuses of its reports.
     *
     * Priority:
     *   1. Any report returned for correction  -> RETURNED_FOR_CORRECTION
     *   2. Every request item reported and every report technically approved (or beyond)
     *                                          -> TECHNICALLY_APPROVED
     *   3. Any report under technical review  -> TECHNICAL_REVIEW
     *   4. Otherwise                          -> REPORT_SUBMITTED
     *
     * All-certified requests are handled explicitly by the final approval flow
     * (FINAL_APPROVED -> CERTIFICATE_ISSUED).
     */
    public function deriveRequestStatus(CalibrationRequest $request): string
    {
        $itemsCount = $request->items()->count();
        $reports = $request->reports()->get();

        if ($reports->contains('status', ReportStatus::RETURNED_FOR_CORRECTION)) {
            return CalibrationStatus::RETURNED_FOR_CORRECTION;
        }

        $approvedOrBeyond = [
            ReportStatus::TECHNICALLY_APPROVED,
            ReportStatus::FINAL_APPROVED,
            ReportStatus::CERTIFICATE_ISSUED,
        ];

        if ($itemsCount > 0
            && $reports->count() >= $itemsCount
            && $reports->every(fn ($report) => in_array($report->status, $approvedOrBeyond, true))) {
            return CalibrationStatus::TECHNICALLY_APPROVED;
        }

        if ($reports->contains('status', ReportStatus::UNDER_TECHNICAL_REVIEW)) {
            return CalibrationStatus::TECHNICAL_REVIEW;
        }

        return CalibrationStatus::REPORT_SUBMITTED;
    }

    /**
     * Moves the request to the derived status (or the explicitly given target).
     * Returns ['from' => ?string, 'to' => string, 'changed' => bool].
     *
     * @return array{from: ?string, to: string, changed: bool}
     */
    public function syncRequestStatus(CalibrationRequest $request, ?string $target = null): array
    {
        $target = $target ?? $this->deriveRequestStatus($request);
        $from = $request->status;

        if ($from === $target) {
            return ['from' => $from, 'to' => $target, 'changed' => false];
        }

        $this->transitionRequest($request, $target);

        return ['from' => $from, 'to' => $target, 'changed' => true];
    }

    public function allReportsCertified(CalibrationRequest $request): bool
    {
        $itemsCount = $request->items()->count();
        $reports = $request->reports()->get();

        return $itemsCount > 0
            && $reports->count() >= $itemsCount
            && $reports->every(fn ($report) => $report->status === ReportStatus::CERTIFICATE_ISSUED);
    }
}
