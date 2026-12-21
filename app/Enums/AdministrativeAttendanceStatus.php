<?php

namespace App\Enums;

enum AdministrativeAttendanceStatus: string
{
    case Present = 'present';

    case Permitted = 'permitted';

    case Sick = 'sick';

    case Absent = 'absent';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'Hadir',
            self::Permitted => 'Izin',
            self::Sick => 'Sakit',
            self::Absent => 'Alfa',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])
            ->all();
    }
}
