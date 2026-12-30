<?php

namespace App\Support;

/**
 * Calibration request workflow states and the transitions the backend allows.
 *
 * Happy path:
 *   NEW -> UNDER_REVIEW -> SCHEDULED -> IN_PROGRESS -> REPORT_SUBMITTED -> TECHNICAL_REVIEW
 *       -> TECHNICALLY_APPROVED -> FINAL_APPROVED -> CERTIFICATE_ISSUED
 *
 * Exception paths:
 *   - CANCELLED from NEW, UNDER_REVIEW or SCHEDULED.
 *   - RETURNED_FOR_CORRECTION from REPORT_SUBMITTED/TECHNICAL_REVIEW/TECHNICALLY_APPROVED when a
 *     reviewer returns a report, then back to REPORT_SUBMITTED/TECHNICAL_REVIEW after the
 *     engineer submits a corrected version.
 *
 * For requests that contain more than one equipment item, the request status is derived from
 * the statuses of its reports (see WorkflowService::deriveRequestStatus()).
 */
final class CalibrationStatus
{
    public const NEW = 'NEW';
    public const UNDER_REVIEW = 'UNDER_REVIEW';
    public const SCHEDULED = 'SCHEDULED';
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const REPORT_SUBMITTED = 'REPORT_SUBMITTED';
    public const TECHNICAL_REVIEW = 'TECHNICAL_REVIEW';
    public const TECHNICALLY_APPROVED = 'TECHNICALLY_APPROVED';
    public const FINAL_APPROVED = 'FINAL_APPROVED';
    public const CERTIFICATE_ISSUED = 'CERTIFICATE_ISSUED';
    public const RETURNED_FOR_CORRECTION = 'RETURNED_FOR_CORRECTION';
    public const CANCELLED = 'CANCELLED';

    public const ALL = [
        self::NEW,
        self::UNDER_REVIEW,
        self::SCHEDULED,
        self::IN_PROGRESS,
        self::REPORT_SUBMITTED,
        self::TECHNICAL_REVIEW,
        self::TECHNICALLY_APPROVED,
        self::FINAL_APPROVED,
        self::CERTIFICATE_ISSUED,
        self::RETURNED_FOR_CORRECTION,
        self::CANCELLED,
    ];

    /** Statuses from which a request may be cancelled. */
    public const CANCELLABLE_BY_OPERATIONS = [self::NEW, self::UNDER_REVIEW, self::SCHEDULED];
    public const CANCELLABLE_BY_CUSTOMER = [self::NEW, self::UNDER_REVIEW];

    /** Statuses in which the request is still being worked on. */
    public const ACTIVE = [
        self::NEW,
        self::UNDER_REVIEW,
        self::SCHEDULED,
        self::IN_PROGRESS,
        self::REPORT_SUBMITTED,
        self::TECHNICAL_REVIEW,
        self::TECHNICALLY_APPROVED,
        self::RETURNED_FOR_CORRECTION,
    ];

    /**
     * Allowed request transitions.
     *
     * @return array<string, array<int, string>>
     */
    public static function transitions(): array
    {
        return [
            self::NEW => [self::UNDER_REVIEW, self::CANCELLED],
            self::UNDER_REVIEW => [self::SCHEDULED, self::CANCELLED],
            self::SCHEDULED => [self::SCHEDULED, self::IN_PROGRESS, self::CANCELLED],
            self::IN_PROGRESS => [self::REPORT_SUBMITTED],
            self::REPORT_SUBMITTED => [
                self::REPORT_SUBMITTED,
                self::TECHNICAL_REVIEW,
                self::TECHNICALLY_APPROVED,
                self::RETURNED_FOR_CORRECTION,
            ],
            self::TECHNICAL_REVIEW => [
                self::REPORT_SUBMITTED,
                self::TECHNICAL_REVIEW,
                self::TECHNICALLY_APPROVED,
                self::RETURNED_FOR_CORRECTION,
            ],
            self::TECHNICALLY_APPROVED => [
                self::REPORT_SUBMITTED,
                self::TECHNICALLY_APPROVED,
                self::RETURNED_FOR_CORRECTION,
                self::FINAL_APPROVED,
            ],
            self::RETURNED_FOR_CORRECTION => [
                self::REPORT_SUBMITTED,
                self::TECHNICAL_REVIEW,
                self::TECHNICALLY_APPROVED,
                self::RETURNED_FOR_CORRECTION,
            ],
            self::FINAL_APPROVED => [self::CERTIFICATE_ISSUED],
            self::CERTIFICATE_ISSUED => [],
            self::CANCELLED => [],
        ];
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::transitions()[$from] ?? [], true);
    }

    /**
     * @return array<int, string>
     */
    public static function allowedTransitionsFrom(string $from): array
    {
        return self::transitions()[$from] ?? [];
    }
}
