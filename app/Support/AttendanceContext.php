<?php

namespace App\Support;

use App\Enums\AttendanceSource;
use App\Models\Employee;
use Carbon\CarbonImmutable;

final readonly class AttendanceContext
{
    public function __construct(
        public Employee $employee,
        public AttendanceSource $source,
        public CarbonImmutable $workDate,
        public string $occurrenceKey,
        public ?int $workShiftId,
        public ?int $schoolUnitId,
        public CarbonImmutable $scheduledStartAt,
        public CarbonImmutable $scheduledEndAt,
        public int $lateToleranceMinutes,
    ) {}
}
