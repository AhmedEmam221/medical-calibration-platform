<?php

namespace App\Support;

final class EquipmentStatus
{
    public const OPERATIONAL = 'operational';
    public const MAINTENANCE = 'maintenance';
    public const OUT_OF_SERVICE = 'out_of_service';
    public const RETIRED = 'retired';

    public const ALL = [
        self::OPERATIONAL,
        self::MAINTENANCE,
        self::OUT_OF_SERVICE,
        self::RETIRED,
    ];

    private function __construct()
    {
    }
}
