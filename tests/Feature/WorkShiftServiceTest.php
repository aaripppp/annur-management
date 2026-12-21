<?php

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeWorkScheduleService;
use App\Services\WorkShiftService;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

it('creates global and unit shifts with configurable metadata', function () {
    $service = app(WorkShiftService::class);
    $unit = SchoolUnit::factory()->create();
    $actor = User::factory()->create();

    $global = $service->create(null, ' global ', 'Reguler Umum', '07:00', '16:00', false, $actor->id);
    $unitShift = $service->create($unit->id, 'pagi', 'Pagi Unit', '06:30', '13:30', false, $actor->id);

    expect($global->code)->toBe('GLOBAL')
        ->and($global->school_unit_id)->toBeNull()
        ->and($unitShift->school_unit_id)->toBe($unit->id)
        ->and($unitShift->start_time)->toBe('06:30')
        ->and($unitShift->created_by)->toBe($actor->id);
});

it('creates shifts with an explicit late tolerance', function (int $tolerance) {
    $shift = app(WorkShiftService::class)->create(
        null,
        null,
        'Shift Toleransi '.$tolerance,
        '07:00',
        '16:00',
        false,
        lateToleranceMinutes: $tolerance,
    );

    expect($shift->late_tolerance_minutes)->toBe($tolerance);
})->with([
    'zero' => 0,
    'ten' => 10,
    'fifteen' => 15,
    'twenty' => 20,
    'maximum' => 1440,
]);

it('rejects invalid explicit late tolerance at the service boundary', function (int|string|null $tolerance) {
    expect(fn () => app(WorkShiftService::class)->create(
        null,
        null,
        'Shift Toleransi Invalid',
        '07:00',
        '16:00',
        false,
        lateToleranceMinutes: $tolerance,
    ))->toThrow(ValidationException::class);

    expect(WorkShift::query()->count())->toBe(0);
})->with([
    'negative' => -1,
    'decimal' => '10.5',
    'non numeric' => 'sepuluh',
    'empty' => '',
    'null' => null,
    'over maximum' => 1441,
]);

it('supports two or three distinct shifts in one unit', function () {
    $service = app(WorkShiftService::class);
    $unit = SchoolUnit::factory()->create();

    $service->create($unit->id, 'S1', 'Shift 1', '06:00', '14:00', false);
    $service->create($unit->id, 'S2', 'Shift 2', '14:00', '22:00', false);
    $service->create($unit->id, 'S3', 'Shift 3', '22:00', '06:00', true);

    expect(WorkShift::query()->where('school_unit_id', $unit->id)->count())->toBe(3);
});

it('rejects duplicate codes in the same scope and inactive units', function () {
    $service = app(WorkShiftService::class);
    $unit = SchoolUnit::factory()->create();
    $inactiveUnit = SchoolUnit::factory()->create(['is_active' => false]);
    $service->create($unit->id, 'PAGI', 'Pagi', '07:00', '15:00', false);

    expect(fn () => $service->create($unit->id, ' pagi ', 'Duplikat', '08:00', '16:00', false))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->create($inactiveUnit->id, 'PAGI', 'Pagi', '07:00', '15:00', false))
        ->toThrow(ValidationException::class);
});

it('validates overnight and invalid shift ranges', function () {
    $service = app(WorkShiftService::class);
    $overnight = $service->create(null, 'MALAM', 'Malam', '23:00', '07:00', true);

    expect($overnight->ends_next_day)->toBeTrue()
        ->and(fn () => $service->create(null, 'NOL', 'Nol', '07:00', '07:00', false))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->create(null, 'MUNDUR', 'Mundur', '17:00', '08:00', false))
        ->toThrow(InvalidArgumentException::class);
});

it('updates metadata and toggles active state without changing time', function () {
    $service = app(WorkShiftService::class);
    $shift = $service->create(null, 'REG', 'Reguler', '07:00', '16:00', false);

    $updated = $service->updateMetadata($shift->id, 'REGULER', 'Reguler Baru');
    $inactive = $service->deactivate($shift->id);
    $active = $service->activate($shift->id);

    expect($updated->code)->toBe('REGULER')
        ->and($updated->name)->toBe('Reguler Baru')
        ->and($updated->start_time)->toBe('07:00')
        ->and($inactive->is_active)->toBeFalse()
        ->and($active->is_active)->toBeTrue();
});

it('updates name code and tolerance without changing unit time or historical attendance', function () {
    $service = app(WorkShiftService::class);
    $unit = SchoolUnit::factory()->create();
    $shift = $service->create($unit->id, 'LAMA', 'Nama Lama', '07:00', '16:00', false);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'late_tolerance_minutes' => 15,
    ]);

    $updated = $service->updateMetadata($shift->id, 'BARU', 'Nama Baru', 20);

    expect($updated->code)->toBe('BARU')
        ->and($updated->name)->toBe('Nama Baru')
        ->and($updated->late_tolerance_minutes)->toBe(20)
        ->and($updated->school_unit_id)->toBe($unit->id)
        ->and($updated->start_time)->toBe('07:00')
        ->and($updated->end_time)->toBe('16:00')
        ->and($updated->ends_next_day)->toBeFalse()
        ->and($attendance->fresh()?->late_tolerance_minutes)->toBe(15);
});

it('preserves an existing tolerance for legacy metadata callers that omit it', function () {
    $service = app(WorkShiftService::class);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => 25]);

    $updated = $service->updateMetadata($shift->id, 'LEGACY', 'Legacy Caller');

    expect($updated->late_tolerance_minutes)->toBe(25);
});

it('preserves historical shift time and rejects inactive shifts for new schedules', function () {
    $shiftService = app(WorkShiftService::class);
    $scheduleService = app(EmployeeWorkScheduleService::class);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = $shiftService->create(null, 'REG', 'Reguler', '07:00', '16:00', false);
    $days = collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 5,
        'work_shift_id' => $weekday <= 5 ? $shift->id : null,
    ])->all();
    $scheduleService->createWeeklyRevision($employee->id, $days, '2026-11-18', null, 'Jadwal awal');

    $shift->start_time = '08:00';

    expect(fn () => $shift->save())->toThrow(InvalidArgumentException::class);

    $inactive = $shiftService->create(null, 'NONAKTIF', 'Nonaktif', '08:00', '17:00', false);
    $shiftService->deactivate($inactive->id);
    $inactiveDays = collect($days)->map(function (array $day) use ($inactive): array {
        if ($day['is_working_day']) {
            $day['work_shift_id'] = $inactive->id;
        }

        return $day;
    })->all();

    expect(fn () => $scheduleService->createWeeklyRevision(
        Employee::factory()->create(['joined_at' => '2025-01-01'])->id,
        $inactiveDays,
        '2026-11-18',
        null,
        'Tidak valid',
    ))->toThrow(ValidationException::class)
        ->and(EmployeeWorkSchedule::query()->where('work_shift_id', $inactive->id)->count())->toBe(0);
});

it('rejects a time change through the service when schedule configs reference the shift', function () {
    $service = app(WorkShiftService::class);
    $shift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '16:00:00']);
    EmployeeWorkSchedule::factory()->create(['work_shift_id' => $shift->id]);

    expect(fn () => $service->updateMetadata(
        $shift->id,
        $shift->code,
        $shift->name,
        15,
        '09:00',
        '18:00',
        false,
        null,
    ))->toThrow(ValidationException::class);

    expect($shift->fresh()->start_time)->toBe('07:00:00');
});

it('updates time through the service when only attendance history references the shift', function () {
    $service = app(WorkShiftService::class);
    $shift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '16:00:00']);
    EmployeeAttendance::factory()->selectedShift($shift)->create();

    $updated = $service->updateMetadata(
        $shift->id,
        $shift->code,
        $shift->name,
        15,
        '09:00',
        '18:00',
        false,
        null,
    );

    expect($updated->start_time)->toBe('09:00')
        ->and($updated->end_time)->toBe('18:00')
        ->and($shift->fresh()->start_time)->toBe('09:00');
});

it('rejects a unit change through the service when dependencies are incompatible', function () {
    $service = app(WorkShiftService::class);
    $unitA = SchoolUnit::factory()->create();
    $unitB = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unitA)->create(['code' => 'SHIFT-UNIT']);
    EmployeeWorkSchedule::factory()->create([
        'school_unit_id' => $unitA->id,
        'work_shift_id' => $shift->id,
    ]);

    expect(fn () => $service->updateMetadata(
        $shift->id,
        $shift->code,
        $shift->name,
        15,
        '07:00',
        '16:00',
        false,
        $unitB->id,
    ))->toThrow(ValidationException::class);

    expect($shift->fresh()->school_unit_id)->toBe($unitA->id);
});
