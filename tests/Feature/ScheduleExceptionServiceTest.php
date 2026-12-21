<?php

use App\Enums\ScheduleExceptionType;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeWorkScheduleService;
use App\Services\ScheduleExceptionService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function exceptionWeeklyDays(WorkShift $shift, array $workingWeekdays = [1, 2, 3, 4, 5]): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => in_array($weekday, $workingWeekdays, true),
        'work_shift_id' => in_array($weekday, $workingWeekdays, true) ? $shift->id : null,
    ])->all();
}

function employeeWithRegularExceptionSchedule(?WorkShift $shift = null): array
{
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift ??= WorkShift::factory()->create();
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        exceptionWeeklyDays($shift),
        '2026-11-18',
        null,
        'Reguler',
    );

    return [$employee, $shift];
}

it('adds a configurable Saturday for a regular Monday to Friday employee', function () {
    [$employee] = employeeWithRegularExceptionSchedule();
    $actor = User::factory()->create();

    $exception = app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Sabtu pilihan pertama',
        customStartTime: '08:00',
        customEndTime: '12:00',
        customEndsNextDay: false,
        actorId: $actor->id,
    );

    expect($exception->exception_type)->toBe(ScheduleExceptionType::Additional)
        ->and($exception->work_date->dayOfWeekIso)->toBe(6)
        ->and($exception->late_tolerance_minutes)->toBeNull()
        ->and($exception->created_by)->toBe($actor->id);
});

it('rejects additional on a regular working day and duplicate active exceptions', function () {
    [$employee] = employeeWithRegularExceptionSchedule();
    $service = app(ScheduleExceptionService::class);

    expect(fn () => $service->create(
        $employee->id,
        '2026-11-23',
        ScheduleExceptionType::Additional,
        'Tidak boleh',
        customStartTime: '08:00',
        customEndTime: '12:00',
        customEndsNextDay: false,
    ))->toThrow(ValidationException::class);

    $service->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Pertama',
        customStartTime: '08:00',
        customEndTime: '12:00',
        customEndsNextDay: false,
    );

    expect(fn () => $service->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Kedua',
        customStartTime: '13:00',
        customEndTime: '16:00',
        customEndsNextDay: false,
    ))->toThrow(ValidationException::class)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('replaces a regular shift and supports day off without deleting weekly history', function () {
    [$employee, $regularShift] = employeeWithRegularExceptionSchedule();
    $replacementShift = WorkShift::factory()->create([
        'code' => 'PENGGANTI',
        'start_time' => '10:00:00',
        'end_time' => '18:00:00',
        'late_tolerance_minutes' => 20,
    ]);
    $service = app(ScheduleExceptionService::class);
    $replace = $service->create(
        $employee->id,
        '2026-11-23',
        ScheduleExceptionType::Replace,
        'Ganti shift',
        workShiftId: $replacementShift->id,
    );
    $dayOff = $service->create(
        $employee->id,
        '2026-11-24',
        ScheduleExceptionType::DayOff,
        'Libur khusus',
    );

    expect($replace->work_shift_id)->toBe($replacementShift->id)
        ->and($replace->work_shift_id)->not->toBe($regularShift->id)
        ->and($replace->late_tolerance_minutes)->toBe(20)
        ->and($dayOff->work_shift_id)->toBeNull()
        ->and($dayOff->late_tolerance_minutes)->toBeNull()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('rejects an invalid persisted WorkShift tolerance without creating an exception', function () {
    [$employee] = employeeWithRegularExceptionSchedule();
    $shift = WorkShift::factory()->create();
    DB::table('work_shifts')->where('id', $shift->id)->update(['late_tolerance_minutes' => 1441]);

    expect(fn () => app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-23',
        ScheduleExceptionType::Replace,
        'Tolerance invalid',
        workShiftId: $shift->id,
    ))->toThrow(ValidationException::class, 'Toleransi keterlambatan master shift')
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('voids and replaces exceptions while retaining complete history', function () {
    [$employee] = employeeWithRegularExceptionSchedule();
    $actor = User::factory()->create();
    $service = app(ScheduleExceptionService::class);
    $original = $service->create(
        $employee->id,
        '2026-11-23',
        ScheduleExceptionType::DayOff,
        'Rencana libur',
    );
    $replacementShift = WorkShift::factory()->create(['code' => 'GANTI']);

    $replacement = $service->replace(
        $employee->id,
        $original->id,
        ScheduleExceptionType::Replace,
        'Ternyata tetap bekerja',
        workShiftId: $replacementShift->id,
        actorId: $actor->id,
    );

    expect($original->fresh()?->voided_at)->not->toBeNull()
        ->and($original->fresh()?->voided_by)->toBe($actor->id)
        ->and($replacement->replaces_exception_id)->toBe($original->id)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->active()->count())->toBe(1);

    $voided = $service->void($employee->id, $replacement->id, 'Dibatalkan kembali', $actor->id);

    expect($voided->voided_at)->not->toBeNull()
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(2);
});

it('validates active shifts units and employee unit placement for exceptions', function () {
    [$employee] = employeeWithRegularExceptionSchedule();
    $unit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $unitShift = WorkShift::factory()->forUnit($unit)->create();
    $inactiveShift = WorkShift::factory()->create(['is_active' => false]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-11-01',
    ]);
    $service = app(ScheduleExceptionService::class);

    expect(fn () => $service->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Inactive',
        workShiftId: $inactiveShift->id,
    ))->toThrow(ValidationException::class)
        ->and(fn () => $service->create(
            $employee->id,
            '2026-11-21',
            ScheduleExceptionType::Additional,
            'Wrong unit',
            workShiftId: $unitShift->id,
            schoolUnitId: $otherUnit->id,
        ))->toThrow(ValidationException::class);

    $valid = $service->create(
        $employee->id,
        '2026-11-21',
        ScheduleExceptionType::Additional,
        'Valid unit',
        workShiftId: $unitShift->id,
        schoolUnitId: $unit->id,
    );

    expect($valid->school_unit_id)->toBe($unit->id);
});

it('rejects exception overlap across midnight and saves nothing partially', function () {
    $morning = WorkShift::factory()->create([
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
    ]);
    [$employee] = employeeWithRegularExceptionSchedule($morning);
    $night = WorkShift::factory()->overnight()->create([
        'code' => 'MALAM',
        'start_time' => '19:00:00',
        'end_time' => '07:00:00',
    ]);

    expect(fn () => app(ScheduleExceptionService::class)->create(
        $employee->id,
        '2026-11-23',
        ScheduleExceptionType::Replace,
        'Bentrok Selasa',
        workShiftId: $night->id,
    ))->toThrow(ValidationException::class)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(0);
});
