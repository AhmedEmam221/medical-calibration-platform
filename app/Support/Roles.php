<?php

namespace App\Support;

/**
 * Authoritative list of user roles. Shared verbatim with the React and Flutter clients.
 */
final class Roles
{
    public const ADMIN = 'admin';
    public const CUSTOMER_SERVICE = 'customer_service';
    public const FIELD_ENGINEER = 'field_engineer';
    public const TECHNICAL_REVIEWER = 'technical_reviewer';
    public const FINAL_APPROVER = 'final_approver';
    public const CUSTOMER = 'customer';

    /** Roles that belong to the calibration company (staff). */
    public const STAFF = [
        self::ADMIN,
        self::CUSTOMER_SERVICE,
        self::TECHNICAL_REVIEWER,
        self::FINAL_APPROVER,
    ];

    public const ALL = [
        self::ADMIN,
        self::CUSTOMER_SERVICE,
        self::FIELD_ENGINEER,
        self::TECHNICAL_REVIEWER,
        self::FINAL_APPROVER,
        self::CUSTOMER,
    ];

    public const LABELS = [
        self::ADMIN => 'Administrator',
        self::CUSTOMER_SERVICE => 'Customer Service / Operations',
        self::FIELD_ENGINEER => 'Field Engineer',
        self::TECHNICAL_REVIEWER => 'Technical Reviewer',
        self::FINAL_APPROVER => 'Final Approver',
        self::CUSTOMER => 'Customer',
    ];

    private function __construct()
    {
    }
}
