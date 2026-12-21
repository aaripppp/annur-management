<?php

use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeWorkScheduleService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function weeklyScheduleDays(WorkShift $shift, array $workingWeekdays = [1, 2, 3, 4, 5], ?int $schoolUnitId = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => in_array($weekday, $workingWeekdays, true),
        'work_shift_id' => in_array($weekday, $workingWeekdays, true) ? $shift->id : null,
        'school_unit_id' => $schoolUnitId,
    ])->all();
}

it('stores exactly seven weekdays with working and nonworking days in one revision', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => 20]);
    $actor = User::factory()->create();

    $revision = app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Jadwal guru reguler',
        $actor->id,
    );

    expect($revision)->toHaveCount(7)
        ->and($revision->pluck('weekday')->sort()->values()->all())->toBe(range(1, 7))
        ->and($revision->pluck('revision_key')->unique())->toHaveCount(1)
        ->and($revision->where('is_working_day', true))->toHaveCount(5)
        ->and($revision->where('is_working_day', true)->every(fn ($row): bool => $row->late_tolerance_minutes === 20))->toBeTrue()
        ->and($revision->where('is_working_day', false)->every(fn ($row): bool => $row->work_shift_id === null))->toBeTrue()
        ->and($revision->where('is_working_day', false)->every(fn ($row): bool => $row->late_tolerance_minutes === null))->toBeTrue()
        ->and($revision->every(fn ($row): bool => $row->created_by === $actor->id))->toBeTrue();
});

it('snapshots the validated master tolerance and ignores tolerance supplied in day payloads', function (int $tolerance) {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => $tolerance]);
    $days = weeklyScheduleDays($shift);

    foreach ($days as $index => $day) {
        $days[$index]['late_tolerance_minutes'] = $day['is_working_day'] ? 999 : 500;
    }

    $revision = app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        $days,
        '2026-11-18',
        null,
        'Snapshot toleransi master',
    );

    expect($revision->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([$tolerance])
        ->and($revision->where('is_working_day', false)->pluck('late_tolerance_minutes')->unique()->all())->toBe([null]);
})->with([
    'zero' => 0,
    'ten' => 10,
    'twenty' => 20,
    'maximum' => 1440,
]);

it('preserves an old schedule snapshot when the master changes and snapshots the new revision', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => 10]);
    $service = app(EmployeeWorkScheduleService::class);
    $oldRevision = $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Tolerance awal',
    );

    $shift->update(['late_tolerance_minutes' => 20]);

    $newRevision = $service->reviseWeeklySchedule(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-12-01',
        null,
        'Tolerance baru',
    );

    expect($oldRevision->where('is_working_day', true)->map->fresh()->pluck('late_tolerance_minutes')->unique()->all())->toBe([10])
        ->and($newRevision->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20]);
});

it('rejects an invalid persisted WorkShift tolerance without creating partial rows', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    DB::table('work_shifts')->where('id', $shift->id)->update(['late_tolerance_minutes' => 1441]);

    expect(fn () => app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Tolerance invalid',
    ))->toThrow(ValidationException::class, 'Toleransi keterlambatan master shift')
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('accepts adjacent periods and rejects overlap without partial rows', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $service = app(EmployeeWorkScheduleService::class);

    $service->createWeeklyRevision($employee->id, weeklyScheduleDays($shift), '2026-11-18', '2026-12-01', 'Periode pertama');
    $service->createWeeklyRevision($employee->id, weeklyScheduleDays($shift), '2026-12-01', '2027-01-01', 'Periode adjacent');

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(14);

    expect(fn () => $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-25',
        '2026-12-10',
        'Overlap',
    ))->toThrow(ValidationException::class)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(14);
});

it('revises a schedule by closing the old period and preserving history', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $actor = User::factory()->create();
    $firstShift = WorkShift::factory()->create(['code' => 'LAMA']);
    $newShift = WorkShift::factory()->create(['code' => 'BARU', 'start_time' => '08:00:00', 'end_time' => '17:00:00']);
    $service = app(EmployeeWorkScheduleService::class);
    $oldRevision = $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($firstShift),
        '2026-11-18',
        null,
        'Awal',
    );

    $newRevision = $service->reviseWeeklySchedule(
        $employee->id,
        weeklyScheduleDays($newShift, [1, 2, 3, 4, 5, 6]),
        '2026-12-01',
        null,
        'Perubahan jam dan Sabtu',
        $actor->id,
    );

    expect($newRevision)->toHaveCount(7)
        ->and($newRevision->pluck('revision_key')->unique()->first())->not->toBe($oldRevision->first()->revision_key)
        ->and($oldRevision->first()->fresh()?->effective_until->toDateString())->toBe('2026-12-01')
        ->and($oldRevision->first()->fresh()?->ended_by)->toBe($actor->id)
        ->and($oldRevision->first()->fresh()?->cancellation_reason)->toBe('Perubahan jam dan Sabtu')
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(14);
});

it('cancels only a future revision and keeps all historical rows', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $actor = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $service = app(EmployeeWorkScheduleService::class);
    $revision = $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-12-01',
        null,
        'Future',
    );

    $cancelled = $service->cancelFutureRevision(
        $employee->id,
        $revision->first()->revision_key,
        'Rencana dibatalkan',
        $actor->id,
        '2026-11-18',
    );

    expect($cancelled->every(fn ($row): bool => $row->cancelled_at !== null))->toBeTrue()
        ->and($cancelled->every(fn ($row): bool => $row->cancelled_by === $actor->id))->toBeTrue()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('ends an active revision with actor and reason without deleting history', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $actor = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $service = app(EmployeeWorkScheduleService::class);
    $revision = $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Jadwal aktif',
    );

    $ended = $service->endRevision(
        $employee->id,
        $revision->first()->revision_key,
        '2026-12-31',
        'Kontrak jadwal selesai',
        $actor->id,
    );

    expect($ended)->toHaveCount(7)
        ->and($ended->every(fn ($row): bool => $row->effective_until->toDateString() === '2026-12-31'))->toBeTrue()
        ->and($ended->every(fn ($row): bool => $row->ended_by === $actor->id))->toBeTrue()
        ->and($ended->every(fn ($row): bool => $row->cancellation_reason === 'Kontrak jadwal selesai'))->toBeTrue()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('rejects schedules outside employment or for inactive employees', function () {
    $shift = WorkShift::factory()->create();
    $service = app(EmployeeWorkScheduleService::class);
    $ended = Employee::factory()->create([
        'joined_at' => '2026-01-01',
        'ended_at' => '2026-11-30',
    ]);
    $inactive = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'is_active' => false,
    ]);

    expect(fn () => $service->createWeeklyRevision(
        $ended->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Melewati masa kerja',
    ))->toThrow(ValidationException::class)
        ->and(fn () => $service->createWeeklyRevision(
            $inactive->id,
            weeklyScheduleDays($shift),
            '2026-11-18',
            null,
            'Pegawai nonaktif',
        ))->toThrow(ValidationException::class)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('validates active unit assignment for the whole schedule period', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $service = app(EmployeeWorkScheduleService::class);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-11-01',
        'effective_until' => '2026-12-01',
    ]);

    expect(fn () => $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift, [1, 2, 3, 4, 5], $unit->id),
        '2026-11-18',
        null,
        'Assignment tidak cukup panjang',
    ))->toThrow(ValidationException::class);

    $validEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeUnit::factory()->create([
        'employee_id' => $validEmployee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-11-01',
        'effective_until' => null,
    ]);
    $revision = $service->createWeeklyRevision(
        $validEmployee->id,
        weeklyScheduleDays($shift, [1, 2, 3, 4, 5], $unit->id),
        '2026-11-18',
        null,
        'Valid',
    );

    expect($revision)->toHaveCount(7);
});

it('keeps one employee schedule despite multiple unit assignments', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $units = SchoolUnit::factory()->count(2)->create();

    foreach ($units as $unit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    $shift = WorkShift::factory()->create();
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Satu jadwal employee',
    );

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('rejects cross-day weekly overlap and rolls back every row', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $night = WorkShift::factory()->overnight()->create([
        'start_time' => '19:00:00',
        'end_time' => '07:00:00',
    ]);
    $morning = WorkShift::factory()->create([
        'code' => 'PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
    ]);
    $days = weeklyScheduleDays($morning, [2]);
    $days[0] = [
        'weekday' => 1,
        'is_working_day' => true,
        'work_shift_id' => $night->id,
        'school_unit_id' => null,
    ];

    expect(fn () => app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        $days,
        '2026-11-18',
        null,
        'Bentrok',
    ))->toThrow(ValidationException::class)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('runs creation inside a transaction and rolls back a failed revision', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $service = app(EmployeeWorkScheduleService::class);
    $transactionLevel = null;

    EmployeeWorkSchedule::creating(function () use (&$transactionLevel): void {
        $transactionLevel = DB::transactionLevel();
    });

    $original = $service->createWeeklyRevision(
        $employee->id,
        weeklyScheduleDays($shift),
        '2026-11-18',
        null,
        'Awal',
    );

    expect($transactionLevel)->toBeGreaterThan(0);

    $inactive = WorkShift::factory()->create(['is_active' => false]);

    expect(fn () => $service->reviseWeeklySchedule(
        $employee->id,
        weeklyScheduleDays($inactive),
        '2026-12-01',
        null,
        'Gagal dan rollback',
    ))->toThrow(ValidationException::class)
        ->and($original->first()->fresh()?->effective_until)->toBeNull()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});
