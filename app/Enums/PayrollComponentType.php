<?php

namespace App\Enums;

enum PayrollComponentType: string
{
    case Earning = 'earning';

    case Deduction = 'deduction';

    public function label(): string
    {
        return match ($this) {
            self::Earning => 'Pendapatan',
            self::Deduction => 'Potongan',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }
}
