<?php

use App\Enums\ScheduleExceptionType;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

it('creates the schedule foundation tables columns and indexes', function () {
    expect(Schema::hasColumns('work_shifts', [
        'school_unit_id',
        'code',
        'name',
        'start_time',
        'end_time',
        'ends_next_day',
        'is_active',
        'created_by',
        'scope_school_unit_id',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('employee_work_schedules', [
            'employee_id',
            'school_unit_id',
            'weekday',
            'is_working_day',
            'work_shift_id',
            'effective_from',
            'effective_until',
            'revision_key',
            'change_reason',
            'created_by',
            'ended_by',
            'cancelled_at',
            'cancelled_by',
            'cancellation_reason',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('schedule_exceptions', [
            'employee_id',
            'school_unit_id',
            'work_date',
            'exception_type',
            'work_shift_id',
            'custom_start_time',
            'custom_end_time',
            'custom_ends_next_day',
            'reason',
            'created_by',
            'replaces_exception_id',
            'voided_at',
            'voided_by',
            'void_reason',
        ]))->toBeTrue()
        ->and(Schema::hasIndex('work_shifts', 'work_shifts_scope_code_unique', 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('employee_work_schedules', 'employee_schedules_employee_weekday_period_idx'))->toBeTrue()
        ->and(Schema::hasIndex('schedule_exceptions', 'schedule_exceptions_active_occurrence_unique', 'unique'))->toBeTrue();
});

it('enforces shift code uniqueness for global and unit scopes', function () {
    WorkShift::factory()->create(['code' => 'REGULER']);

    expect(fn () => WorkShift::factory()->create(['code' => ' reguler ']))
        ->toThrow(QueryException::class);

    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();

    WorkShift::factory()->forUnit($firstUnit)->create(['code' => 'PAGI']);
    WorkShift::factory()->forUnit($secondUnit)->create(['code' => 'PAGI']);
    WorkShift::factory()->create(['code' => 'PAGI']);

    expect(fn () => WorkShift::factory()->forUnit($firstUnit)->create(['code' => 'PAGI']))
        ->toThrow(QueryException::class)
        ->and(WorkShift::query()->where('code', 'PAGI')->count())->toBe(3);
});

it('supports valid same-day and overnight shifts and rejects invalid ranges', function () {
    $sameDay = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'ends_next_day' => false,
    ]);
    $overnight = WorkShift::factory()->overnight()->create();

    expect($sameDay->ends_next_day)->toBeFalse()
        ->and($overnight->ends_next_day)->toBeTrue();

    expect(fn () => WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '07:00:00',
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WorkShift::factory()->create([
            'start_time' => '19:00:00',
            'end_time' => '07:00:00',
            'ends_next_day' => false,
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WorkShift::factory()->create([
            'start_time' => '07:00:00',
            'end_time' => '19:00:00',
            'ends_next_day' => true,
        ]))->toThrow(InvalidArgumentException::class);
});

it('prevents changing historical shift times', function () {
    $schedule = EmployeeWorkSchedule::factory()->create();
    $shift = $schedule->workShift;
    $shift->start_time = '08:00:00';

    expect(fn () => $shift->save())->toThrow(InvalidArgumentException::class)
        ->and($shift->fresh()?->start_time)->toBe('07:00:00');
});

it('exposes schedule relationships casts and factories', function () {
    $actor = User::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->forUnit($unit)->create(['created_by' => $actor->id]);
    $schedule = EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'work_shift_id' => $shift->id,
        'weekday' => 6,
        'effective_from' => '2026-11-01',
        'effective_until' => '2026-12-01',
        'created_by' => $actor->id,
    ]);

    expect($schedule->employee->is($employee))->toBeTrue()
        ->and($schedule->schoolUnit->is($unit))->toBeTrue()
        ->and($schedule->workShift->is($shift))->toBeTrue()
        ->and($schedule->createdBy->is($actor))->toBeTrue()
        ->and($schedule->weekday)->toBe(6)
        ->and($schedule->is_working_day)->toBeTrue()
        ->and($schedule->effective_from->toDateString())->toBe('2026-11-01')
        ->and($employee->workSchedules->first()->is($schedule))->toBeTrue()
        ->and($unit->workShifts->first()->is($shift))->toBeTrue()
        ->and($actor->createdWorkSchedules->first()->is($schedule))->toBeTrue();
});

it('validates ISO weekdays working-day shape and half-open date ranges', function () {
    expect(fn () => EmployeeWorkSchedule::factory()->create(['weekday' => 0]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeWorkSchedule::factory()->create(['weekday' => 8]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeWorkSchedule::factory()->create([
            'is_working_day' => false,
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeWorkSchedule::factory()->create([
            'is_working_day' => true,
            'work_shift_id' => null,
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeWorkSchedule::factory()->create([
            'effective_from' => '2026-02-01',
            'effective_until' => '2026-02-01',
        ]))->toThrow(InvalidArgumentException::class);

    $nonWorkingDay = EmployeeWorkSchedule::factory()->nonWorkingDay()->create([
        'weekday' => 7,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-02-01',
    ]);

    expect($nonWorkingDay->is_working_day)->toBeFalse()
        ->and($nonWorkingDay->work_shift_id)->toBeNull();
});

it('keeps schedules inside employment and permits adjacent periods', function () {
    $employee = Employee::factory()->create([
        'joined_at' => '2026-01-01',
        'ended_at' => '2026-12-31',
    ]);
    $shift = WorkShift::factory()->create();

    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'work_shift_id' => $shift->id,
        'weekday' => 1,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-07-01',
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'work_shift_id' => $shift->id,
        'weekday' => 1,
        'effective_from' => '2026-07-01',
        'effective_until' => '2027-01-01',
    ]);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(fn () => EmployeeWorkSchedule::factory()->create([
            'employee_id' => $employee->id,
            'effective_from' => '2025-12-31',
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeWorkSchedule::factory()->create([
            'employee_id' => $employee->id,
            'effective_from' => '2026-11-01',
            'effective_until' => null,
        ]))->toThrow(InvalidArgumentException::class);
});

it('restricts unit-specific shifts to the matching schedule unit', function () {
    $shiftUnit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create();

    expect(fn () => EmployeeWorkSchedule::factory()->create([
        'school_unit_id' => $otherUnit->id,
        'work_shift_id' => $shift->id,
    ]))->toThrow(InvalidArgumentException::class);

    $schedule = EmployeeWorkSchedule::factory()->create([
        'school_unit_id' => $shiftUnit->id,
        'work_shift_id' => $shift->id,
    ]);

    expect($schedule->school_unit_id)->toBe($shiftUnit->id);
});

it('casts exception types and validates day-off shift and custom-time forms', function () {
    $dayOff = ScheduleException::factory()->create();
    $replacement = ScheduleException::factory()->replaceWithShift()->create([
        'work_date' => '2026-11-19',
    ]);
    $additional = ScheduleException::factory()->additionalCustomTime()->create([
        'work_date' => '2026-11-20',
    ]);

    expect($dayOff->exception_type)->toBe(ScheduleExceptionType::DayOff)
        ->and($replacement->exception_type)->toBe(ScheduleExceptionType::Replace)
        ->and($additional->exception_type)->toBe(ScheduleExceptionType::Additional)
        ->and($additional->custom_ends_next_day)->toBeFalse();

    expect(fn () => ScheduleException::factory()->create([
        'work_shift_id' => WorkShift::factory(),
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ScheduleException::factory()->additionalCustomTime()->create([
            'work_shift_id' => WorkShift::factory(),
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ScheduleException::factory()->create([
            'exception_type' => ScheduleExceptionType::Replace,
        ]))->toThrow(InvalidArgumentException::class);
});

it('supports custom overnight exceptions and rejects invalid custom ranges', function () {
    $overnight = ScheduleException::factory()->additionalCustomTime()->create([
        'custom_start_time' => '19:00:00',
        'custom_end_time' => '07:00:00',
        'custom_ends_next_day' => true,
    ]);

    expect($overnight->custom_ends_next_day)->toBeTrue();

    expect(fn () => ScheduleException::factory()->additionalCustomTime()->create([
        'custom_start_time' => '19:00:00',
        'custom_end_time' => '07:00:00',
        'custom_ends_next_day' => false,
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ScheduleException::factory()->additionalCustomTime()->create([
            'custom_start_time' => '07:00:00',
            'custom_end_time' => '19:00:00',
            'custom_ends_next_day' => true,
        ]))->toThrow(InvalidArgumentException::class);
});

it('prevents an additional exception from creating a second active occurrence', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 6,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-11-22',
    ]);

    expect(fn () => ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
    ]))->toThrow(InvalidArgumentException::class);

    $flexibleSaturday = ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-28',
    ]);

    expect($flexibleSaturday->work_date->dayOfWeekIso)->toBe(6);

    expect(fn () => EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 6,
        'effective_from' => '2026-11-22',
    ]))->toThrow(InvalidArgumentException::class);
});

it('keeps voided exceptions and allows one active occurrence per employee work date', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $original = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-18',
    ]);

    expect(fn () => ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-18',
    ]))->toThrow(QueryException::class);

    $original->update([
        'voided_at' => '2026-11-17 10:00:00',
        'void_reason' => 'Diganti oleh jadwal terbaru',
    ]);
    $replacement = ScheduleException::factory()->replaceWithShift()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-18',
        'replaces_exception_id' => $original->id,
    ]);

    expect($original->fresh()?->voided_at)->not->toBeNull()
        ->and($original->fresh()?->void_reason)->toBe('Diganti oleh jadwal terbaru')
        ->and($replacement->replacedException->is($original))->toBeTrue()
        ->and($original->replacements->first()->is($replacement))->toBeTrue()
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(2);
});

it('uses restrictive historical foreign keys and preserves rows when actors are deleted', function () {
    $actor = User::factory()->create();
    $schedule = EmployeeWorkSchedule::factory()->create(['created_by' => $actor->id]);
    $employee = $schedule->employee;
    $shift = $schedule->workShift;

    expect(fn () => $employee->delete())->toThrow(QueryException::class)
        ->and(fn () => $shift->delete())->toThrow(QueryException::class);

    $actor->delete();

    expect($schedule->fresh())->not->toBeNull()
        ->and($schedule->fresh()?->created_by)->toBeNull();
});

it('keeps schedules and exceptions append-only', function () {
    $schedule = EmployeeWorkSchedule::factory()->create();
    $exception = ScheduleException::factory()->create();

    $schedule->weekday = $schedule->weekday === 7 ? 6 : $schedule->weekday + 1;
    $exception->reason = 'Perubahan tanpa revision';

    expect(fn () => $schedule->save())->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exception->save())->toThrow(InvalidArgumentException::class)
        ->and(fn () => $schedule->fresh()?->delete())->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exception->fresh()?->delete())->toThrow(InvalidArgumentException::class);
});
