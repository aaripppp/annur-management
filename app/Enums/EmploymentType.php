<?php

namespace App\Enums;

enum EmploymentType: string
{
    case Teacher = 'teacher';

    case Staff = 'staff';

    public function label(): string
    {
        return match ($this) {
            self::Teacher => 'Guru',
            self::Staff => 'Karyawan',
        };
    }

    public static function tryFromImportValue(string $value): ?self
    {
        return match (strtolower(trim($value))) {
            'teacher', 'guru' => self::Teacher,
            'staff', 'pegawai', 'karyawan' => self::Staff,
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])
            ->all();
    }
}
