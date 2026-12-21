<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\SchoolLevel;
use App\Models\AttendanceGroup;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceCorrectionService;
use App\Services\DailyAttendanceMonitoringService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'attendance.check_out_deadline_minutes' => 120,
    ]);
    CarbonImmutable::setTestNow('2026-12-02 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function gps3aActor(string $role = User::ROLE_SUPER_ADMIN, ?SchoolLevel $level = null): User
{
    return User::factory()->create([
        'role' => $role,
        'school_level' => $level,
        'is_active' => true,
    ]);
}

function gps3aUnit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'code' => $code,
        'name' => $code,
        'is_active' => true,
    ]);
}

function gps3aEmployee(SchoolUnit $unit, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $overrides));
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    return $employee;
}

function gps3aRegularSchedule(
    Employee $employee,
    SchoolUnit $unit,
    string $workDate = '2026-12-02',
    string $start = '07:00:00',
    string $end = '15:00:00',
    int $tolerance = 10,
): WorkShift {
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'start_time' => $start,
        'end_time' => $end,
        'ends_next_day' => false,
        'is_active' => true,
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse($workDate)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    return $shift;
}

function gps3aAttendance(
    Employee $employee,
    WorkShift $shift,
    SchoolUnit $unit,
    array $overrides = [],
    string $workDate = '2026-12-02',
): EmployeeAttendance {
    $start = CarbonImmutable::parse($workDate.' '.$shift->start_time, 'Asia/Jakarta');
    $end = CarbonImmutable::parse($workDate.' '.$shift->end_time, 'Asia/Jakarta');

    if ($shift->ends_next_day) {
        $end = $end->addDay();
    }

    return EmployeeAttendance::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey($workDate),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => $start,
        'scheduled_end_at' => $end,
        'late_tolerance_minutes' => 10,
        'check_in_at' => $start,
    ], $overrides));
}

function gps3aShiftEmployee(Employee $employee): AttendanceGroup
{
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    return $group;
}

function gps3aRow(array $report, Employee $employee): array
{
    return collect($report['employees'])->firstWhere('employee.id', $employee->id);
}

function gps3aSessionCorrection(
    EmployeeAttendance $attendance,
    AdministrativeAttendanceStatus $status,
    User $editor,
): EmployeeAttendanceSessionCorrection {
    return EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => $attendance->attendance_source,
        'work_shift_id' => $attendance->work_shift_id,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => 'Dikonfirmasi admin.',
        'school_unit_id' => $attendance->school_unit_id,
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
        'updated_by' => $editor->id,
    ]);
}

function gps3aDailyDecision(
    Employee $employee,
    AdministrativeAttendanceStatus $status,
    User $editor,
    string $workDate = '2026-12-02',
): EmployeeAttendanceDailyDecision {
    return EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'administrative_status' => $status,
        'reason' => 'Keputusan harian admin.',
        'updated_by' => $editor->id,
    ]);
}

it('lists checked in, not checked in, late, on time, and unscheduled employees with a consistent summary', function () {
    $unit = gps3aUnit('SD');
    $actor = gps3aActor();
    $onTime = gps3aEmployee($unit, ['name' => 'A Tepat Waktu']);
    $late = gps3aEmployee($unit, ['name' => 'B Terlambat']);
    $missing = gps3aEmployee($unit, ['name' => 'C Belum Absen']);
    $off = gps3aEmployee($unit, ['name' => 'D Libur']);
    $onTimeShift = gps3aRegularSchedule($onTime, $unit);
    $lateShift = gps3aRegularSchedule($late, $unit);
    gps3aRegularSchedule($missing, $unit);
    gps3aAttendance($onTime, $onTimeShift, $unit, ['check_in_at' => '2026-12-02 07:10:00']);
    gps3aAttendance($late, $lateShift, $unit, ['check_in_at' => '2026-12-02 07:10:01']);

    $report = app(DailyAttendanceMonitoringService::class)->daily($actor, '2026-12-02');

    expect($report['employees'])->toHaveCount(4)
        ->and(gps3aRow($report, $onTime)['presence_status']['code'])->toBe('present')
        ->and(gps3aRow($report, $onTime)['is_late'])->toBeFalse()
        ->and(gps3aRow($report, $late)['is_late'])->toBeTrue()
        ->and(gps3aRow($report, $missing)['status']['code'])->toBe('not_checked_in')
        ->and(gps3aRow($report, $off)['status']['code'])->toBe('no_schedule')
        ->and($report['summary'])->toMatchArray([
            'total_employees' => 4,
            'checked_in' => 2,
            'not_checked_in' => 2,
            'late' => 1,
            'without_schedule' => 1,
        ])
        ->and($report['summary']['total_employees'])->toBe(
            $report['summary']['checked_in'] + $report['summary']['not_checked_in']
        );
});

it('counts only active regular employees with no effective schedule as not scheduled', function () {
    $unit = gps3aUnit('SD');
    $withoutSchedule = gps3aEmployee($unit, ['name' => 'A Belum Terjadwal']);
    $holiday = gps3aEmployee($unit, ['name' => 'B Libur Sah']);
    $shiftEmployee = gps3aEmployee($unit, ['name' => 'C Satpam Tanpa Sesi']);
    $nonAttendanceEmployee = gps3aEmployee($unit, ['name' => 'D Tidak Wajib Absensi']);
    $inactiveEmployee = gps3aEmployee($unit, ['name' => 'E Nonaktif', 'is_active' => false]);

    EmployeeWorkSchedule::factory()->nonWorkingDay()->create([
        'employee_id' => $holiday->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse('2026-12-02')->dayOfWeekIso,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    gps3aShiftEmployee($shiftEmployee);

    $nonAttendanceGroup = AttendanceGroup::factory()->nonAttendance()->create();
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $nonAttendanceEmployee->id,
        'attendance_group_id' => $nonAttendanceGroup->id,
        'effective_from' => '2025-01-01',
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');
    $employeeIds = collect($report['employees'])->pluck('employee.id')->all();

    expect($employeeIds)->toBe([
        $withoutSchedule->id,
        $holiday->id,
        $shiftEmployee->id,
        $nonAttendanceEmployee->id,
    ])
        ->and($employeeIds)->not->toContain($inactiveEmployee->id)
        ->and($report['summary']['not_scheduled'])->toBe(1)
        ->and($report['summary']['without_schedule'])->toBe(3)
        ->and($report['summary']['shift_without_session'])->toBe(1)
        ->and($report['summary']['checked_in'])->toBe(0)
        ->and($report['summary']['not_checked_in'])->toBe(4)
        ->and($report['summary']['temporary_absent'])->toBe(0)
        ->and($report['summary']['total_employees'])->toBe(
            $report['summary']['checked_in'] + $report['summary']['not_checked_in']
        )
        ->and(gps3aRow($report, $withoutSchedule)['is_not_scheduled'])->toBeTrue()
        ->and(gps3aRow($report, $holiday)['status']['code'])->toBe('no_schedule')
        ->and(gps3aRow($report, $holiday)['is_not_scheduled'])->toBeFalse()
        ->and(gps3aRow($report, $shiftEmployee)['is_not_scheduled'])->toBeFalse()
        ->and(gps3aRow($report, $nonAttendanceEmployee)['is_not_scheduled'])->toBeFalse();
});

it('keeps the summary invariant when one of six employees is checked in and another is unscheduled', function () {
    $unit = gps3aUnit('SD');
    $checkedIn = gps3aEmployee($unit, ['name' => 'A Sudah Absen']);
    $unscheduled = gps3aEmployee($unit, ['name' => 'B Belum Terjadwal']);
    $holiday = gps3aEmployee($unit, ['name' => 'C Libur']);
    $guard = gps3aEmployee($unit, ['name' => 'D Satpam']);
    $waitingOne = gps3aEmployee($unit, ['name' => 'E Belum Absen']);
    $waitingTwo = gps3aEmployee($unit, ['name' => 'F Belum Absen']);

    $checkedInShift = gps3aRegularSchedule($checkedIn, $unit);
    gps3aAttendance($checkedIn, $checkedInShift, $unit, ['check_in_at' => '2026-12-02 07:00:00']);
    EmployeeWorkSchedule::factory()->nonWorkingDay()->create([
        'employee_id' => $holiday->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse('2026-12-02')->dayOfWeekIso,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    gps3aShiftEmployee($guard);
    gps3aRegularSchedule($waitingOne, $unit);
    gps3aRegularSchedule($waitingTwo, $unit);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect($report['summary'])->toMatchArray([
        'total_employees' => 6,
        'checked_in' => 1,
        'not_checked_in' => 5,
        'not_scheduled' => 1,
    ])
        ->and($report['summary']['total_employees'])->toBe(
            $report['summary']['checked_in'] + $report['summary']['not_checked_in']
        )
        ->and(gps3aRow($report, $unscheduled)['is_checked_in'])->toBeFalse()
        ->and(gps3aRow($report, $unscheduled)['is_not_scheduled'])->toBeTrue()
        ->and(gps3aRow($report, $guard)['is_not_scheduled'])->toBeFalse();
});

it('counts employees with a check-in and check-out as already absent', function () {
    $unit = gps3aUnit('SD');
    $completed = gps3aEmployee($unit, ['name' => 'A Selesai']);
    $waiting = gps3aEmployee($unit, ['name' => 'B Menunggu Pulang']);
    $completedShift = gps3aRegularSchedule($completed, $unit);
    $waitingShift = gps3aRegularSchedule($waiting, $unit);
    gps3aAttendance($completed, $completedShift, $unit, [
        'check_in_at' => '2026-12-02 07:00:00',
        'check_out_at' => '2026-12-02 15:00:00',
    ]);
    gps3aAttendance($waiting, $waitingShift, $unit, ['check_in_at' => '2026-12-02 07:00:00']);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect($report['summary'])->toMatchArray([
        'total_employees' => 2,
        'checked_in' => 2,
        'not_checked_in' => 0,
    ])
        ->and($report['summary']['checked_out'])->toBe(1);
});

it('counts an active regular attendance group without an effective schedule as not scheduled', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect($report['summary']['not_scheduled'])->toBe(1)
        ->and(gps3aRow($report, $employee)['schedule']['source_type'])->toBe('none')
        ->and($report['summary']['without_schedule'])->toBe(1);
});

it('scopes the not scheduled summary to the selected unit', function () {
    $sd = gps3aUnit('SD');
    $smp = gps3aUnit('SMP');
    $sdEmployee = gps3aEmployee($sd, ['name' => 'A SD Belum Terjadwal']);
    gps3aEmployee($smp, ['name' => 'B SMP Belum Terjadwal']);
    $service = app(DailyAttendanceMonitoringService::class);
    $actor = gps3aActor();

    expect($service->daily($actor, '2026-12-02', $sd->id)['summary']['not_scheduled'])->toBe(1)
        ->and($service->daily($actor, '2026-12-02', $smp->id)['summary']['not_scheduled'])->toBe(1)
        ->and($service->daily($actor, '2026-12-02')['summary']['not_scheduled'])->toBe(2)
        ->and(gps3aRow($service->daily($actor, '2026-12-02', $sd->id), $sdEmployee)['is_not_scheduled'])->toBeTrue();
});

it('uses employee active status for today without treating account status as employment status', function () {
    $unit = gps3aUnit('SD');
    $activeWithoutAccount = gps3aEmployee($unit, [
        'name' => 'A Aktif Tanpa Akun',
        'user_id' => null,
        'is_active' => true,
    ]);
    $inactiveAccount = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => false,
    ]);
    $activeWithInactiveAccount = gps3aEmployee($unit, [
        'name' => 'B Aktif Akun Nonaktif',
        'user_id' => $inactiveAccount->id,
        'is_active' => true,
    ]);
    $activeAccount = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    $inactiveEmployee = gps3aEmployee($unit, [
        'name' => 'C Pegawai Nonaktif',
        'user_id' => $activeAccount->id,
        'is_active' => false,
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');
    $employeeIds = collect($report['employees'])->pluck('employee.id')->all();

    expect($employeeIds)->toBe([$activeWithoutAccount->id, $activeWithInactiveAccount->id])
        ->and($employeeIds)->not->toContain($inactiveEmployee->id)
        ->and($report['summary'])->toMatchArray([
            'total_employees' => 2,
            'without_schedule' => 2,
            'checked_in' => 0,
            'not_checked_in' => 2,
            'not_scheduled' => 2,
            'late' => 0,
            'checked_out' => 0,
            'not_checked_out' => 0,
        ])
        ->and($report['summary']['total_employees'])->toBe(
            $report['summary']['checked_in'] + $report['summary']['not_checked_in']
        );
});

it('keeps historical attendance and does not infer past active status from the current flag', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit, [
        'name' => 'Pegawai Kini Nonaktif',
        'is_active' => false,
        'ended_at' => null,
    ]);
    $shift = gps3aRegularSchedule($employee, $unit, '2026-12-01');
    $attendance = gps3aAttendance(
        $employee,
        $shift,
        $unit,
        ['check_in_at' => '2026-12-01 07:00:00', 'check_out_at' => '2026-12-01 15:00:00'],
        '2026-12-01',
    );
    $before = $attendance->getAttributes();

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-01');

    expect($report['employees'])->toHaveCount(1)
        ->and($report['employees'][0]['employee']['id'])->toBe($employee->id)
        ->and($report['summary']['total_employees'])->toBe(1)
        ->and($report['summary']['checked_in'])->toBe(1)
        ->and($report['summary']['checked_out'])->toBe(1)
        ->and(EmployeeAttendance::query()->count())->toBe(1)
        ->and($attendance->refresh()->getAttributes())->toEqual($before);
});

it('distinguishes waiting checkout, open checkout, missed checkout deadline, and completed sessions', function (string $now, ?string $checkout, string $status) {
    CarbonImmutable::setTestNow($now.' Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    gps3aAttendance($employee, $shift, $unit, ['check_out_at' => $checkout]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');
    $row = gps3aRow($report, $employee);

    expect($row['status']['code'])->toBe($status)
        ->and($report['summary']['not_checked_out'])->toBe($status === 'missing_checkout' ? 1 : 0)
        ->and($report['summary']['checked_out'])->toBe($checkout === null ? 0 : 1);
})->with([
    'before checkout opens' => ['2026-12-02 14:00:00', null, 'waiting_checkout'],
    'checkout window open' => ['2026-12-02 16:00:00', null, 'checkout_open'],
    'deadline passed' => ['2026-12-02 17:00:01', null, 'missing_checkout'],
    'completed' => ['2026-12-02 16:00:00', '2026-12-02 15:05:00', 'completed'],
]);

it('marks a regular employee temporarily absent only after the scheduled end', function () {
    CarbonImmutable::setTestNow('2026-12-02 15:00:01 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aRegularSchedule($employee, $unit);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect(gps3aRow($report, $employee)['status']['code'])->toBe('temporary_absent')
        ->and($report['summary']['temporary_absent'])->toBe(1)
        ->and($report['summary']['not_checked_in'])->toBe(1)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not mark a shift employee absent when no session has been selected', function () {
    CarbonImmutable::setTestNow('2026-12-03 20:00:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect(gps3aRow($report, $employee)['status']['code'])->toBe('no_shift_session')
        ->and($report['summary']['shift_without_session'])->toBe(1)
        ->and($report['summary']['not_checked_in'])->toBe(1)
        ->and($report['summary']['not_scheduled'])->toBe(0)
        ->and($report['summary']['temporary_absent'])->toBe(0);
});

it('keeps two selected shift sessions while counting the employee once', function () {
    CarbonImmutable::setTestNow('2026-12-02 23:30:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);
    $firstShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '06:00:00', 'end_time' => '14:00:00']);
    $secondShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '14:00:00', 'end_time' => '22:00:00']);
    EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 05:55:00',
        'check_out_at' => '2026-12-02 14:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 13:55:00',
        'check_out_at' => '2026-12-02 22:00:00',
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');

    expect($report['employees'])->toHaveCount(1)
        ->and(gps3aRow($report, $employee)['sessions'])->toHaveCount(2)
        ->and($report['summary']['total_employees'])->toBe(1)
        ->and($report['summary']['checked_in'])->toBe(1)
        ->and($report['summary']['not_checked_in'])->toBe(0)
        ->and($report['summary']['checked_out'])->toBe(1);
});

it('calculates historical lateness from the attendance snapshot instead of the current WorkShift tolerance', function () {
    CarbonImmutable::setTestNow('2026-12-02 12:00:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 20,
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'late_tolerance_minutes' => 15,
        'check_in_at' => '2026-12-02 07:16:00',
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');
    $session = gps3aRow($report, $employee)['sessions'][0];

    expect($session['late_tolerance_minutes'])->toBe(15)
        ->and($session['late_minutes'])->toBe(16)
        ->and($session['is_late'])->toBeTrue();
});

it('keeps an overnight selected shift on its starting work date', function () {
    CarbonImmutable::setTestNow('2026-12-03 06:00:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);
    $shift = WorkShift::factory()->overnight()->forUnit($unit)->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 22:55:00',
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02');
    $session = gps3aRow($report, $employee)['sessions'][0];

    expect($session['work_date'])->toBe('2026-12-02')
        ->and($session['scheduled_end_at'])->toContain('2026-12-03T07:00:00')
        ->and($session['status']['code'])->toBe('waiting_checkout');
});

it('filters by the historical primary unit and never duplicates a multi unit employee', function () {
    $sd = gps3aUnit('SD');
    $smp = gps3aUnit('SMP');
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $sd->id,
        'effective_from' => '2025-01-01',
        'effective_until' => '2026-12-02',
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $smp->id,
        'effective_from' => '2026-12-02',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $sd->id,
        'effective_from' => '2026-12-02',
        'effective_until' => null,
        'is_primary' => false,
    ]);
    $service = app(DailyAttendanceMonitoringService::class);
    $actor = gps3aActor();

    expect($service->daily($actor, '2026-12-01', $sd->id)['employees'])->toHaveCount(1)
        ->and($service->daily($actor, '2026-12-01', $smp->id)['employees'])->toHaveCount(0)
        ->and($service->daily($actor, '2026-12-02', $sd->id)['employees'])->toHaveCount(0)
        ->and($service->daily($actor, '2026-12-02', $smp->id)['employees'])->toHaveCount(1)
        ->and($service->daily($actor, '2026-12-02')['employees'])->toHaveCount(1);
});

it('excludes employees who had not joined and retains inactive ended employees on historical dates', function () {
    $unit = gps3aUnit('SD');
    gps3aEmployee($unit, ['joined_at' => '2026-12-02']);
    $historical = gps3aEmployee($unit, [
        'joined_at' => '2025-01-01',
        'ended_at' => '2026-12-01',
        'is_active' => false,
    ]);

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-01');

    expect($report['employees'])->toHaveCount(1)
        ->and($report['employees'][0]['employee']['id'])->toBe($historical->id);
});

it('authorizes global administrators and scopes TU Unit list and detail access', function () {
    $sd = gps3aUnit('SD');
    $smp = gps3aUnit('SMP');
    $sdEmployee = gps3aEmployee($sd);
    $smpEmployee = gps3aEmployee($smp);
    $shift = gps3aRegularSchedule($smpEmployee, $smp);
    $smpAttendance = gps3aAttendance($smpEmployee, $shift, $smp);
    $service = app(DailyAttendanceMonitoringService::class);
    $superAdmin = gps3aActor();
    $hrAdmin = gps3aActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $tuSd = gps3aActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    expect($service->daily($superAdmin, '2026-12-02')['employees'])->toHaveCount(2)
        ->and($service->daily($hrAdmin, '2026-12-02')['employees'])->toHaveCount(2)
        ->and($service->daily($tuSd, '2026-12-02')['employees'])->toHaveCount(1)
        ->and($service->daily($tuSd, '2026-12-02')['employees'][0]['employee']['id'])->toBe($sdEmployee->id)
        ->and(fn () => $service->daily($tuSd, '2026-12-02', $smp->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->sessionDetail($tuSd, $smpAttendance->id))->toThrow(AuthorizationException::class);
});

it('denies employees, inactive administrators, and guests', function () {
    $service = app(DailyAttendanceMonitoringService::class);
    $employeeUser = gps3aActor(User::ROLE_EMPLOYEE);
    $inactiveAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => false]);

    expect(fn () => $service->daily($employeeUser))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->daily($inactiveAdmin))->toThrow(AuthorizationException::class)
        ->and(Gate::allows(DailyAttendanceMonitoringService::ABILITY))->toBeFalse();
});

it('returns safe GPS and selfie metadata without private paths', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $location = AttendanceLocation::factory()->create(['name' => 'Gerbang Utama']);
    $attendance = gps3aAttendance($employee, $shift, $unit, [
        'check_in_location_id' => $location->id,
        'check_in_accuracy_meters' => 8.25,
        'check_in_distance_meters' => 12.125,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/private.jpg',
        'check_in_selfie_captured_at' => '2026-12-02 07:00:00',
        'check_out_selfie_path' => 'attendance/selfies/deleted.jpg',
        'check_out_selfie_deleted_at' => '2026-12-02 16:00:00',
    ]);

    $detail = app(DailyAttendanceMonitoringService::class)->sessionDetail(gps3aActor(), $attendance->id);
    $encoded = json_encode($detail, JSON_THROW_ON_ERROR);

    expect($detail['session']['check_in'])->toMatchArray([
        'location_name' => 'Gerbang Utama',
        'gps_accuracy_meters' => 8.25,
        'distance_meters' => 12.125,
        'selfie_available' => true,
        'selfie_deleted' => false,
    ])->and($detail['session']['check_out']['selfie_available'])->toBeFalse()
        ->and($detail['session']['check_out']['selfie_deleted'])->toBeTrue()
        ->and($encoded)->not->toContain('private.jpg')
        ->and($encoded)->not->toContain('check_in_selfie_path')
        ->and($encoded)->not->toContain('check_in_latitude');
});

it('is read only and uses the Asia Jakarta server date by default', function () {
    CarbonImmutable::setTestNow('2026-12-02 23:30:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $attendance = gps3aAttendance($employee, $shift, $unit);
    $before = $attendance->getAttributes();

    $report = app(DailyAttendanceMonitoringService::class)->daily(gps3aActor());

    expect($report['work_date'])->toBe('2026-12-02')
        ->and(EmployeeAttendance::query()->count())->toBe(1)
        ->and($attendance->refresh()->getAttributes())->toEqual($before);
});

it('adds empty administrative projections without changing operational status when no correction exists', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    gps3aAttendance($employee, $shift, $unit, [
        'check_in_at' => '2026-12-02 07:12:00',
        'check_out_at' => null,
    ]);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02'),
        $employee,
    );

    expect($row['daily_decision'])->toBeNull()
        ->and($row['session_corrections'])->toBe([])
        ->and($row['has_administrative_correction'])->toBeFalse()
        ->and($row['sessions'][0]['administrative_decision'])->toBeNull()
        ->and($row['sessions'][0]['is_administratively_corrected'])->toBeFalse()
        ->and($row['status']['code'])->toBe('waiting_checkout')
        ->and($row['presence_status']['code'])->toBe('present')
        ->and($row['sessions'][0]['is_late'])->toBeTrue();
});

it('projects each supported session correction status without changing missing checkout evidence', function (AdministrativeAttendanceStatus $status) {
    CarbonImmutable::setTestNow('2026-12-02 18:00:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $attendance = gps3aAttendance($employee, $shift, $unit, [
        'check_in_at' => '2026-12-02 07:00:00',
        'check_out_at' => null,
    ]);
    $editor = gps3aActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    gps3aSessionCorrection($attendance, $status, $editor);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02'),
        $employee,
    );
    $decision = $row['sessions'][0]['administrative_decision'];

    expect($decision['administrative_status'])->toBe($status->value)
        ->and($decision['label'])->toBe($status->label())
        ->and($decision['reason'])->toBe('Dikonfirmasi admin.')
        ->and($decision['updated_by'])->toBe($editor->name)
        ->and($decision['updated_at'])->not->toBeNull()
        ->and($row['sessions'][0]['is_administratively_corrected'])->toBeTrue()
        ->and($row['session_corrections'][$attendance->occurrence_key])->toBe($decision)
        ->and($row['has_administrative_correction'])->toBeTrue()
        ->and($row['status']['code'])->toBe('missing_checkout')
        ->and($row['presence_status']['code'])->toBe('present')
        ->and($row['is_missing_checkout'])->toBeTrue()
        ->and($attendance->fresh()->check_out_at)->toBeNull();
})->with([
    'permitted' => AdministrativeAttendanceStatus::Permitted,
    'sick' => AdministrativeAttendanceStatus::Sick,
    'absent' => AdministrativeAttendanceStatus::Absent,
]);

it('projects each supported daily decision independently from operational status', function (AdministrativeAttendanceStatus $status) {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    gps3aAttendance($employee, $shift, $unit);
    $editor = gps3aActor();
    gps3aDailyDecision($employee, $status, $editor);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily(gps3aActor(), '2026-12-02'),
        $employee,
    );

    expect($row['daily_decision']['administrative_status'])->toBe($status->value)
        ->and($row['daily_decision']['label'])->toBe($status->label())
        ->and($row['daily_decision']['updated_by'])->toBe($editor->name)
        ->and($row['session_corrections'])->toBe([])
        ->and($row['has_administrative_correction'])->toBeTrue()
        ->and($row['status']['code'])->toBe('waiting_checkout')
        ->and($row['presence_status']['code'])->toBe('present');
})->with([
    'permitted' => AdministrativeAttendanceStatus::Permitted,
    'sick' => AdministrativeAttendanceStatus::Sick,
    'absent' => AdministrativeAttendanceStatus::Absent,
]);

it('keeps session and daily decisions independent and removes each projection after cancellation', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $attendance = gps3aAttendance($employee, $shift, $unit);
    $editor = gps3aActor();
    $sessionCorrection = gps3aSessionCorrection($attendance, AdministrativeAttendanceStatus::Permitted, $editor);
    $dailyDecision = gps3aDailyDecision($employee, AdministrativeAttendanceStatus::Sick, $editor);
    $service = app(DailyAttendanceMonitoringService::class);
    $correctionService = app(AttendanceCorrectionService::class);

    $coexisting = gps3aRow($service->daily($editor, '2026-12-02'), $employee);

    expect($coexisting['sessions'][0]['administrative_decision']['administrative_status'])->toBe('permitted')
        ->and($coexisting['daily_decision']['administrative_status'])->toBe('sick');

    $correctionService->cancelSessionCorrection(
        $editor,
        $employee,
        '2026-12-02',
        $attendance->occurrence_key,
        $correctionService->decisionToken($sessionCorrection),
    );
    $afterSessionCancellation = gps3aRow($service->daily($editor, '2026-12-02'), $employee);

    expect($afterSessionCancellation['sessions'][0]['administrative_decision'])->toBeNull()
        ->and($afterSessionCancellation['session_corrections'])->toBe([])
        ->and($afterSessionCancellation['daily_decision']['administrative_status'])->toBe('sick')
        ->and($afterSessionCancellation['has_administrative_correction'])->toBeTrue();

    $correctionService->cancelDailyDecision(
        $editor,
        $employee,
        '2026-12-02',
        $correctionService->decisionToken($dailyDecision),
    );
    $afterDailyCancellation = gps3aRow($service->daily($editor, '2026-12-02'), $employee);

    expect($afterDailyCancellation['daily_decision'])->toBeNull()
        ->and($afterDailyCancellation['has_administrative_correction'])->toBeFalse();
});

it('exposes a regular virtual correction at row level without creating attendance', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $editor = gps3aActor();
    $occurrenceKey = EmployeeAttendance::regularOccurrenceKey('2026-12-02');
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-02',
        'occurrence_key' => $occurrenceKey,
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $shift->id,
        'target_origin' => AttendanceSessionTargetOrigin::ResolvedSchedule,
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Izin pada jadwal virtual.',
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => '2026-12-02 07:00:00',
        'scheduled_end_at' => '2026-12-02 15:00:00',
        'updated_by' => $editor->id,
    ]);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily($editor, '2026-12-02'),
        $employee,
    );

    expect($row['sessions'])->toBe([])
        ->and($row['session_corrections'][$occurrenceKey]['administrative_status'])->toBe('permitted')
        ->and($row['has_administrative_correction'])->toBeTrue()
        ->and(EmployeeAttendance::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('shows only a daily decision for an unresolved selected shift without inventing a session correction', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);
    $editor = gps3aActor();
    gps3aDailyDecision($employee, AdministrativeAttendanceStatus::Absent, $editor);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily($editor, '2026-12-02'),
        $employee,
    );

    expect($row['status']['code'])->toBe('no_shift_session')
        ->and($row['sessions'])->toBe([])
        ->and($row['session_corrections'])->toBe([])
        ->and($row['daily_decision']['administrative_status'])->toBe('absent')
        ->and($row['has_administrative_correction'])->toBeTrue();
});

it('keeps selected shift corrections isolated by occurrence including overnight work dates', function () {
    CarbonImmutable::setTestNow('2026-12-03 06:00:00 Asia/Jakarta');
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    gps3aShiftEmployee($employee);
    $firstShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $overnightShift = WorkShift::factory()->overnight()->forUnit($unit)->create(['start_time' => '23:00:00', 'end_time' => '07:00:00']);
    $first = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 07:00:00',
        'check_out_at' => '2026-12-02 15:00:00',
    ]);
    $overnight = EmployeeAttendance::factory()->selectedShift($overnightShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 23:00:00',
    ]);
    $editor = gps3aActor();
    gps3aSessionCorrection($first, AdministrativeAttendanceStatus::Permitted, $editor);
    gps3aSessionCorrection($overnight, AdministrativeAttendanceStatus::Sick, $editor);

    $row = gps3aRow(
        app(DailyAttendanceMonitoringService::class)->daily($editor, '2026-12-02'),
        $employee,
    );

    expect($row['sessions'])->toHaveCount(2)
        ->and($row['sessions'][0]['administrative_decision']['administrative_status'])->toBe('permitted')
        ->and($row['sessions'][1]['administrative_decision']['administrative_status'])->toBe('sick')
        ->and($row['sessions'][1]['work_date'])->toBe('2026-12-02')
        ->and($row['sessions'][1]['scheduled_end_at'])->toContain('2026-12-03T07:00:00')
        ->and($row['session_corrections'])->toHaveCount(2);
});

it('returns the same session correction projection from daily and session detail', function () {
    $unit = gps3aUnit('SD');
    $employee = gps3aEmployee($unit);
    $shift = gps3aRegularSchedule($employee, $unit);
    $attendance = gps3aAttendance($employee, $shift, $unit);
    $actor = gps3aActor();
    gps3aSessionCorrection($attendance, AdministrativeAttendanceStatus::Permitted, $actor);
    $service = app(DailyAttendanceMonitoringService::class);

    $dailySession = gps3aRow($service->daily($actor, '2026-12-02'), $employee)['sessions'][0];
    $detailSession = $service->sessionDetail($actor, $attendance->id)['session'];

    expect($detailSession['administrative_decision'])->toBe($dailySession['administrative_decision'])
        ->and($detailSession['is_administratively_corrected'])->toBeTrue();
});

it('scopes correction projections to eligible TU unit employees', function () {
    $sd = gps3aUnit('SD');
    $smp = gps3aUnit('SMP');
    $sdEmployee = gps3aEmployee($sd);
    $smpEmployee = gps3aEmployee($smp);
    $sdAttendance = gps3aAttendance($sdEmployee, gps3aRegularSchedule($sdEmployee, $sd), $sd);
    $smpAttendance = gps3aAttendance($smpEmployee, gps3aRegularSchedule($smpEmployee, $smp), $smp);
    $editor = gps3aActor();
    gps3aSessionCorrection($sdAttendance, AdministrativeAttendanceStatus::Permitted, $editor);
    gps3aSessionCorrection($smpAttendance, AdministrativeAttendanceStatus::Sick, $editor);
    $tuSd = gps3aActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    $report = app(DailyAttendanceMonitoringService::class)->daily($tuSd, '2026-12-02');

    expect($report['employees'])->toHaveCount(1)
        ->and($report['employees'][0]['employee']['id'])->toBe($sdEmployee->id)
        ->and($report['employees'][0]['sessions'][0]['administrative_decision']['administrative_status'])->toBe('permitted');
});

it('keeps query growth bounded for one thousand employee style batch resolution', function () {
    $unit = gps3aUnit('SD');
    $actor = gps3aActor();

    foreach (range(1, 30) as $index) {
        $employee = gps3aEmployee($unit, ['name' => 'Pegawai '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)]);
        gps3aRegularSchedule($employee, $unit);
    }

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $report = app(DailyAttendanceMonitoringService::class)->daily($actor, '2026-12-02');
    $sessionCorrectionQueries = collect($queries)
        ->filter(fn (string $sql): bool => str_contains($sql, 'employee_attendance_session_corrections'));
    $dailyDecisionQueries = collect($queries)
        ->filter(fn (string $sql): bool => str_contains($sql, 'employee_attendance_daily_decisions'));

    expect($report['employees'])->toHaveCount(30)
        ->and(count($queries))->toBeLessThanOrEqual(14)
        ->and($sessionCorrectionQueries)->toHaveCount(1)
        ->and($dailyDecisionQueries)->toHaveCount(1);
});
