<?php

namespace App\Enums;

enum AttendanceScheduleMode: string
{
    case Regular = 'regular';

    case Shift = 'shift';

    public function label(): string
    {
        return match ($this) {
            self::Regular => 'Reguler',
            self::Shift => 'Shift',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $mode): array => [$mode->value => $mode->label()])
            ->all();
    }
}
