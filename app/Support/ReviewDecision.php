<?php

namespace App\Support;

final class ReviewDecision
{
    public const PENDING = 'PENDING';
    public const APPROVED = 'APPROVED';
    public const RETURNED = 'RETURNED';
    public const ALL = [self::PENDING, self::APPROVED, self::RETURNED];

    /** Values accepted by the review / final-approval endpoints. */
    public const ACTION_APPROVE = 'approve';
    public const ACTION_RETURN = 'return';
    public const ACTIONS = [self::ACTION_APPROVE, self::ACTION_RETURN];

    private function __construct()
    {
    }
}
