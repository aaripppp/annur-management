<?php

namespace App\Services;

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Support\AttendanceRecapPeriod;
use App\Support\AttendanceSessionTarget;
use App\Support\AttendanceSessionTargetResolution;
use App\Support\ResolvedAttendanceSessionTarget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class AttendanceSessionTargetResolver
{
    public function __construct(private readonly EmployeeScheduleResolver $scheduleResolver) {}

    public function resolve(
        Employee|int $employee,
        CarbonInterface|string $workDate,
    ): AttendanceSessionTargetResolution {
        $resolvedEmployee = Employee::query()->findOrFail(
            $employee instanceof Employee ? $employee->id : $employee,
        );
        $dateValue = $workDate instanceof CarbonInterface ? $workDate->toDateString() : $workDate;
        $date = CarbonImmutable::parse($dateValue, AttendanceRecapPeriod::TIMEZONE)->startOfDay();
        $attendances = EmployeeAttendance::query()
            ->with(['workShift:id,code,name', 'schoolUnit:id,code,name'])
            ->where('employee_id', $resolvedEmployee->id)
            ->whereDate('work_date', $date->toDateString())
            ->orderBy('scheduled_start_at')
            ->orderBy('occurrence_key')
            ->orderBy('id')
            ->get();

        if ($attendances->isNotEmpty()) {
            return new AttendanceSessionTargetResolution(
                employeeId: $resolvedEmployee->id,
                workDate: $date,
                state: AttendanceSessionTargetResolution::STATE_RESOLVED,
                targets: $this->actualAttendanceTargets($attendances),
            );
        }

        if ($this->hasShiftAttendanceRequirement($resolvedEmployee, $date)) {
            return new AttendanceSessionTargetResolution(
                employeeId: $resolvedEmployee->id,
                workDate: $date,
                state: AttendanceSessionTargetResolution::STATE_SELECTED_SHIFT_UNRESOLVED,
                targets: [],
            );
        }

        $schedule = $this->scheduleResolver->resolve($resolvedEmployee, $date);

        if (! $schedule['is_working_day']) {
            return new AttendanceSessionTargetResolution(
                employeeId: $resolvedEmployee->id,
                workDate: $date,
                state: AttendanceSessionTargetResolution::STATE_NO_SCHEDULE,
                targets: [],
            );
        }

        return new AttendanceSessionTargetResolution(
            employeeId: $resolvedEmployee->id,
            workDate: $date,
            state: AttendanceSessionTargetResolution::STATE_RESOLVED,
            targets: [$this->resolvedScheduleTarget($resolvedEmployee, $date, $schedule)],
        );
    }

    /**
     * @param  EloquentCollection<int, EmployeeAttendance>  $attendances
     * @return list<ResolvedAttendanceSessionTarget>
     */
    private function actualAttendanceTargets(EloquentCollection $attendances): array
    {
        return $attendances
            ->map(function (EmployeeAttendance $attendance): ResolvedAttendanceSessionTarget {
                $target = new AttendanceSessionTarget(
                    employeeId: (int) $attendance->employee_id,
                    workDate: $attendance->work_date,
                    occurrenceKey: $attendance->occurrence_key,
                    attendanceSource: $attendance->attendance_source,
                    attendanceId: $attendance->id,
                    workShiftId: $attendance->work_shift_id,
                    targetOrigin: AttendanceSessionTargetOrigin::ActualAttendance,
                );

                return new ResolvedAttendanceSessionTarget(
                    target: $target,
                    schoolUnitId: $attendance->school_unit_id,
                    workShiftCode: $attendance->workShift === null ? null : (string) $attendance->workShift->getAttribute('code'),
                    workShiftName: $attendance->workShift?->name,
                    schoolUnitCode: $attendance->schoolUnit === null ? null : (string) $attendance->schoolUnit->getAttribute('code'),
                    schoolUnitName: $attendance->schoolUnit?->name,
                    scheduledStartAt: CarbonImmutable::parse($attendance->scheduled_start_at, AttendanceRecapPeriod::TIMEZONE),
                    scheduledEndAt: CarbonImmutable::parse($attendance->scheduled_end_at, AttendanceRecapPeriod::TIMEZONE),
                    hasOriginalAttendanceEvidence: true,
                );
            })
            ->values()
            ->all();
    }

    /** @param array<string, mixed> $schedule */
    private function resolvedScheduleTarget(
        Employee $employee,
        CarbonImmutable $workDate,
        array $schedule,
    ): ResolvedAttendanceSessionTarget {
        $workShiftId = is_int($schedule['work_shift_id'] ?? null) ? $schedule['work_shift_id'] : null;
        $schoolUnitId = is_int($schedule['school_unit_id'] ?? null) ? $schedule['school_unit_id'] : null;
        $workShift = $workShiftId === null
            ? null
            : WorkShift::query()->find($workShiftId);
        $schoolUnit = $schoolUnitId === null
            ? null
            : SchoolUnit::query()->find($schoolUnitId);
        $scheduledStart = $schedule['scheduled_start_at'] ?? null;
        $scheduledEnd = $schedule['scheduled_end_at'] ?? null;

        return new ResolvedAttendanceSessionTarget(
            target: new AttendanceSessionTarget(
                employeeId: $employee->id,
                workDate: $workDate,
                occurrenceKey: EmployeeAttendance::regularOccurrenceKey($workDate),
                attendanceSource: AttendanceSource::RegularSchedule,
                attendanceId: null,
                workShiftId: $workShiftId,
                targetOrigin: AttendanceSessionTargetOrigin::ResolvedSchedule,
            ),
            schoolUnitId: $schoolUnitId,
            workShiftCode: $workShift === null ? null : (string) $workShift->getAttribute('code'),
            workShiftName: $workShift?->name,
            schoolUnitCode: $schoolUnit === null ? null : (string) $schoolUnit->getAttribute('code'),
            schoolUnitName: $schoolUnit?->name,
            scheduledStartAt: $scheduledStart instanceof CarbonInterface
                ? CarbonImmutable::instance($scheduledStart)->setTimezone(AttendanceRecapPeriod::TIMEZONE)
                : null,
            scheduledEndAt: $scheduledEnd instanceof CarbonInterface
                ? CarbonImmutable::instance($scheduledEnd)->setTimezone(AttendanceRecapPeriod::TIMEZONE)
                : null,
            hasOriginalAttendanceEvidence: false,
        );
    }

    private function hasShiftAttendanceRequirement(Employee $employee, CarbonImmutable $workDate): bool
    {
        return EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $employee->id)
            ->activeOn($workDate)
            ->whereHas('attendanceGroup', function ($query): void {
                $query
                    ->where('is_active', true)
                    ->where('is_attendance_required', true)
                    ->where('schedule_mode', AttendanceScheduleMode::Shift->value);
            })
            ->exists();
    }
}
