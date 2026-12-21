<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ResolvedAttendanceSessionTarget
{
    public function __construct(
        public AttendanceSessionTarget $target,
        public ?int $schoolUnitId,
        public ?string $workShiftCode,
        public ?string $workShiftName,
        public ?string $schoolUnitCode,
        public ?string $schoolUnitName,
        public ?CarbonImmutable $scheduledStartAt,
        public ?CarbonImmutable $scheduledEndAt,
        public bool $hasOriginalAttendanceEvidence,
    ) {
        if (($scheduledStartAt === null) !== ($scheduledEndAt === null)) {
            throw new InvalidArgumentException('Snapshot waktu target harus tersedia sebagai pasangan mulai dan selesai.');
        }

        if ($scheduledStartAt !== null && ! $scheduledEndAt->gt($scheduledStartAt)) {
            throw new InvalidArgumentException('Snapshot selesai target harus setelah waktu mulai.');
        }

        if ($hasOriginalAttendanceEvidence && $target->attendanceId === null) {
            throw new InvalidArgumentException('Target berbukti attendance asli wajib memiliki ID attendance.');
        }

        if (! $hasOriginalAttendanceEvidence && $target->attendanceId !== null) {
            throw new InvalidArgumentException('Target virtual tidak boleh memiliki ID attendance.');
        }
    }
}
