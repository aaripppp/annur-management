<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f4RuleAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

/** @param array<string, mixed> $overrides */
function f4RuleGroup(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $overrides));
}

/** @param array<string, mixed> $overrides */
function f4RuleShift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge(['school_unit_id' => null, 'is_active' => true], $overrides));
}

/** @return array<string, mixed> */
function f4RulePreview(AttendanceGroup $group, array $dates, string $type, ?WorkShift $shift = null, string $reason = 'Penyesuaian kalender bersama.'): array
{
    return app(AttendanceGroupDateRuleService::class)->preview($group->id, $dates, $type, $shift?->id, $reason, f4RuleAdmin()->id);
}

it('creates holiday rules without shifts', function () {
    $group = f4RuleGroup();
    $admin = f4RuleAdmin();
    $service = app(AttendanceGroupDateRuleService::class);
    $preview = $service->preview($group->id, ['2026-11-21'], 'holiday', null, 'Libur kegiatan yayasan.', $admin->id);
    $created = $service->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur kegiatan yayasan.', $admin->id, $preview['state_version']);

    expect($created)->toHaveCount(1)
        ->and($created->first()->rule_type)->toBe(AttendanceGroupDateRuleType::Holiday)
        ->and($created->first()->work_shift_id)->toBeNull()
        ->and($created->first()->late_tolerance_minutes)->toBeNull();
});

it('creates working rules with actual active global shifts', function () {
    $group = f4RuleGroup();
    $shift = f4RuleShift(['start_time' => '08:00:00', 'end_time' => '12:00:00', 'late_tolerance_minutes' => 20]);
    $admin = f4RuleAdmin();
    $service = app(AttendanceGroupDateRuleService::class);
    $preview = $service->preview($group->id, ['2026-11-21'], 'working', $shift->id, 'Masuk kegiatan khusus.', $admin->id);
    $created = $service->apply($group->id, ['2026-11-21'], 'working', $shift->id, 'Masuk kegiatan khusus.', $admin->id, $preview['state_version']);

    expect($created->first()->work_shift_id)->toBe($shift->id)
        ->and($created->first()->late_tolerance_minutes)->toBe(20)
        ->and($preview['shift_time'])->toBe('08:00–12:00')
        ->and($preview['late_tolerance_minutes'])->toBe(20);
});

it('rejects an invalid persisted WorkShift tolerance in preview without creating a rule', function () {
    $shift = f4RuleShift();
    DB::table('work_shifts')->where('id', $shift->id)->update(['late_tolerance_minutes' => 1441]);

    expect(fn () => f4RulePreview(f4RuleGroup(), ['2026-11-21'], 'working', $shift))
        ->toThrow(ValidationException::class, 'Toleransi keterlambatan master shift')
        ->and(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('rejects working rules without valid active global shifts', function (WorkShift|int|null $shift) {
    $shiftId = $shift instanceof WorkShift ? $shift->id : $shift;

    expect(fn () => app(AttendanceGroupDateRuleService::class)->preview(
        f4RuleGroup()->id,
        ['2026-11-21'],
        'working',
        $shiftId,
        'Masuk khusus.',
        f4RuleAdmin()->id,
    ))->toThrow(ValidationException::class);
})->with([
    'missing' => [null],
    'inactive' => fn () => f4RuleShift(['is_active' => false]),
    'unit scoped' => fn () => f4RuleShift(['school_unit_id' => SchoolUnit::factory()->create()->id]),
]);

it('enforces one active rule per group and date at the database boundary', function () {
    $group = f4RuleGroup();
    $admin = f4RuleAdmin();
    AttendanceGroupDateRule::factory()->create(['attendance_group_id' => $group->id, 'work_date' => '2026-11-21', 'created_by' => $admin->id]);

    expect(fn () => AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]))->toThrow(QueryException::class);
});

it('voids and replaces while preserving immutable history', function () {
    $service = app(AttendanceGroupDateRuleService::class);
    $group = f4RuleGroup();
    $admin = f4RuleAdmin();
    $holiday = $service->preview($group->id, ['2026-11-21'], 'holiday', null, 'Libur awal.', $admin->id);
    $old = $service->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur awal.', $admin->id, $holiday['state_version'])->first();
    $shift = f4RuleShift();
    $working = $service->preview($group->id, ['2026-11-21'], 'working', $shift->id, 'Diganti masuk.', $admin->id);
    $new = $service->apply($group->id, ['2026-11-21'], 'working', $shift->id, 'Diganti masuk.', $admin->id, $working['state_version'])->first();

    expect($old->refresh()->voided_at)->not->toBeNull()
        ->and($old->voided_by)->toBe($admin->id)
        ->and($new->id)->not->toBe($old->id)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(2)
        ->and(fn () => $old->delete())->toThrow(InvalidArgumentException::class);
});

it('allows today but rejects past dates duplicate dates and more than 31 dates', function (array $dates, bool $accepted) {
    $action = fn () => f4RulePreview(f4RuleGroup(), $dates, 'holiday');

    if ($accepted) {
        expect($action()['date_count'])->toBe(1);
    } else {
        expect($action)->toThrow(ValidationException::class);
    }
})->with([
    'today' => [['2026-11-20'], true],
    'past' => [['2026-11-19'], false],
    'duplicate' => [['2026-11-21', '2026-11-21'], false],
    'over limit' => [fn () => collect(range(1, 32))->map(fn (int $day): string => now()->addDays($day)->toDateString())->all(), false],
]);

it('keeps multi date operations atomic when any date is invalid', function () {
    $group = f4RuleGroup();

    expect(fn () => f4RulePreview($group, ['2026-11-19', '2026-11-21'], 'holiday'))->toThrow(ValidationException::class)
        ->and(AttendanceGroupDateRule::query()->where('attendance_group_id', $group->id)->count())->toBe(0);
});

it('rejects stale previews and double submits', function () {
    $service = app(AttendanceGroupDateRuleService::class);
    $group = f4RuleGroup();
    $admin = f4RuleAdmin();
    $preview = $service->preview($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id);
    $service->apply($group->id, ['2026-11-21'], 'holiday', null, 'Libur bersama.', $admin->id, $preview['state_version']);

    expect(fn () => $service->apply($group->id, ['2026-11-21'], 'holiday', null, 'Pengiriman ulang.', $admin->id, $preview['state_version']))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupDateRule::query()->where('attendance_group_id', $group->id)->count())->toBe(1);
});

it('rejects ineligible groups and unauthorized actors', function (array $groupOverrides, string $role) {
    $group = f4RuleGroup($groupOverrides);
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);

    expect(fn () => app(AttendanceGroupDateRuleService::class)->preview(
        $group->id,
        ['2026-11-21'],
        'holiday',
        null,
        'Tidak diizinkan.',
        $actor->id,
    ))->toThrow(ValidationException::class);
})->with([
    'satpam shift group' => [['schedule_mode' => AttendanceScheduleMode::Shift], User::ROLE_ADMIN],
    'non attendance group' => [['is_attendance_required' => false], User::ROLE_ADMIN],
    'inactive group' => [['is_active' => false], User::ROLE_ADMIN],
    'employee actor' => [[], User::ROLE_EMPLOYEE],
]);
