<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\AttendanceSessionTargetResolver;
use App\Support\AttendanceSessionTargetResolution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function target2cEmployee(): Employee
{
    return Employee::factory()->create(['joined_at' => '2025-01-01']);
}

function target2cIndividualSchedule(
    Employee $employee,
    ?WorkShift $shift,
    bool $working = true,
): EmployeeWorkSchedule {
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 7,
        'is_working_day' => $working,
        'work_shift_id' => $working ? $shift?->id : null,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

function target2cAssignShiftGroup(Employee $employee): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);

    return $group;
}

it('resolves a regular attendance from its immutable session snapshot', function () {
    $employee = target2cEmployee();
    $unit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'work_shift_id' => $shift->id,
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
    ]);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');
    $resolved = $resolution->targets[0];

    expect($resolution->state)->toBe(AttendanceSessionTargetResolution::STATE_RESOLVED)
        ->and($resolution->targets)->toHaveCount(1)
        ->and($resolved->target->attendanceId)->toBe($attendance->id)
        ->and($resolved->target->targetOrigin)->toBe(AttendanceSessionTargetOrigin::ActualAttendance)
        ->and($resolved->target->attendanceSource)->toBe(AttendanceSource::RegularSchedule)
        ->and($resolved->target->occurrenceKey)->toBe('regular:2026-12-06')
        ->and($resolved->schoolUnitId)->toBe($unit->id)
        ->and($resolved->scheduledStartAt->toDateTimeString())->toBe('2026-12-06 07:00:00')
        ->and($resolved->hasOriginalAttendanceEvidence)->toBeTrue();
});

it('resolves an individual regular schedule virtually without creating attendance', function () {
    $employee = target2cEmployee();
    $shift = WorkShift::factory()->create([
        'code' => 'KHUSUS',
        'name' => 'Jadwal Khusus',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);
    target2cIndividualSchedule($employee, $shift);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee->id, '2026-12-06');
    $resolved = $resolution->targets[0];

    expect($resolved->target->attendanceId)->toBeNull()
        ->and($resolved->target->targetOrigin)->toBe(AttendanceSessionTargetOrigin::ResolvedSchedule)
        ->and($resolved->target->workShiftId)->toBe($shift->id)
        ->and($resolved->workShiftCode)->toBe('KHUSUS')
        ->and($resolved->scheduledStartAt->format('Y-m-d H:i P'))->toBe('2026-12-06 08:00 +07:00')
        ->and($resolved->hasOriginalAttendanceEvidence)->toBeFalse()
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('returns no schedule without inventing a required target', function (bool $explicitDayOff) {
    $employee = target2cEmployee();

    if ($explicitDayOff) {
        target2cIndividualSchedule($employee, null, false);
    }

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');

    expect($resolution->state)->toBe(AttendanceSessionTargetResolution::STATE_NO_SCHEDULE)
        ->and($resolution->targets)->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
})->with([
    'without schedule' => [false],
    'explicit nonworking day' => [true],
]);

it('honors a date exception over the individual regular schedule', function () {
    $employee = target2cEmployee();
    $regularShift = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $replacementShift = WorkShift::factory()->create([
        'code' => 'PENGGANTI',
        'start_time' => '10:00:00',
        'end_time' => '18:00:00',
    ]);
    target2cIndividualSchedule($employee, $regularShift);
    ScheduleException::factory()->replaceWithShift($replacementShift)->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
    ]);

    $resolved = app(AttendanceSessionTargetResolver::class)
        ->resolve($employee, '2026-12-06')
        ->targets[0];

    expect($resolved->target->workShiftId)->toBe($replacementShift->id)
        ->and($resolved->workShiftCode)->toBe('PENGGANTI')
        ->and($resolved->scheduledStartAt->format('H:i'))->toBe('10:00');
});

it('resolves the effective regular attendance group schedule', function () {
    $employee = target2cEmployee();
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    $shift = WorkShift::factory()->create([
        'code' => 'GROUP',
        'start_time' => '07:30:00',
        'end_time' => '15:30:00',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
    ]);

    $resolved = app(AttendanceSessionTargetResolver::class)
        ->resolve($employee, '2026-12-06')
        ->targets[0];

    expect($resolved->target->workShiftId)->toBe($shift->id)
        ->and($resolved->workShiftCode)->toBe('GROUP')
        ->and($resolved->scheduledStartAt->format('H:i'))->toBe('07:30');
});

it('resolves one selected shift attendance as one actual target', function () {
    $employee = target2cEmployee();
    $shift = WorkShift::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $employee->id,
    ]);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');

    expect($resolution->targets)->toHaveCount(1)
        ->and($resolution->targets[0]->target->attendanceId)->toBe($attendance->id)
        ->and($resolution->targets[0]->target->attendanceSource)->toBe(AttendanceSource::SelectedShift);
});

it('returns multiple selected shift occurrences once and in deterministic snapshot order', function () {
    $employee = target2cEmployee();
    $lateShift = WorkShift::factory()->create([
        'code' => 'SORE',
        'start_time' => '15:00:00',
        'end_time' => '23:00:00',
    ]);
    $earlyShift = WorkShift::factory()->create([
        'code' => 'PAGI',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($lateShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
    ]);
    EmployeeAttendance::factory()->selectedShift($earlyShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
    ]);
    $resolver = app(AttendanceSessionTargetResolver::class);

    $first = $resolver->resolve($employee, '2026-12-06');
    $second = $resolver->resolve($employee->id, '2026-12-06');
    $firstKeys = collect($first->targets)->pluck('target.occurrenceKey')->all();
    $secondKeys = collect($second->targets)->pluck('target.occurrenceKey')->all();

    expect($first->targets)->toHaveCount(2)
        ->and($firstKeys)->toBe([
            EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $earlyShift),
            EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $lateShift),
        ])
        ->and($secondKeys)->toBe($firstKeys)
        ->and(array_unique($firstKeys))->toHaveCount(2);
});

it('does not turn allowed shifts into required targets without attendance', function () {
    $employee = target2cEmployee();
    $group = target2cAssignShiftGroup($employee);
    $firstShift = WorkShift::factory()->create();
    $secondShift = WorkShift::factory()->create();
    $group->allowedShifts()->attach([
        $firstShift->id => ['sort_order' => 1],
        $secondShift->id => ['sort_order' => 2],
    ]);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');

    expect($resolution->state)->toBe(AttendanceSessionTargetResolution::STATE_SELECTED_SHIFT_UNRESOLVED)
        ->and($resolution->hasUnresolvedSelectedShiftRequirement())->toBeTrue()
        ->and($resolution->targets)->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('keeps overnight selected shifts on their starting work date', function (
    string $workDate,
    string $scheduledEnd,
) {
    $employee = target2cEmployee();
    $shift = WorkShift::factory()->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, $workDate)->create([
        'employee_id' => $employee->id,
    ]);

    $resolved = app(AttendanceSessionTargetResolver::class)->resolve($employee, $workDate)->targets[0];

    expect($resolved->target->workDate->toDateString())->toBe($workDate)
        ->and($resolved->scheduledEndAt->toDateTimeString())->toBe($scheduledEnd);
})->with([
    'December 25 to 26' => ['2026-12-25', '2026-12-26 07:00:00'],
    'December 26 to 27' => ['2026-12-26', '2026-12-27 07:00:00'],
]);

it('keeps attendance time snapshots when the master shift becomes inactive', function () {
    $employee = target2cEmployee();
    $shift = WorkShift::factory()->create([
        'code' => 'HISTORI',
        'name' => 'Shift Historis',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'scheduled_start_at' => '2026-12-06 06:30:00',
        'scheduled_end_at' => '2026-12-06 14:30:00',
    ]);
    $shift->update(['is_active' => false]);

    $resolved = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06')->targets[0];

    expect($resolved->target->targetOrigin)->toBe(AttendanceSessionTargetOrigin::ActualAttendance)
        ->and($resolved->workShiftCode)->toBe('HISTORI')
        ->and($resolved->scheduledStartAt->toDateTimeString())->toBe('2026-12-06 06:30:00')
        ->and($resolved->scheduledEndAt->toDateTimeString())->toBe('2026-12-06 14:30:00');
});

it('uses the attendance unit snapshot without duplicating a multi-unit employee', function () {
    $employee = target2cEmployee();
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $firstUnit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $secondUnit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => false,
    ]);
    $shift = WorkShift::factory()->forUnit($secondUnit)->create();
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $secondUnit->id,
    ]);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');

    expect($resolution->targets)->toHaveCount(1)
        ->and($resolution->targets[0]->schoolUnitId)->toBe($secondUnit->id);
});

it('scopes attendance ownership and work date to the requested employee and date', function () {
    $employee = target2cEmployee();
    $otherEmployee = target2cEmployee();
    $shift = WorkShift::factory()->create();
    $expected = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $employee->id,
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-05')->create([
        'employee_id' => $employee->id,
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $otherEmployee->id,
    ]);

    $resolution = app(AttendanceSessionTargetResolver::class)->resolve($employee->id, '2026-12-06');

    expect($resolution->targets)->toHaveCount(1)
        ->and($resolution->targets[0]->target->employeeId)->toBe($employee->id)
        ->and($resolution->targets[0]->target->attendanceId)->toBe($expected->id)
        ->and($resolution->targets[0]->target->workDate->toDateString())->toBe('2026-12-06');
});

it('fails clearly when persisted session identity is inconsistent', function (string $corruption) {
    $employee = target2cEmployee();
    $shift = WorkShift::factory()->create();
    $otherShift = WorkShift::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create([
        'employee_id' => $employee->id,
    ]);
    $changes = match ($corruption) {
        'occurrence' => ['occurrence_key' => 'selected-shift:2026-12-06:shift:999999'],
        'source' => ['attendance_source' => AttendanceSource::RegularSchedule->value],
        'shift' => ['work_shift_id' => $otherShift->id],
    };
    DB::table('employee_attendances')->where('id', $attendance->id)->update($changes);

    expect(fn () => app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06'))
        ->toThrow(InvalidArgumentException::class, 'Occurrence key target koreksi tidak sesuai');
})->with([
    'occurrence key mismatch' => ['occurrence'],
    'attendance source mismatch' => ['source'],
    'work shift mismatch' => ['shift'],
]);

it('is read only and preserves attendance evidence and correction tables', function () {
    $employee = target2cEmployee();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => '2026-12-06 15:05:00',
        'check_in_latitude' => -6.2000000,
        'check_in_longitude' => 106.8166667,
        'check_in_accuracy_meters' => 10,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/original-in.jpg',
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => 'attendance/original-out.jpg',
    ]);
    $original = collect($attendance->getRawOriginal())->sortKeys()->all();

    app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-06');

    expect(collect($attendance->fresh()->getRawOriginal())->sortKeys()->all())->toBe($original)
        ->and(EmployeeAttendance::query()->count())->toBe(1)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0);
});
