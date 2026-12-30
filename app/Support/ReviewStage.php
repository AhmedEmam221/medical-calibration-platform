<?php

namespace App\Support;

final class ReviewStage
{
    public const TECHNICAL = 'TECHNICAL';
    public const FINAL = 'FINAL';
    public const ALL = [self::TECHNICAL, self::FINAL];

    private function __construct()
    {
    }
}
