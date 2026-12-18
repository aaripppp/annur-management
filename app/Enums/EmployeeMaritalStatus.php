<?php

namespace App\Enums;

enum EmployeeMaritalStatus: string
{
    case Married = 'married';

    case Single = 'single';

    case SingleParent = 'single_parent';

    public function label(): string
    {
        return match ($this) {
            self::Married => 'Menikah',
            self::Single => 'Belum Menikah',
            self::SingleParent => 'Single Parent',
        };
    }

    public static function tryFromImportValue(string $value): ?self
    {
        return match (mb_strtolower(trim($value))) {
            'married', 'menikah' => self::Married,
            'single', 'belum menikah' => self::Single,
            'single_parent', 'single parent' => self::SingleParent,
            // Legacy aliases — divorced/widowed merged into single_parent (import only).
            'divorced', 'widowed', 'cerai hidup', 'cerai mati' => self::SingleParent,
            default => null,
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
