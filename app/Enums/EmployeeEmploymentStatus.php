<?php

namespace App\Enums;

enum EmployeeEmploymentStatus: string
{
    case Gtt = 'gtt';

    case Gty = 'gty';

    case Ptt = 'ptt';

    case Pty = 'pty';

    // Legacy statuses retained for read compatibility only (not offered as input).
    case Permanent = 'permanent';

    case Contract = 'contract';

    case Honorary = 'honorary';

    public function label(): string
    {
        return match ($this) {
            self::Gtt => 'GTT',
            self::Gty => 'GTY',
            self::Ptt => 'PTT',
            self::Pty => 'PTY',
            self::Permanent => 'Tetap',
            self::Contract => 'Kontrak',
            self::Honorary => 'Honorer',
        };
    }

    public static function tryFromImportValue(string $value): ?self
    {
        return match (mb_strtolower(trim($value))) {
            'gtt' => self::Gtt,
            'gty' => self::Gty,
            'ptt' => self::Ptt,
            'pty' => self::Pty,
            default => null,
        };
    }

    /** Active input statuses (new values only). */
    public static function options(): array
    {
        return collect(self::activeCases())
            ->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])
            ->all();
    }

    /** @return list<self> */
    public static function activeCases(): array
    {
        return [self::Gtt, self::Gty, self::Ptt, self::Pty];
    }

    /** @return list<string> */
    public static function inputValues(): array
    {
        return array_map(fn (self $status): string => $status->value, self::activeCases());
    }
}
