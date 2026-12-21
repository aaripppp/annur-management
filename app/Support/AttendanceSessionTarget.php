<?php

namespace App\Support;

use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\EmployeeAttendance;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final readonly class AttendanceSessionTarget
{
    public int $employeeId;

    public CarbonImmutable $workDate;

    public string $occurrenceKey;

    public AttendanceSource $attendanceSource;

    public ?int $attendanceId;

    public ?int $workShiftId;

    public AttendanceSessionTargetOrigin $targetOrigin;

    public function __construct(
        int $employeeId,
        CarbonInterface|string $workDate,
        string $occurrenceKey,
        AttendanceSource $attendanceSource,
        ?int $attendanceId,
        ?int $workShiftId,
        AttendanceSessionTargetOrigin $targetOrigin,
    ) {
        if ($employeeId < 1) {
            throw new InvalidArgumentException('ID pegawai target koreksi harus valid.');
        }

        if ($attendanceId !== null && $attendanceId < 1) {
            throw new InvalidArgumentException('ID attendance target koreksi harus valid.');
        }

        if ($workShiftId !== null && $workShiftId < 1) {
            throw new InvalidArgumentException('ID shift target koreksi harus valid.');
        }

        if ($targetOrigin === AttendanceSessionTargetOrigin::ActualAttendance && $attendanceId === null) {
            throw new InvalidArgumentException('Target dari attendance aktual wajib memiliki ID attendance.');
        }

        if ($targetOrigin !== AttendanceSessionTargetOrigin::ActualAttendance && $attendanceId !== null) {
            throw new InvalidArgumentException('Target tanpa attendance aktual tidak boleh memiliki ID attendance.');
        }

        $dateValue = $workDate instanceof CarbonInterface ? $workDate->toDateString() : $workDate;
        $normalizedWorkDate = CarbonImmutable::parse($dateValue, AttendanceRecapPeriod::TIMEZONE)->startOfDay();
        $expectedOccurrenceKey = match ($attendanceSource) {
            AttendanceSource::RegularSchedule => EmployeeAttendance::regularOccurrenceKey($normalizedWorkDate),
            AttendanceSource::SelectedShift => $workShiftId === null
                ? throw new InvalidArgumentException('Target selected shift wajib memiliki ID shift.')
                : EmployeeAttendance::selectedShiftOccurrenceKey($normalizedWorkDate, $workShiftId),
        };

        if ($occurrenceKey !== $expectedOccurrenceKey) {
            throw new InvalidArgumentException('Occurrence key target koreksi tidak sesuai sumber, tanggal kerja, dan shift.');
        }

        $this->employeeId = $employeeId;
        $this->workDate = $normalizedWorkDate;
        $this->occurrenceKey = $occurrenceKey;
        $this->attendanceSource = $attendanceSource;
        $this->attendanceId = $attendanceId;
        $this->workShiftId = $workShiftId;
        $this->targetOrigin = $targetOrigin;
    }

    public function identityKey(): string
    {
        return $this->employeeId.':'.$this->occurrenceKey;
    }
}
