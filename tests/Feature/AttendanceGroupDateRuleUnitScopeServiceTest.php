<?php

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g42Service(): AttendanceGroupDateRuleService
{
    return app(AttendanceGroupDateRuleService::class);
}

function g42Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function g42Group(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g42Unit(string $code, bool $isActive = true): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'is_active' => $isActive]);
}

/** @param array<string, mixed> $overrides */
function g42Shift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ], $overrides));
}

/**
 * @param  list<string>  $dates
 * @return array<string, mixed>
 */
function g42Preview(AttendanceGroup $group, array $dates, string $type, ?WorkShift $shift, User $admin, ?int $schoolUnitId = null, string $reason = 'Penyesuaian kalender bersama.'): array
{
    return g42Service()->preview($group->id, $dates, $type, $shift?->id, $reason, $admin->id, $schoolUnitId);
}

/**
 * @param  list<string>  $dates
 * @return Collection<int, AttendanceGroupDateRule>
 */
function g42Apply(AttendanceGroup $group, array $dates, string $type, ?WorkShift $shift, User $admin, ?int $schoolUnitId = null, string $reason = 'Penyesuaian kalender bersama.'): Collection
{
    $preview = g42Preview($group, $dates, $type, $shift, $admin, $schoolUnitId, $reason);

    return g42Service()->apply($group->id, $dates, $type, $shift?->id, $reason, $admin->id, $preview['state_version'], $schoolUnitId);
}

/** @param list<string> $dates */
function g42Void(AttendanceGroup $group, array $dates, User $admin, ?int $schoolUnitId = null, string $reason = 'Aturan dibatalkan.'): int
{
    $stateVersion = g42Preview($group, $dates, 'holiday', null, $admin, $schoolUnitId, $reason)['state_version'];

    return g42Service()->voidFutureRules($group->id, $dates, $reason, $admin->id, $stateVersion, $schoolUnitId);
}

function g42ActiveRule(AttendanceGroup $group, string $date, ?int $schoolUnitId): ?AttendanceGroupDateRule
{
    return AttendanceGroupDateRule::query()
        ->forSchoolUnit($schoolUnitId)
        ->forWorkDate($date)
        ->whereNull('voided_at')
        ->first();
}

function g42Weekly(AttendanceGroup $group, string $date, WorkShift $shift, ?int $schoolUnitId): AttendanceGroupWorkSchedule
{
    return AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $schoolUnitId,
        'weekday' => CarbonImmutable::parse($date)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-11-20',
        'created_by' => g42Admin()->id,
    ]);
}

it('keeps the existing method signatures with the unit scope appended as an optional last argument', function () {
    $service = g42Service();

    foreach ([
        'preview' => 7,
        'apply' => 8,
        'voidFutureRules' => 6,
        'calendar' => 4,
        'defaultShiftId' => 3,
    ] as $methodName => $parameterCount) {
        $method = new ReflectionMethod($service, $methodName);
        $parameters = $method->getParameters();

        expect($method->getNumberOfParameters())->toBe($parameterCount)
            ->and($parameters[$parameterCount - 1]->getName())->toBe('schoolUnitId')
            ->and($parameters[$parameterCount - 1]->isOptional())->toBeTrue()
            ->and($parameters[$parameterCount - 1]->getType()->allowsNull())->toBeTrue();
    }
});

it('keeps legacy positional callers on the global scope', function () {
    $group = g42Group();
    $admin = g42Admin();
    $service = g42Service();
    $preview = $service->preview($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id);
    $created = $service->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id, $preview['state_version']);

    expect($preview['school_unit_id'])->toBeNull()
        ->and($created->first()->school_unit_id)->toBeNull()
        ->and(AttendanceGroupDateRule::query()->whereNull('school_unit_id')->count())->toBe(1)
        ->and(AttendanceGroupDateRule::query()->whereNotNull('school_unit_id')->count())->toBe(0);
});

it('keeps the existing preview payload valid for legacy callers', function () {
    $preview = g42Preview(g42Group(), ['2026-11-21'], 'holiday', null, g42Admin());

    expect($preview['group_id'])->toBeInt()
        ->and($preview['school_unit_id'])->toBeNull()
        ->and($preview['rule_type'])->toBe('holiday')
        ->and($preview['date_count'])->toBe(1)
        ->and($preview['dates'][0]['after'])->toBe('Libur')
        ->and($preview['state_version'])->toBeString();
});

it('keeps the existing apply behavior for legacy callers', function () {
    $group = g42Group();
    $admin = g42Admin();
    $rule = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();

    expect($rule->attendance_group_id)->toBe($group->id)
        ->and($rule->school_unit_id)->toBeNull()
        ->and($rule->created_by)->toBe($admin->id)
        ->and($rule->reason)->toBe('Penyesuaian kalender bersama.')
        ->and($rule->voided_at)->toBeNull();
});

it('allows global and SD rules to coexist on the same date', function () {
    $group = g42Group();
    $admin = g42Admin();
    $unit = g42Unit('SD');
    $shift = g42Shift();

    g42Apply($group, ['2026-11-21'], 'holiday', null, $admin);
    g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $unit->id);

    expect(g42ActiveRule($group, '2026-11-21', null)?->rule_type->value)->toBe('holiday')
        ->and(g42ActiveRule($group, '2026-11-21', $unit->id)?->rule_type->value)->toBe('working')
        ->and(AttendanceGroupDateRule::query()->count())->toBe(2);
});

it('allows global and SMP rules to coexist on the same date', function () {
    $group = g42Group();
    $admin = g42Admin();
    $unit = g42Unit('SMP');
    $shift = g42Shift();

    g42Apply($group, ['2026-11-21'], 'holiday', null, $admin);
    g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $unit->id);

    expect(g42ActiveRule($group, '2026-11-21', null))->not->toBeNull()
        ->and(g42ActiveRule($group, '2026-11-21', $unit->id))->not->toBeNull();
});

it('allows SD and SMP rules to coexist on the same date', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $smp = g42Unit('SMP');
    $shift = g42Shift();

    g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id);
    g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $smp->id);

    expect(g42ActiveRule($group, '2026-11-21', $sd->id)?->rule_type->value)->toBe('holiday')
        ->and(g42ActiveRule($group, '2026-11-21', $smp->id)?->rule_type->value)->toBe('working');
});

it('does not void the global rule when revising the SD rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $shift = g42Shift();

    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();
    $oldSd = g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $sd->id)->first();
    $newSd = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id)->first();

    expect($global->refresh()->voided_at)->toBeNull()
        ->and($oldSd->refresh()->voided_at)->not->toBeNull()
        ->and($newSd->id)->not->toBe($oldSd->id)
        ->and(g42ActiveRule($group, '2026-11-21', $sd->id)?->id)->toBe($newSd->id);
});

it('does not void the SMP rule when revising the SD rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $smp = g42Unit('SMP');

    $smpRule = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $smp->id)->first();
    g42Apply($group, ['2026-11-21'], 'working', g42Shift(), $admin, $sd->id);
    g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id);

    expect($smpRule->refresh()->voided_at)->toBeNull()
        ->and(g42ActiveRule($group, '2026-11-21', $smp->id)?->id)->toBe($smpRule->id);
});

it('does not void the SD rule when revising the global rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');

    $sdRule = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id)->first();
    $global = g42Apply($group, ['2026-11-21'], 'working', g42Shift(), $admin)->first();
    $newGlobal = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();

    expect($sdRule->refresh()->voided_at)->toBeNull()
        ->and($global->refresh()->voided_at)->not->toBeNull()
        ->and(g42ActiveRule($group, '2026-11-21', null)?->id)->toBe($newGlobal->id);
});

it('does not void the global rule when voiding the SD rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');

    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();
    $sdRule = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id)->first();

    expect(g42Void($group, ['2026-11-21'], $admin, $sd->id))->toBe(1)
        ->and($global->refresh()->voided_at)->toBeNull()
        ->and($sdRule->refresh()->voided_at)->not->toBeNull();
});

it('does not void the SMP rule when voiding the global rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $smp = g42Unit('SMP');

    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();
    $smpRule = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $smp->id)->first();

    expect(g42Void($group, ['2026-11-21'], $admin))->toBe(1)
        ->and($global->refresh()->voided_at)->not->toBeNull()
        ->and($smpRule->refresh()->voided_at)->toBeNull();
});

it('accepts an active unit for write operations', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $shift = g42Shift();

    $preview = g42Preview($group, ['2026-11-21'], 'working', $shift, $admin, $sd->id);
    $rule = g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $sd->id)->first();

    expect($preview['school_unit_id'])->toBe($sd->id)
        ->and($rule->school_unit_id)->toBe($sd->id);
});

it('rejects inactive and missing units for write operations', function (?int $unitId) {
    $group = g42Group();
    $admin = g42Admin();

    expect(fn () => g42Preview($group, ['2026-11-21'], 'holiday', null, $admin, $unitId))
        ->toThrow(ValidationException::class)
        ->and(fn () => g42Service()->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur.', $admin->id, 'invalid', $unitId))
        ->toThrow(ValidationException::class);
})->with([
    'inactive unit' => fn () => g42Unit('SD-LAMA', false)->id,
    'missing unit' => [999999],
]);

it('accepts a global shift for a global working rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $shift = g42Shift();

    $rule = g42Apply($group, ['2026-11-21'], 'working', $shift, $admin)->first();

    expect($rule->work_shift_id)->toBe($shift->id)
        ->and($rule->school_unit_id)->toBeNull();
});

it('rejects a unit shift for a global working rule', function () {
    $sd = g42Unit('SD');
    $shift = g42Shift(['school_unit_id' => $sd->id]);

    expect(fn () => g42Preview(g42Group(), ['2026-11-21'], 'working', $shift, g42Admin()))
        ->toThrow(ValidationException::class);
});

it('accepts a global shift for a unit working rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $shift = g42Shift();

    $rule = g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $sd->id)->first();

    expect($rule->work_shift_id)->toBe($shift->id)
        ->and($rule->school_unit_id)->toBe($sd->id);
});

it('accepts an own unit shift for a unit working rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $shift = g42Shift(['school_unit_id' => $sd->id]);

    $rule = g42Apply($group, ['2026-11-21'], 'working', $shift, $admin, $sd->id)->first();

    expect($rule->work_shift_id)->toBe($shift->id)
        ->and($rule->school_unit_id)->toBe($sd->id);
});

it('rejects another unit shift for a unit working rule', function () {
    $sd = g42Unit('SD');
    $smp = g42Unit('SMP');
    $shift = g42Shift(['school_unit_id' => $smp->id]);

    expect(fn () => g42Preview(g42Group(), ['2026-11-21'], 'working', $shift, g42Admin(), $sd->id))
        ->toThrow(ValidationException::class);
});

it('rejects an inactive shift for both global and unit scopes', function (bool $withUnit) {
    $unit = $withUnit ? SchoolUnit::factory()->create() : null;
    $shift = g42Shift(['is_active' => false, 'school_unit_id' => $unit?->id]);

    expect(fn () => g42Preview(g42Group(), ['2026-11-21'], 'working', $shift, g42Admin(), $unit?->id))
        ->toThrow(ValidationException::class);
})->with([
    'global scope' => [false],
    'unit scope' => [true],
]);

it('rejects stale unit previews and duplicate submissions', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $preview = g42Preview($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id);

    g42Service()->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id, $preview['state_version'], $sd->id);

    expect(fn () => g42Service()->apply($group->id, ['2026-11-21'], 'holiday', null, 'Kirim ulang.', $admin->id, $preview['state_version'], $sd->id))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupDateRule::query()->where('school_unit_id', $sd->id)->count())->toBe(1);
});

it('rejects a preview from another scope when applying a unit rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $smp = g42Unit('SMP');
    $preview = g42Preview($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id);

    expect(fn () => g42Service()->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id, $preview['state_version'], $smp->id))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('keeps multi-date operations atomic when a later date conflicts', function () {
    $group = g42Group();
    $admin = g42Admin();
    $night = g42Shift(['start_time' => '22:00:00', 'end_time' => '09:00:00', 'ends_next_day' => true]);
    $day = g42Shift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);

    $existing = g42Apply($group, ['2026-11-23'], 'working', $night, $admin)->first();
    $preview = g42Preview($group, ['2026-11-25'], 'working', $day, $admin);

    expect(fn () => g42Service()->apply($group->id, ['2026-11-24', '2026-11-25'], 'working', $day->id, 'Masuk dua hari.', $admin->id, $preview['state_version']))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(1)
        ->and(g42ActiveRule($group, '2026-11-24', null))->toBeNull()
        ->and(g42ActiveRule($group, '2026-11-25', null))->toBeNull()
        ->and($existing->refresh()->voided_at)->toBeNull();
});

it('relies on the scoped database constraint to reject duplicate active rules', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');

    AttendanceGroupDateRule::factory()->forUnit($sd)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(fn () => AttendanceGroupDateRule::factory()->forUnit($sd)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]))->toThrow(QueryException::class)
        ->and(AttendanceGroupDateRule::query()
            ->forSchoolUnit($sd->id)
            ->forWorkDate('2026-11-21')
            ->count())->toBe(1)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(1);
});

it('preserves audit fields and void history when revising a unit rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');

    $old = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin, $sd->id, 'Libur awal.')->first();
    $new = g42Apply($group, ['2026-11-21'], 'working', g42Shift(), $admin, $sd->id, 'Diganti masuk.')->first();
    $old->refresh();

    expect($old->voided_at)->not->toBeNull()
        ->and($old->voided_by)->toBe($admin->id)
        ->and($old->void_reason)->toBe('Diganti masuk.')
        ->and($old->reason)->toBe('Libur awal.')
        ->and($old->created_by)->toBe($admin->id)
        ->and($new->id)->not->toBe($old->id)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(2)
        ->and(fn () => $old->delete())->toThrow(InvalidArgumentException::class);
});

it('compares cross-day overlap only inside the requested scope', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $night = g42Shift(['start_time' => '22:00:00', 'end_time' => '09:00:00', 'ends_next_day' => true]);
    $day = g42Shift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);

    g42Apply($group, ['2026-11-23'], 'working', $night, $admin);

    expect(g42Apply($group, ['2026-11-24'], 'working', $day, $admin, $sd->id)->first())
        ->not->toBeNull()
        ->and(fn () => g42Preview($group, ['2026-11-24'], 'working', $day, $admin))
        ->toThrow(ValidationException::class);
});

it('keeps overnight shifts usable in scoped date rules', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $night = g42Shift(['start_time' => '19:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true]);

    $rule = g42Apply($group, ['2026-11-21'], 'working', $night, $admin, $sd->id)->first();

    expect($rule->work_shift_id)->toBe($night->id)
        ->and($rule->workShift->ends_next_day)->toBeTrue()
        ->and($rule->voided_at)->toBeNull();
});

it('reads the global calendar without leaking unit rules', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();
    g42Apply($group, ['2026-11-21'], 'working', g42Shift(), $admin, $sd->id);

    $day = g42Service()->calendar($group->id, '2026-11-21', '2026-11-21')['2026-11-21'];

    expect($day['rule']->id)->toBe($global->id)
        ->and($day['status'])->toBe('Libur')
        ->and($day['school_unit_id'])->toBeNull()
        ->and($day['rule_scope'])->toBe('global')
        ->and($day['has_unit_rule'])->toBeFalse();
});

it('reads the unit calendar with the unit rule and its global counterpart', function () {
    $group = g42Group();
    $admin = g42Admin();
    $sd = g42Unit('SD');
    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();
    $unit = g42Apply($group, ['2026-11-21'], 'working', g42Shift(), $admin, $sd->id)->first();

    $day = g42Service()->calendar($group->id, '2026-11-21', '2026-11-21', $sd->id)['2026-11-21'];

    expect($day['rule']->id)->toBe($unit->id)
        ->and($day['status'])->toBe('Masuk')
        ->and($day['school_unit_id'])->toBe($sd->id)
        ->and($day['rule_scope'])->toBe('unit')
        ->and($day['has_unit_rule'])->toBeTrue()
        ->and($day['global_rule']->id)->toBe($global->id);
});

it('distinguishes a global fallback from an explicit unit rule and from no rule', function () {
    $group = g42Group();
    $admin = g42Admin();
    $smp = g42Unit('SMP');
    $global = g42Apply($group, ['2026-11-21'], 'holiday', null, $admin)->first();

    $calendar = g42Service()->calendar($group->id, '2026-11-21', '2026-11-22', $smp->id);

    expect($calendar['2026-11-21']['rule']->id)->toBe($global->id)
        ->and($calendar['2026-11-21']['rule_scope'])->toBe('global')
        ->and($calendar['2026-11-21']['has_unit_rule'])->toBeFalse()
        ->and($calendar['2026-11-21']['global_rule']->id)->toBe($global->id)
        ->and($calendar['2026-11-22']['rule'])->toBeNull()
        ->and($calendar['2026-11-22']['rule_scope'])->toBeNull()
        ->and($calendar['2026-11-22']['global_rule'])->toBeNull();
});

it('keeps historical rules readable for inactive units', function () {
    $group = g42Group();
    $admin = g42Admin();
    $inactive = g42Unit('SD-LAMA', false);
    $rule = AttendanceGroupDateRule::factory()->forUnit($inactive)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    $day = g42Service()->calendar($group->id, '2026-11-21', '2026-11-21', $inactive->id)['2026-11-21'];

    expect($day['rule']->id)->toBe($rule->id)
        ->and($day['rule_scope'])->toBe('unit')
        ->and($day['school_unit_id'])->toBe($inactive->id);
});

it('uses the effective unit weekly shift as the default shift', function () {
    $group = g42Group();
    $sd = g42Unit('SD');
    $globalShift = g42Shift(['code' => 'GLOBAL-1']);
    $unitShift = g42Shift(['code' => 'SD-1', 'school_unit_id' => $sd->id]);

    g42Weekly($group, '2026-11-21', $globalShift, null);
    g42Weekly($group, '2026-11-21', $unitShift, $sd->id);

    expect(g42Service()->defaultShiftId($group->id, ['2026-11-21'], $sd->id))->toBe($unitShift->id)
        ->and(g42Service()->defaultShiftId($group->id, ['2026-11-21']))->toBe($globalShift->id);
});

it('falls back to the global weekly shift when the unit has no routine', function () {
    $group = g42Group();
    $smp = g42Unit('SMP');
    $globalShift = g42Shift(['code' => 'GLOBAL-2']);

    g42Weekly($group, '2026-11-21', $globalShift, null);

    expect(g42Service()->defaultShiftId($group->id, ['2026-11-21'], $smp->id))->toBe($globalShift->id)
        ->and(g42Service()->defaultShiftId($group->id, ['2026-11-22'], $smp->id))->toBeNull();
});
