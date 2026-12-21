<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

function toleranceSnapshot2aSource(string $source, int|string|null $tolerance): Model
{
    return match ($source) {
        'employee schedule' => EmployeeWorkSchedule::factory()->create([
            'late_tolerance_minutes' => $tolerance,
        ]),
        'group date rule' => AttendanceGroupDateRule::factory()->create([
            'rule_type' => AttendanceGroupDateRuleType::Working,
            'work_shift_id' => WorkShift::factory(),
            'late_tolerance_minutes' => $tolerance,
        ]),
        'schedule exception' => ScheduleException::factory()->replaceWithShift()->create([
            'late_tolerance_minutes' => $tolerance,
        ]),
    };
}

it('adds nullable tolerance snapshots without duplicating the existing group schedule column', function () {
    foreach (['employee_work_schedules', 'attendance_group_date_rules', 'schedule_exceptions'] as $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'late_tolerance_minutes');

        expect($column)->not->toBeNull()
            ->and($column['type_name'])->toBe('integer')
            ->and($column['nullable'])->toBeTrue();
    }

    expect(collect(Schema::getColumns('attendance_group_work_schedules'))
        ->where('name', 'late_tolerance_minutes'))
        ->toHaveCount(1);

    $migrationSource = file_get_contents(database_path('migrations/2026_12_07_095532_add_late_tolerance_snapshots_to_regular_schedule_sources.php'));

    expect($migrationSource)
        ->toContain("unsignedSmallInteger('late_tolerance_minutes')")
        ->toContain('->nullable()')
        ->not->toContain('->default(')
        ->not->toContain('->index(');
});

it('keeps legacy snapshot values null', function (string $source) {
    $record = toleranceSnapshot2aSource($source, null);

    expect($record->late_tolerance_minutes)->toBeNull()
        ->and($record->getRawOriginal('late_tolerance_minutes'))->toBeNull();
})->with(['employee schedule', 'group date rule', 'schedule exception']);

it('stores integer snapshot boundaries without changing the WorkShift relation', function (string $source, int $tolerance) {
    $record = toleranceSnapshot2aSource($source, $tolerance);

    expect($record->late_tolerance_minutes)->toBe($tolerance)
        ->and($record->workShift)->toBeInstanceOf(WorkShift::class);
})->with([
    'employee zero' => ['employee schedule', 0],
    'employee ten' => ['employee schedule', 10],
    'date rule twenty' => ['group date rule', 20],
    'date rule maximum' => ['group date rule', 1440],
    'exception zero' => ['schedule exception', 0],
    'exception twenty' => ['schedule exception', 20],
]);

it('rejects a non null snapshot outside the supported range', function (string $source, int $tolerance) {
    expect(fn () => toleranceSnapshot2aSource($source, $tolerance))
        ->toThrow(InvalidArgumentException::class, 'Snapshot toleransi keterlambatan harus antara 0 sampai 1440 menit.');
})->with([
    'employee negative' => ['employee schedule', -1],
    'employee over maximum' => ['employee schedule', 1441],
    'date rule negative' => ['group date rule', -1],
    'date rule over maximum' => ['group date rule', 1441],
    'exception negative' => ['schedule exception', -1],
    'exception over maximum' => ['schedule exception', 1441],
]);

it('keeps nonworking sources nullable and preserves custom time exceptions', function () {
    $nonWorkingSchedule = EmployeeWorkSchedule::factory()->nonWorkingDay()->create();
    $holiday = AttendanceGroupDateRule::factory()->create();
    $customTime = ScheduleException::factory()->additionalCustomTime()->create();

    expect($nonWorkingSchedule->work_shift_id)->toBeNull()
        ->and($nonWorkingSchedule->late_tolerance_minutes)->toBeNull()
        ->and($holiday->work_shift_id)->toBeNull()
        ->and($holiday->late_tolerance_minutes)->toBeNull()
        ->and($customTime->work_shift_id)->toBeNull()
        ->and($customTime->late_tolerance_minutes)->toBeNull()
        ->and($customTime->custom_start_time)->toBe('07:00:00')
        ->and($customTime->custom_end_time)->toBe('12:00:00');
});

it('makes schedule tolerance snapshots immutable while preserving lifecycle updates', function () {
    $employeeSchedule = toleranceSnapshot2aSource('employee schedule', 10);
    $dateRule = toleranceSnapshot2aSource('group date rule', 10);
    $exception = toleranceSnapshot2aSource('schedule exception', 10);

    foreach ([$employeeSchedule, $dateRule, $exception] as $record) {
        $record->late_tolerance_minutes = 20;

        expect(fn () => $record->save())->toThrow(InvalidArgumentException::class);
        $record->refresh();
    }

    $employeeSchedule->update(['effective_until' => '2027-01-01']);
    $dateRule->update(['voided_at' => '2026-12-01 08:00:00', 'void_reason' => 'Diganti aturan baru.']);
    $exception->update(['voided_at' => '2026-11-17 08:00:00', 'void_reason' => 'Diganti exception baru.']);

    expect($employeeSchedule->fresh()?->effective_until?->toDateString())->toBe('2027-01-01')
        ->and($dateRule->fresh()?->voided_at)->not->toBeNull()
        ->and($exception->fresh()?->voided_at)->not->toBeNull();
});

it('does not mutate attendance snapshots and uses the resolved occurrence tolerance at runtime', function () {
    $schedule = toleranceSnapshot2aSource('employee schedule', 20);
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $schedule->employee_id,
        'work_shift_id' => $schedule->work_shift_id,
        'late_tolerance_minutes' => 0,
    ]);
    $attendanceServiceSource = file_get_contents(app_path('Services/EmployeeAttendanceService.php'));

    expect($attendance->fresh()?->late_tolerance_minutes)->toBe(0)
        ->and($attendanceServiceSource)
        ->toContain('private function regularToleranceMinutes(array $occurrence): int')
        ->toContain('return $this->resolvedRegularToleranceMinutes($occurrence[\'late_tolerance_minutes\'] ?? null);')
        ->toContain("config('attendance.late_tolerance_minutes.regular', 0)");
});

it('keeps the existing group schedule tolerance cast and immutability', function () {
    $schedule = AttendanceGroupWorkSchedule::factory()->create([
        'late_tolerance_minutes' => 10,
    ]);
    $schedule->late_tolerance_minutes = 20;

    expect($schedule->getOriginal('late_tolerance_minutes'))->toBe(10)
        ->and(fn () => $schedule->save())->toThrow(InvalidArgumentException::class);
});
