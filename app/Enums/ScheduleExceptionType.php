<?php

namespace App\Enums;

enum ScheduleExceptionType: string
{
    case DayOff = 'day_off';

    case Replace = 'replace';

    case Additional = 'additional';

    public function label(): string
    {
        return match ($this) {
            self::DayOff => 'Hari Tidak Bekerja',
            self::Replace => 'Pengganti Jadwal',
            self::Additional => 'Jadwal Tambahan',
        };
    }
}
