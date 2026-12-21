<?php

namespace App\Enums;

enum AttendanceGroupDateRuleType: string
{
    case Working = 'working';
    case Holiday = 'holiday';

    public function label(): string
    {
        return match ($this) {
            self::Working => 'Masuk',
            self::Holiday => 'Libur',
        };
    }
}
