<?php

namespace App\Enums;

enum PayrollCalculationMethod: string
{
    case FixedMonthly = 'fixed_monthly';

    case AttendanceQuantityXRate = 'attendance_quantity_x_rate';

    case ManualQuantityXRate = 'manual_quantity_x_rate';

    case ManualMonthlyAmount = 'manual_monthly_amount';

    public function label(): string
    {
        return match ($this) {
            self::FixedMonthly => 'Nominal Tetap Bulanan',
            self::AttendanceQuantityXRate => 'Absensi x Tarif',
            self::ManualQuantityXRate => 'Jumlah Manual x Tarif',
            self::ManualMonthlyAmount => 'Nominal Manual',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $method) {
            $options[$method->value] = $method->label();
        }

        return $options;
    }

    public function usesQuantity(): bool
    {
        return in_array($this, [
            self::AttendanceQuantityXRate,
            self::ManualQuantityXRate,
        ], true);
    }

    public function supportsTuInput(): bool
    {
        return $this->usesQuantity() || $this === self::ManualMonthlyAmount;
    }
}
