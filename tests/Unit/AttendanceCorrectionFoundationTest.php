<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\EmployeeAttendance;
use App\Support\AttendanceRecapPeriod;
use App\Support\AttendanceSessionTarget;

it('defines administrative attendance statuses separately from machine statuses', function () {
    expect(array_column(AdministrativeAttendanceStatus::cases(), 'value'))->toBe([
        'present',
        'permitted',
        'sick',
        'absent',
    ])->not->toContain('completed', 'missing_checkout', 'temporary_absent', 'no_schedule')
        ->and(AdministrativeAttendanceStatus::options())->toBe([
            'present' => 'Hadir',
            'permitted' => 'Izin',
            'sick' => 'Sakit',
            'absent' => 'Alfa',
        ]);
});

it('identifies an actual regular attendance target', function () {
    $target = new AttendanceSessionTarget(
        employeeId: 17,
        workDate: '2026-12-06',
        occurrenceKey: EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        attendanceSource: AttendanceSource::RegularSchedule,
        attendanceId: 41,
        workShiftId: 8,
        targetOrigin: AttendanceSessionTargetOrigin::ActualAttendance,
    );

    expect($target->workDate->toDateString())->toBe('2026-12-06')
        ->and($target->workDate->timezoneName)->toBe(AttendanceRecapPeriod::TIMEZONE)
        ->and($target->identityKey())->toBe('17:regular:2026-12-06')
        ->and($target->attendanceId)->toBe(41)
        ->and($target->workShiftId)->toBe(8);
});

it('identifies selected shifts independently on the same work date', function () {
    $first = new AttendanceSessionTarget(
        employeeId: 17,
        workDate: '2026-12-06',
        occurrenceKey: EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', 8),
        attendanceSource: AttendanceSource::SelectedShift,
        attendanceId: 41,
        workShiftId: 8,
        targetOrigin: AttendanceSessionTargetOrigin::ActualAttendance,
    );
    $second = new AttendanceSessionTarget(
        employeeId: 17,
        workDate: '2026-12-06',
        occurrenceKey: EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', 9),
        attendanceSource: AttendanceSource::SelectedShift,
        attendanceId: 42,
        workShiftId: 9,
        targetOrigin: AttendanceSessionTargetOrigin::ActualAttendance,
    );

    expect($first->identityKey())->not->toBe($second->identityKey())
        ->and($first->occurrenceKey)->toBe('selected-shift:2026-12-06:shift:8')
        ->and($second->occurrenceKey)->toBe('selected-shift:2026-12-06:shift:9');
});

it('supports a resolved schedule target without creating an attendance', function () {
    $target = new AttendanceSessionTarget(
        employeeId: 17,
        workDate: '2026-12-06',
        occurrenceKey: EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        attendanceSource: AttendanceSource::RegularSchedule,
        attendanceId: null,
        workShiftId: 8,
        targetOrigin: AttendanceSessionTargetOrigin::ResolvedSchedule,
    );

    expect($target->attendanceId)->toBeNull()
        ->and($target->targetOrigin)->toBe(AttendanceSessionTargetOrigin::ResolvedSchedule);
});

it('reserves an assigned roster target origin without treating allowed shifts as a roster', function () {
    expect(AttendanceSessionTargetOrigin::AssignedRoster->value)->toBe('assigned_roster');
});

it('rejects an occurrence key that does not match its session identity', function () {
    expect(fn () => new AttendanceSessionTarget(
        employeeId: 17,
        workDate: '2026-12-06',
        occurrenceKey: 'selected-shift:2026-12-06:shift:9',
        attendanceSource: AttendanceSource::SelectedShift,
        attendanceId: 41,
        workShiftId: 8,
        targetOrigin: AttendanceSessionTargetOrigin::ActualAttendance,
    ))->toThrow(InvalidArgumentException::class, 'Occurrence key target koreksi tidak sesuai');
});

it('builds December 2026 and January 2027 recap periods across the year boundary', function () {
    $december = AttendanceRecapPeriod::forMonth(2026, 12);
    $january = AttendanceRecapPeriod::forMonth(2027, 1);

    expect($december->startDate->toDateString())->toBe('2026-11-26')
        ->and($december->endDate->toDateString())->toBe('2026-12-25')
        ->and($january->startDate->toDateString())->toBe('2026-12-26')
        ->and($january->endDate->toDateString())->toBe('2027-01-25')
        ->and($december->endDate->addDay()->equalTo($january->startDate))->toBeTrue();
});

it('uses inclusive boundaries in the Asia Jakarta timezone', function () {
    $period = AttendanceRecapPeriod::forMonth(2026, 12);

    expect($period->startDate->timezoneName)->toBe('Asia/Jakarta')
        ->and($period->endDate->timezoneName)->toBe('Asia/Jakarta')
        ->and($period->containsWorkDate('2026-11-26'))->toBeTrue()
        ->and($period->containsWorkDate('2026-12-25'))->toBeTrue()
        ->and($period->containsWorkDate('2026-11-25'))->toBeFalse()
        ->and($period->containsWorkDate('2026-12-26'))->toBeFalse();
});

it('uses calendar month lengths for normal and leap February boundaries', function () {
    $normalMarch = AttendanceRecapPeriod::forMonth(2026, 3);
    $leapMarch = AttendanceRecapPeriod::forMonth(2024, 3);

    expect($normalMarch->startDate->toDateString())->toBe('2026-02-26')
        ->and($normalMarch->endDate->toDateString())->toBe('2026-03-25')
        ->and($normalMarch->dayCount())->toBe(28)
        ->and($leapMarch->startDate->toDateString())->toBe('2024-02-26')
        ->and($leapMarch->endDate->toDateString())->toBe('2024-03-25')
        ->and($leapMarch->dayCount())->toBe(29)
        ->and(count($normalMarch->dates()))->toBe(28)
        ->and(count($leapMarch->dates()))->toBe(29);
});

it('assigns overnight sessions by work date rather than checkout date', function (
    string $workDate,
    bool $inDecember,
) {
    $period = AttendanceRecapPeriod::forMonth(2026, 12);
    $target = new AttendanceSessionTarget(
        employeeId: 17,
        workDate: $workDate,
        occurrenceKey: EmployeeAttendance::selectedShiftOccurrenceKey($workDate, 8),
        attendanceSource: AttendanceSource::SelectedShift,
        attendanceId: null,
        workShiftId: 8,
        targetOrigin: AttendanceSessionTargetOrigin::AssignedRoster,
    );

    expect($period->containsWorkDate($target->workDate))->toBe($inDecember);
})->with([
    'starts December 25 and ends December 26' => ['2026-12-25', true],
    'starts December 26 and ends December 27' => ['2026-12-26', false],
]);
