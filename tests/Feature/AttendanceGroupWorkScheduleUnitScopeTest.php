<?php

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupWorkScheduleService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g1Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function g1Group(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g1Unit(string $code = 'SD'): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'is_active' => true]);
}

/** @param array<string, mixed> $overrides */
function g1Shift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
    ], $overrides));
}

/** @return list<array{weekday:int,is_working_day:bool,work_shift_id:?int,late_tolerance_minutes:int}> */
function g1Days(WorkShift $weekdayShift, ?WorkShift $saturdayShift = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 6,
        'work_shift_id' => $weekday <= 5 ? $weekdayShift->id : ($weekday === 6 ? ($saturdayShift ?? $weekdayShift)->id : null),
        'late_tolerance_minutes' => $weekday <= 6 ? 10 : 0,
    ])->all();
}

/** @return Collection<int, AttendanceGroupWorkSchedule> */
function g1Save(
    AttendanceGroup $group,
    array $days,
    string $date = '2026-11-19',
    SchoolUnit|int|null $unit = null,
): Collection {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $admin = g1Admin();
    $reason = 'Penetapan jam kerja.';
    $unitId = $unit instanceof SchoolUnit ? $unit->id : $unit;

    $preview = $unitId === null
        ? $service->preview($group->id, $days, $date, $reason, $admin->id)
        : $service->preview($group->id, $days, $date, $reason, $admin->id, $unitId);

    if ($unitId === null) {
        return $service->saveRevision($group->id, $days, $date, $reason, $admin->id, $preview['state_version']);
    }

    return $service->saveRevision($group->id, $days, $date, $reason, $admin->id, $preview['state_version'], $unitId);
}

/** @return array<string, mixed> */
function g1LegacyRow(AttendanceGroup $group, WorkShift $shift, int $weekday, ?int $unitId, string $date): array
{
    return [
        'attendance_group_id' => $group->id,
        'school_unit_id' => $unitId,
        'weekday' => $weekday,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'late_tolerance_minutes' => 10,
        'effective_from' => $date,
        'effective_until' => null,
        'revision_key' => (string) Str::uuid(),
        'change_reason' => 'Baris legacy.',
        'created_by' => g1Admin()->id,
        'created_at' => now()->toDateTimeString(),
        'updated_at' => now()->toDateTimeString(),
    ];
}

it('adds nullable unit scope and generated scope column while preserving legacy rows', function () {
    expect(Schema::hasColumn('attendance_group_work_schedules', 'school_unit_id'))->toBeTrue()
        ->and(Schema::hasColumn('attendance_group_work_schedules', 'unit_scope_school_unit_id'))->toBeTrue();

    $group = g1Group();
    $shift = g1Shift();

    DB::table('attendance_group_work_schedules')->insert(g1LegacyRow($group, $shift, 1, null, '2026-11-19'));

    $row = DB::table('attendance_group_work_schedules')->firstOrFail();

    expect($row->school_unit_id)->toBeNull()
        ->and((int) $row->unit_scope_school_unit_id)->toBe(0)
        ->and(AttendanceGroupWorkSchedule::query()->count())->toBe(1);
});

it('stores global schedules with a null school unit id', function () {
    $created = g1Save(g1Group(), g1Days(g1Shift()));

    expect($created->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === null))->toBeTrue()
        ->and((int) DB::table('attendance_group_work_schedules')->value('unit_scope_school_unit_id'))->toBe(0);
});

it('stores unit specific schedules with the selected school unit id', function () {
    $unit = g1Unit();
    $created = g1Save(g1Group(), g1Days(g1Shift()), '2026-11-19', $unit);

    expect($created->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === $unit->id))->toBeTrue()
        ->and((int) DB::table('attendance_group_work_schedules')->value('unit_scope_school_unit_id'))->toBe($unit->id);
});

it('rejects duplicate global rows at the same weekday and effective date', function () {
    $group = g1Group();
    $shift = g1Shift();
    g1Save($group, g1Days($shift));

    expect(fn () => AttendanceGroupWorkSchedule::query()->create(
        g1LegacyRow($group, $shift, 1, null, '2026-11-19'),
    ))->toThrow(QueryException::class);
});

it('rejects duplicate unit rows at the same weekday and effective date', function () {
    $group = g1Group();
    $unit = g1Unit();
    $shift = g1Shift();
    g1Save($group, g1Days($shift), '2026-11-19', $unit);

    expect(fn () => AttendanceGroupWorkSchedule::query()->create(
        g1LegacyRow($group, $shift, 1, $unit->id, '2026-11-19'),
    ))->toThrow(QueryException::class);
});

it('allows global and SD scopes to coexist for the same group weekday and date', function () {
    $group = g1Group();
    $sd = g1Unit();
    $shift = g1Shift();

    g1Save($group, g1Days($shift));
    g1Save($group, g1Days($shift), '2026-11-19', $sd);

    expect(AttendanceGroupWorkSchedule::query()->count())->toBe(14)
        ->and(AttendanceGroupWorkSchedule::query()->whereNull('school_unit_id')->count())->toBe(7)
        ->and(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $sd->id)->count())->toBe(7);
});

it('allows SD and SMP scopes to coexist for the same group weekday and date', function () {
    $group = g1Group();
    $sd = g1Unit('SD');
    $smp = g1Unit('SMP');
    $shift = g1Shift();

    g1Save($group, g1Days($shift), '2026-11-19', $sd);
    g1Save($group, g1Days($shift), '2026-11-19', $smp);

    expect(AttendanceGroupWorkSchedule::query()->count())->toBe(14)
        ->and(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $sd->id)->count())->toBe(7)
        ->and(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $smp->id)->count())->toBe(7);
});

it('keeps the global preview backward compatible', function () {
    $preview = app(AttendanceGroupWorkScheduleService::class)->preview(
        g1Group()->id,
        g1Days(g1Shift()),
        '2026-11-19',
        'Penetapan jam kerja.',
        g1Admin()->id,
    );

    expect($preview['school_unit_id'])->toBeNull()
        ->and($preview['is_revision'])->toBeFalse()
        ->and($preview['days'])->toHaveCount(7)
        ->and($preview['effective_from'])->toBe('2026-11-19');
});

it('keeps the global save revision backward compatible', function () {
    $created = g1Save(g1Group(), g1Days(g1Shift()));

    expect($created)->toHaveCount(7)
        ->and($created->pluck('weekday')->sort()->values()->all())->toBe(range(1, 7))
        ->and($created->pluck('revision_key')->unique())->toHaveCount(1)
        ->and($created->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === null))->toBeTrue();
});

it('keeps the global history backward compatible when unit scopes exist', function () {
    $group = g1Group();
    $shift = g1Shift();

    g1Save($group, g1Days($shift));
    g1Save($group, g1Days($shift), '2026-11-19', g1Unit());

    $history = app(AttendanceGroupWorkScheduleService::class)->history($group->id);

    expect($history)->toHaveCount(1)
        ->and($history->first()->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === null))->toBeTrue();
});

it('keeps global rows untouched when saving an SD scope', function () {
    $group = g1Group();
    $shift = g1Shift();
    $sd = g1Unit();

    $global = g1Save($group, g1Days($shift));
    $sdRows = g1Save($group, g1Days($shift), '2026-11-19', $sd);

    expect($global->first()->refresh()->effective_until)->toBeNull()
        ->and($sdRows->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === $sd->id))->toBeTrue();
});

it('keeps global and SD rows untouched when saving an SMP scope', function () {
    $group = g1Group();
    $shift = g1Shift();
    $sd = g1Unit('SD');
    $smp = g1Unit('SMP');

    $global = g1Save($group, g1Days($shift));
    $sdRows = g1Save($group, g1Days($shift), '2026-11-19', $sd);
    $smpRows = g1Save($group, g1Days($shift), '2026-11-19', $smp);

    expect($global->first()->refresh()->effective_until)->toBeNull()
        ->and($sdRows->first()->refresh()->effective_until)->toBeNull()
        ->and($smpRows->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === $smp->id))->toBeTrue();
});

it('isolates a future SD revision from global and SMP scopes', function () {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $group = g1Group();
    $sd = g1Unit('SD');
    $smp = g1Unit('SMP');
    $oldShift = g1Shift();
    $newShift = g1Shift(['start_time' => '08:00:00', 'end_time' => '15:00:00']);

    $global = g1Save($group, g1Days($oldShift));
    $sdRows = g1Save($group, g1Days($oldShift), '2026-11-19', $sd);
    $smpRows = g1Save($group, g1Days($oldShift), '2026-11-19', $smp);
    $newSdRows = g1Save($group, g1Days($newShift), '2026-12-01', $sd);

    expect($sdRows->first()->refresh()->effective_until->toDateString())->toBe('2026-12-01')
        ->and($global->first()->refresh()->effective_until)->toBeNull()
        ->and($smpRows->first()->refresh()->effective_until)->toBeNull()
        ->and($service->effectiveRevision($group->id, '2026-11-30', $sd->id)->first()->work_shift_id)->toBe($oldShift->id)
        ->and($service->effectiveRevision($group->id, '2026-12-01', $sd->id)->first()->work_shift_id)->toBe($newShift->id)
        ->and(AttendanceGroupWorkSchedule::query()->count())->toBe(28)
        ->and($newSdRows->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->school_unit_id === $sd->id))->toBeTrue();
});

it('preserves future effective dates for each scope', function () {
    $group = g1Group();
    $sd = g1Unit();
    $shift = g1Shift();

    g1Save($group, g1Days($shift), '2026-11-19', $sd);

    $preview = app(AttendanceGroupWorkScheduleService::class)->preview(
        $group->id,
        g1Days($shift),
        '2026-12-01',
        'Revisi Desember.',
        g1Admin()->id,
        $sd->id,
    );

    expect($preview['effective_from'])->toBe('2026-12-01')
        ->and($preview['is_revision'])->toBeTrue();
});

it('rejects overlapping revisions within the same scope', function () {
    $group = g1Group();
    $sd = g1Unit();
    $shift = g1Shift();

    g1Save($group, g1Days($shift));
    g1Save($group, g1Days($shift), '2026-11-19', $sd);

    expect(fn () => g1Save($group, g1Days($shift)))->toThrow(ValidationException::class);

    expect(fn () => g1Save($group, g1Days($shift), '2026-11-19', $sd))->toThrow(ValidationException::class);
});

it('preserves all seven weekdays in every scoped revision', function () {
    $created = g1Save(g1Group(), g1Days(g1Shift()), '2026-11-19', g1Unit());

    expect($created)->toHaveCount(7)
        ->and($created->pluck('weekday')->sort()->values()->all())->toBe(range(1, 7));
});

it('keeps Saturday separate from Monday through Friday', function () {
    $weekday = g1Shift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $saturday = g1Shift(['start_time' => '08:00:00', 'end_time' => '12:00:00', 'name' => 'Sabtu']);

    $created = g1Save(g1Group(), g1Days($weekday, $saturday));

    expect($created->whereBetween('weekday', [1, 5])->pluck('work_shift_id')->unique()->all())->toBe([$weekday->id])
        ->and($created->firstWhere('weekday', 6)->work_shift_id)->toBe($saturday->id);
});

it('keeps Sunday off in every scope', function () {
    $created = g1Save(g1Group(), g1Days(g1Shift()), '2026-11-19', g1Unit());

    $sunday = $created->firstWhere('weekday', 7);

    expect($sunday->is_working_day)->toBeFalse()
        ->and($sunday->work_shift_id)->toBeNull();
});

it('accepts an active global shift for a global schedule', function () {
    $shift = g1Shift();
    $created = g1Save(g1Group(), g1Days($shift));

    expect($created->first()->work_shift_id)->toBe($shift->id);
});

it('accepts an active shift owned by the selected unit', function () {
    $unit = g1Unit();
    $shift = WorkShift::factory()->forUnit($unit)->create();

    $created = g1Save(g1Group(), g1Days($shift), '2026-11-19', $unit);

    expect($created->first()->work_shift_id)->toBe($shift->id)
        ->and($created->first()->school_unit_id)->toBe($unit->id);
});

it('rejects a shift owned by another school unit', function () {
    $sd = g1Unit('SD');
    $smp = g1Unit('SMP');
    $smpShift = WorkShift::factory()->forUnit($smp)->create();

    expect(fn () => g1Save(g1Group(), g1Days($smpShift), '2026-11-19', $sd))
        ->toThrow(ValidationException::class);
});

it('rejects an inactive shift in global and unit scopes', function (?SchoolUnit $unit) {
    $shift = g1Shift(['is_active' => false]);

    expect(fn () => g1Save(g1Group(), g1Days($shift), '2026-11-19', $unit))
        ->toThrow(ValidationException::class);
})->with([
    'global' => null,
    'unit' => fn () => g1Unit(),
]);

it('guards against stale preview double submit in each scope', function (?SchoolUnit $unit) {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $group = g1Group();
    $days = g1Days(g1Shift());
    $admin = g1Admin();
    $reason = 'Penetapan jam kerja.';

    $preview = $unit === null
        ? $service->preview($group->id, $days, '2026-11-19', $reason, $admin->id)
        : $service->preview($group->id, $days, '2026-11-19', $reason, $admin->id, $unit->id);

    if ($unit === null) {
        $service->saveRevision($group->id, $days, '2026-11-19', $reason, $admin->id, $preview['state_version']);

        expect(fn () => $service->saveRevision($group->id, $days, '2026-11-19', $reason, $admin->id, $preview['state_version']))
            ->toThrow(ValidationException::class);
    } else {
        $service->saveRevision($group->id, $days, '2026-11-19', $reason, $admin->id, $preview['state_version'], $unit->id);

        expect(fn () => $service->saveRevision($group->id, $days, '2026-11-19', $reason, $admin->id, $preview['state_version'], $unit->id))
            ->toThrow(ValidationException::class);
    }

    expect(AttendanceGroupWorkSchedule::query()->count())->toBe(7);
})->with([
    'global' => null,
    'unit' => fn () => g1Unit(),
]);

it('rejects an inactive or missing school unit scope', function (array $unitState, bool $expectException) {
    $group = g1Group();
    $shift = g1Shift();
    $unitId = null;

    if (isset($unitState['inactive'])) {
        $unitId = SchoolUnit::factory()->create(['is_active' => false])->id;
    } elseif (isset($unitState['missing'])) {
        $unitId = 999999;
    }

    $action = fn () => g1Save($group, g1Days($shift), '2026-11-19', $unitId);

    if ($expectException) {
        expect($action)->toThrow(ValidationException::class);
    } else {
        expect($action())->toHaveCount(7);
    }
})->with([
    'inactive unit' => [['inactive' => true], true],
    'missing unit' => [['missing' => true], true],
    'active unit' => [[], false],
]);
