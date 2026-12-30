<?php

namespace App\Support;

/**
 * Calibration report states. A report is created per equipment item of a calibration request.
 */
final class ReportStatus
{
    public const DRAFT = 'DRAFT';
    public const SUBMITTED = 'SUBMITTED';
    public const UNDER_TECHNICAL_REVIEW = 'UNDER_TECHNICAL_REVIEW';
    public const RETURNED_FOR_CORRECTION = 'RETURNED_FOR_CORRECTION';
    public const TECHNICALLY_APPROVED = 'TECHNICALLY_APPROVED';
    public const FINAL_APPROVED = 'FINAL_APPROVED';
    public const CERTIFICATE_ISSUED = 'CERTIFICATE_ISSUED';

    public const ALL = [
        self::DRAFT,
        self::SUBMITTED,
        self::UNDER_TECHNICAL_REVIEW,
        self::RETURNED_FOR_CORRECTION,
        self::TECHNICALLY_APPROVED,
        self::FINAL_APPROVED,
        self::CERTIFICATE_ISSUED,
    ];

    /** Report states that may be edited by the author engineer. */
    public const EDITABLE = [self::DRAFT, self::RETURNED_FOR_CORRECTION];

    /** Report states visible to customers (never drafts or returned work). */
    public const CUSTOMER_VISIBLE = [
        self::SUBMITTED,
        self::UNDER_TECHNICAL_REVIEW,
        self::TECHNICALLY_APPROVED,
        self::FINAL_APPROVED,
        self::CERTIFICATE_ISSUED,
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function transitions(): array
    {
        return [
            self::DRAFT => [self::SUBMITTED],
            self::SUBMITTED => [self::UNDER_TECHNICAL_REVIEW],
            self::UNDER_TECHNICAL_REVIEW => [self::TECHNICALLY_APPROVED, self::RETURNED_FOR_CORRECTION],
            self::RETURNED_FOR_CORRECTION => [self::SUBMITTED],
            self::TECHNICALLY_APPROVED => [self::FINAL_APPROVED, self::RETURNED_FOR_CORRECTION],
            self::FINAL_APPROVED => [self::CERTIFICATE_ISSUED],
            self::CERTIFICATE_ISSUED => [],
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
