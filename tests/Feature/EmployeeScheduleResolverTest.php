<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function resolverSchedule(Employee $employee, WorkShift $shift, int $weekday, bool $working = true, ?int $tolerance = null): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'is_working_day' => $working,
        'work_shift_id' => $working ? $shift->id : null,
        'late_tolerance_minutes' => $working ? $tolerance : null,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

/** @return array<string,array<string,mixed>> */
function normalizedResolverRange(Collection $range): array
{
    return $range->map(fn (array $result): array => [
        ...$result,
        'scheduled_start_at' => $result['scheduled_start_at']?->toIso8601String(),
        'scheduled_end_at' => $result['scheduled_end_at']?->toIso8601String(),
    ])->all();
}

it('resolves regular same-day and overnight schedules in Asia Jakarta', function () {
    $sameDayEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $nightEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $sameDayShift = WorkShift::factory()->create();
    $nightShift = WorkShift::factory()->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    resolverSchedule($sameDayEmployee, $sameDayShift, 3);
    resolverSchedule($nightEmployee, $nightShift, 3);
    $resolver = app(EmployeeScheduleResolver::class);

    $sameDay = $resolver->resolve($sameDayEmployee, '2026-11-18');
    $overnight = $resolver->resolve($nightEmployee->id, '2026-11-18');

    expect($sameDay['scheduled_start_at']->format('Y-m-d H:i P'))->toBe('2026-11-18 07:00 +07:00')
        ->and($sameDay['scheduled_end_at']->format('Y-m-d H:i P'))->toBe('2026-11-18 16:00 +07:00')
        ->and($sameDay['late_tolerance_minutes'])->toBeNull()
        ->and($overnight['work_date'])->toBe('2026-11-18')
        ->and($overnight['scheduled_start_at']->format('Y-m-d H:i P'))->toBe('2026-11-18 23:00 +07:00')
        ->and($overnight['scheduled_end_at']->format('Y-m-d H:i P'))->toBe('2026-11-19 07:00 +07:00');
});

it('resolves the stored employee schedule snapshot instead of the latest master value', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => 10]);
    resolverSchedule($employee, $shift, 3, tolerance: 10);

    $shift->update(['late_tolerance_minutes' => 20]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18');

    expect($resolved['late_tolerance_minutes'])->toBe(10)
        ->and($resolved['work_shift_id'])->toBe($shift->id);
});

it('rejects an invalid persisted schedule snapshot explicitly', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $schedule = resolverSchedule($employee, WorkShift::factory()->create(), 3, tolerance: 10);
    DB::table('employee_work_schedules')->where('id', $schedule->id)->update(['late_tolerance_minutes' => 1441]);

    expect(fn () => app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-18'))
        ->toThrow(InvalidArgumentException::class, 'Snapshot toleransi keterlambatan jadwal tidak valid');
});

it('resolves explicit nonworking days and dates without schedules', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $withoutSchedule = Employee::factory()->create(['joined_at' => '2025-01-01']);
    resolverSchedule($employee, WorkShift::factory()->create(), 7, false);
    $resolver = app(EmployeeScheduleResolver::class);

    $nonWorking = $resolver->resolve($employee, '2026-11-22');
    $none = $resolver->resolve($withoutSchedule, '2026-11-22');

    expect($nonWorking['is_working_day'])->toBeFalse()
        ->and($nonWorking['source_type'])->toBe('weekly_schedule')
        ->and($nonWorking['scheduled_start_at'])->toBeNull()
        ->and($none['is_working_day'])->toBeFalse()
        ->and($none['source_type'])->toBe('none');
});

it('gives active exceptions priority over weekly schedules', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    resolverSchedule($employee, $shift, 1);
    $exception = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-23');

    expect($resolved['is_working_day'])->toBeFalse()
        ->and($resolved['source_type'])->toBe('day_off')
        ->and($resolved['source_id'])->toBe($exception->id);
});

it('resolves replace and additional exception occurrence sources', function () {
    $replaceEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $additionalEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $regular = WorkShift::factory()->create();
    $replacement = WorkShift::factory()->create([
        'code' => 'PENGGANTI',
        'start_time' => '10:00:00',
        'end_time' => '18:00:00',
    ]);
    resolverSchedule($replaceEmployee, $regular, 1);
    resolverSchedule($additionalEmployee, $regular, 6, false);
    ScheduleException::factory()->replaceWithShift($replacement)->create([
        'employee_id' => $replaceEmployee->id,
        'work_date' => '2026-11-23',
    ]);
    ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $additionalEmployee->id,
        'work_date' => '2026-11-21',
        'custom_start_time' => '08:00:00',
        'custom_end_time' => '12:00:00',
    ]);
    $resolver = app(EmployeeScheduleResolver::class);

    $replaced = $resolver->resolve($replaceEmployee, '2026-11-23');
    $additional = $resolver->resolve($additionalEmployee, '2026-11-21');

    expect($replaced['source_type'])->toBe('replace')
        ->and($replaced['work_shift_id'])->toBe($replacement->id)
        ->and($replaced['late_tolerance_minutes'])->toBeNull()
        ->and($replaced['scheduled_start_at']->format('H:i'))->toBe('10:00')
        ->and($additional['source_type'])->toBe('additional')
        ->and($additional['work_shift_id'])->toBeNull()
        ->and($additional['late_tolerance_minutes'])->toBeNull()
        ->and($additional['scheduled_end_at']->format('H:i'))->toBe('12:00');
});

it('finds the previous work-date overnight occurrence after midnight', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $night = WorkShift::factory()->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    resolverSchedule($employee, $night, 3);

    $candidates = app(EmployeeScheduleResolver::class)->candidatesForTimestamp(
        $employee,
        '2026-11-19 01:00:00 Asia/Jakarta',
    );

    expect($candidates)->toHaveCount(1)
        ->and($candidates->first()['work_date'])->toBe('2026-11-18')
        ->and($candidates->first()['scheduled_end_at']->toDateTimeString())->toBe('2026-11-19 07:00:00');
});

it('resolves many employees with a bounded query count instead of N plus one', function () {
    $shift = WorkShift::factory()->create();
    $employees = Employee::factory()->count(20)->create(['joined_at' => '2025-01-01']);

    foreach ($employees as $employee) {
        resolverSchedule($employee, $shift, 3);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $results = app(EmployeeScheduleResolver::class)->resolveMany($employees->pluck('id'), '2026-11-18');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($results)->toHaveCount(20)
        ->and($results->every(fn (array $result): bool => $result['is_working_day']))->toBeTrue()
        ->and($queryCount)->toBeLessThanOrEqual(6);
});

it('resolves an inclusive calendar range with parity to single date resolution', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $regular = WorkShift::factory()->create();
    $replacement = WorkShift::factory()->create([
        'start_time' => '10:00:00',
        'end_time' => '18:00:00',
    ]);

    foreach (range(1, 7) as $weekday) {
        resolverSchedule($employee, $regular, $weekday, $weekday <= 5);
    }

    ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
    ]);
    ScheduleException::factory()->replaceWithShift($replacement)->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-24',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $resolver = app(EmployeeScheduleResolver::class);
    $range = $resolver->resolveRange($employee, '2026-11-16', '2026-11-29');

    expect($range)->toHaveCount(14);

    foreach ($range as $date => $resolved) {
        $single = $resolver->resolve($employee, $date);

        expect([
            $resolved['employee_id'],
            $resolved['work_date'],
            $resolved['scheduled_start_at']?->toDateTimeString(),
            $resolved['scheduled_end_at']?->toDateTimeString(),
            $resolved['work_shift_id'],
            $resolved['school_unit_id'],
            $resolved['source_type'],
            $resolved['source_id'],
            $resolved['is_working_day'],
        ])->toBe([
            $single['employee_id'],
            $single['work_date'],
            $single['scheduled_start_at']?->toDateTimeString(),
            $single['scheduled_end_at']?->toDateTimeString(),
            $single['work_shift_id'],
            $single['school_unit_id'],
            $single['source_type'],
            $single['source_id'],
            $single['is_working_day'],
        ]);
    }
});

it('resolves a six week calendar with bounded queries', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();

    foreach (range(1, 7) as $weekday) {
        resolverSchedule($employee, $shift, $weekday, $weekday <= 5);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $range = app(EmployeeScheduleResolver::class)->resolveRange($employee, '2026-10-26', '2026-12-06');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($range)->toHaveCount(42)
        ->and($queryCount)->toBeLessThanOrEqual(6);
});

it('keeps batch range results identical to per employee range resolution for canonical sources', function () {
    $regular = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $overnight = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $exceptions = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $withoutSchedule = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => '2026-10-01',
    ]);
    $satpam = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $dayShift = WorkShift::factory()->create();
    $nightShift = WorkShift::factory()->overnight()->create([
        'start_time' => '22:00:00',
        'end_time' => '06:00:00',
    ]);
    $replacement = WorkShift::factory()->create([
        'start_time' => '10:00:00',
        'end_time' => '18:00:00',
    ]);

    foreach (range(1, 7) as $weekday) {
        resolverSchedule($regular, $dayShift, $weekday, $weekday <= 6);
        resolverSchedule($overnight, $nightShift, $weekday, $weekday <= 5);
        resolverSchedule($exceptions, $dayShift, $weekday, $weekday <= 5);
    }

    ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $exceptions->id,
        'work_date' => '2026-11-21',
    ]);
    ScheduleException::factory()->replaceWithShift($replacement)->create([
        'employee_id' => $exceptions->id,
        'work_date' => '2026-11-23',
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $exceptions->id,
        'work_date' => '2026-11-24',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);
    $satpamGroup = AttendanceGroup::factory()->create([
        'code' => 'satpam-batch-range',
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $satpam->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-01-01',
    ]);
    $satpamGroup->allowedShifts()->attach([
        $dayShift->id => ['sort_order' => 1],
        $nightShift->id => ['sort_order' => 2],
        $replacement->id => ['sort_order' => 3],
    ]);
    $employees = collect([$regular, $overnight, $exceptions, $withoutSchedule, $satpam]);
    $resolver = app(EmployeeScheduleResolver::class);
    $legacy = $employees->mapWithKeys(fn (Employee $employee): array => [
        $employee->id => normalizedResolverRange(
            $resolver->resolveRange($employee, '2026-11-16', '2026-11-29'),
        ),
    ]);
    $batch = $resolver->resolveRangeForEmployees(
        $employees->pluck('id'),
        '2026-11-16',
        '2026-11-29',
    )->map(fn (Collection $range): array => normalizedResolverRange($range));

    expect($batch->all())->toBe($legacy->all())
        ->and($batch[$overnight->id]['2026-11-16']['scheduled_end_at'])->toContain('2026-11-17T06:00:00')
        ->and($batch[$exceptions->id]['2026-11-21']['source_type'])->toBe('additional')
        ->and($batch[$exceptions->id]['2026-11-23']['source_type'])->toBe('replace')
        ->and($batch[$exceptions->id]['2026-11-24']['source_type'])->toBe('day_off')
        ->and($batch[$satpam->id]['2026-11-18']['source_type'])->toBe('none');
});

it('keeps batch range queries constant for one five fifteen and thirty employees', function () {
    $queryCounts = collect([1, 5, 15, 30])->mapWithKeys(function (int $count): array {
        $shift = WorkShift::factory()->create();
        $employees = Employee::factory()->count($count)->create(['joined_at' => '2025-01-01']);

        foreach ($employees as $employee) {
            resolverSchedule($employee, $shift, 3);
        }

        $resolver = app(EmployeeScheduleResolver::class);
        DB::flushQueryLog();
        DB::enableQueryLog();

        foreach ($employees as $employee) {
            $resolver->resolveRange($employee, '2026-11-01', '2026-11-30');
        }

        $legacyQueries = DB::getQueryLog();
        DB::flushQueryLog();
        $resolver->resolveRangeForEmployees($employees->pluck('id'), '2026-11-01', '2026-11-30');
        $batchQueries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$count => [
            'legacy' => count($legacyQueries),
            'batch' => count($batchQueries),
            'writes' => collect([...$legacyQueries, ...$batchQueries])->pluck('query')->filter(
                fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
            )->count(),
        ]];
    });

    expect($queryCounts->pluck('legacy')->all())->toBe([6, 30, 90, 180])
        ->and($queryCounts->pluck('batch')->all())->toBe([6, 6, 6, 6])
        ->and($queryCounts->pluck('writes')->all())->toBe([0, 0, 0, 0]);
});

it('returns an empty batch range without queries and keeps validation explicit', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = app(EmployeeScheduleResolver::class)->resolveRangeForEmployees([], '2026-11-01', '2026-11-30');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($result)->toBeEmpty()
        ->and($queries)->toBeEmpty()
        ->and(fn () => app(EmployeeScheduleResolver::class)->resolveRangeForEmployees([], '2026-12-01', '2026-11-01'))
        ->toThrow(InvalidArgumentException::class);
});
