<?php

namespace App\Support;

final class RequestPriority
{
    public const LOW = 'LOW';
    public const NORMAL = 'NORMAL';
    public const HIGH = 'HIGH';
    public const URGENT = 'URGENT';

    public const ALL = [self::LOW, self::NORMAL, self::HIGH, self::URGENT];

    private function __construct()
    {
    }
}
