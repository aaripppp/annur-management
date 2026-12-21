<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final readonly class AttendanceRecapPeriod
{
    public const TIMEZONE = 'Asia/Jakarta';

    private function __construct(
        public int $year,
        public int $month,
        public CarbonImmutable $startDate,
        public CarbonImmutable $endDate,
    ) {}

    public static function forMonth(int $year, int $month): self
    {
        if ($year < 1) {
            throw new InvalidArgumentException('Tahun periode rekap harus valid.');
        }

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Bulan periode rekap harus antara 1 dan 12.');
        }

        $endDate = CarbonImmutable::create($year, $month, 25, 0, 0, 0, self::TIMEZONE)->startOfDay();
        $startDate = $endDate->subMonthNoOverflow()->setDay(26)->startOfDay();

        return new self($year, $month, $startDate, $endDate);
    }

    public function containsWorkDate(CarbonInterface|string $workDate): bool
    {
        $dateValue = $workDate instanceof CarbonInterface ? $workDate->toDateString() : $workDate;
        $date = CarbonImmutable::parse($dateValue, self::TIMEZONE)->startOfDay();

        return $date->betweenIncluded($this->startDate, $this->endDate);
    }

    public function dayCount(): int
    {
        return $this->startDate->diffInDays($this->endDate) + 1;
    }

    /** @return list<CarbonImmutable> */
    public function dates(): array
    {
        $dates = [];

        for ($date = $this->startDate; $date->lte($this->endDate); $date = $date->addDay()) {
            $dates[] = $date;
        }

        return $dates;
    }
}
