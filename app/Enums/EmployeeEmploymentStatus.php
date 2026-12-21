<?php

namespace App\Enums;

enum EmployeeEmploymentStatus: string
{
    case Permanent = 'permanent';

    case Contract = 'contract';

    case Honorary = 'honorary';

    public function label(): string
    {
        return match ($this) {
            self::Permanent => 'Tetap',
            self::Contract => 'Kontrak',
            self::Honorary => 'Honorer',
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
