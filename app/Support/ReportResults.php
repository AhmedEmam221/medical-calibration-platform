<?php

namespace App\Support;

final class ReportResults
{
    public const PASS = 'PASS';
    public const FAIL = 'FAIL';
    public const INCONCLUSIVE = 'INCONCLUSIVE';
    public const ALL = [self::PASS, self::FAIL, self::INCONCLUSIVE];

    private function __construct()
    {
    }
}
