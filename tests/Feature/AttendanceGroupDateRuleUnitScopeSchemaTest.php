<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g41DateRuleAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function g41DateRuleGroup(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g41DateRuleUnit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'is_active' => true]);
}

/** @return array<string, mixed> */
function g41LegacyDateRuleRow(AttendanceGroup $group, int $createdBy, ?int $schoolUnitId = null, string $workDate = '2026-11-21'): array
{
    return [
        'attendance_group_id' => $group->id,
        'school_unit_id' => $schoolUnitId,
        'work_date' => $workDate,
        'rule_type' => AttendanceGroupDateRuleType::Holiday->value,
        'work_shift_id' => null,
        'reason' => 'Baris legacy kalender bersama.',
        'created_by' => $createdBy,
        'voided_at' => null,
        'voided_by' => null,
        'void_reason' => null,
        'created_at' => now()->toDateTimeString(),
        'updated_at' => now()->toDateTimeString(),
    ];
}

it('adds nullable unit scope and generated scope columns with scoped indexes', function () {
    expect(Schema::hasColumn('attendance_group_date_rules', 'school_unit_id'))->toBeTrue()
        ->and(Schema::hasColumn('attendance_group_date_rules', 'unit_scope_school_unit_id'))->toBeTrue()
        ->and(Schema::hasColumn('attendance_group_date_rules', 'active_unit_scope_school_unit_id'))->toBeTrue();

    $indexes = collect(Schema::getIndexes('attendance_group_date_rules'))->pluck('name')->all();

    expect($indexes)->toContain('agdr_active_scope_date_uniq');
    expect($indexes)->toContain('agdr_scope_date_void_idx');
    expect($indexes)->not->toContain('agdr_active_group_date_uniq');
    expect($indexes)->not->toContain('agdr_group_date_void_idx');

    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();

    DB::table('attendance_group_date_rules')->insert(g41LegacyDateRuleRow($group, $admin->id));

    $row = DB::table('attendance_group_date_rules')->firstOrFail();

    expect($row->school_unit_id)->toBeNull()
        ->and((int) $row->unit_scope_school_unit_id)->toBe(0)
        ->and((int) $row->active_unit_scope_school_unit_id)->toBe(0)
        ->and(AttendanceGroupDateRule::query()->count())->toBe(1);
});

it('enforces a valid school unit foreign key', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    DB::table('attendance_group_date_rules')->insert(g41LegacyDateRuleRow($group, $admin->id, $unit->id));

    expect((int) DB::table('attendance_group_date_rules')->value('school_unit_id'))->toBe($unit->id);

    expect(fn () => DB::table('attendance_group_date_rules')->insert(
        g41LegacyDateRuleRow($group, $admin->id, 999999, '2026-11-22'),
    ))->toThrow(QueryException::class);
});

it('derives generated unit scope from global and unit specific rules', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect((int) DB::table('attendance_group_date_rules')
        ->whereDate('work_date', '2026-11-21')
        ->value('unit_scope_school_unit_id'))->toBe(0);

    AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-22',
        'created_by' => $admin->id,
    ]);

    expect((int) DB::table('attendance_group_date_rules')
        ->whereDate('work_date', '2026-11-22')
        ->value('unit_scope_school_unit_id'))->toBe($unit->id)
        ->and((int) DB::table('attendance_group_date_rules')
            ->whereDate('work_date', '2026-11-22')
            ->value('active_unit_scope_school_unit_id'))->toBe($unit->id);
});

it('nulls every active generated column when a rule is voided', function () {
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');
    $rule = AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => g41DateRuleGroup()->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect((int) DB::table('attendance_group_date_rules')
        ->where('id', $rule->id)
        ->value('active_unit_scope_school_unit_id'))->toBe($unit->id);

    $rule->update([
        'voided_at' => now(),
        'voided_by' => $admin->id,
        'void_reason' => 'Diganti aturan lain.',
    ]);

    $row = DB::table('attendance_group_date_rules')->where('id', $rule->id)->firstOrFail();

    expect($row->active_group_id)->toBeNull()
        ->and($row->active_work_date)->toBeNull()
        ->and($row->active_unit_scope_school_unit_id)->toBeNull()
        ->and((int) $row->unit_scope_school_unit_id)->toBe($unit->id);
});

it('rejects duplicate global rules on the same group and date', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();

    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(fn () => AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]))->toThrow(QueryException::class);
});

it('rejects duplicate unit rules on the same group and date', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(fn () => AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]))->toThrow(QueryException::class);
});

it('allows global and unit rules to coexist on the same group and date', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    $global = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);
    $unitRule = AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(AttendanceGroupDateRule::query()->count())->toBe(2)
        ->and($global->school_unit_id)->toBeNull()
        ->and($unitRule->school_unit_id)->toBe($unit->id)
        ->and((int) DB::table('attendance_group_date_rules')->where('id', $global->id)->value('unit_scope_school_unit_id'))->toBe(0)
        ->and((int) DB::table('attendance_group_date_rules')->where('id', $unitRule->id)->value('unit_scope_school_unit_id'))->toBe($unit->id);
});

it('allows two unit scopes to coexist on the same group and date', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $sd = g41DateRuleUnit('SD');
    $smp = g41DateRuleUnit('SMP');

    $sdRule = AttendanceGroupDateRule::factory()->forUnit($sd)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);
    $smpRule = AttendanceGroupDateRule::factory()->forUnit($smp)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(AttendanceGroupDateRule::query()->count())->toBe(2)
        ->and($sdRule->school_unit_id)->toBe($sd->id)
        ->and($smpRule->school_unit_id)->toBe($smp->id);
});

it('does not let a voided rule block an active replacement', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    $old = AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    $old->update([
        'voided_at' => now(),
        'voided_by' => $admin->id,
        'void_reason' => 'Diganti.',
    ]);

    $replacement = AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    expect(AttendanceGroupDateRule::query()->count())->toBe(2)
        ->and(AttendanceGroupDateRule::query()->active()->count())->toBe(1)
        ->and($replacement->id)->not->toBe($old->id)
        ->and($replacement->voided_at)->toBeNull();
});

it('keeps legacy rows global and readable by existing group date queries', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();
    $unit = g41DateRuleUnit('SD');

    DB::table('attendance_group_date_rules')->insert([
        g41LegacyDateRuleRow($group, $admin->id, null, '2026-11-21'),
        g41LegacyDateRuleRow($group, $admin->id, $unit->id, '2026-11-22'),
    ]);

    $global = AttendanceGroupDateRule::query()
        ->active()
        ->forWorkDate('2026-11-21')
        ->where('attendance_group_id', $group->id)
        ->forSchoolUnit(null)
        ->firstOrFail();

    $unitRule = AttendanceGroupDateRule::query()
        ->active()
        ->forWorkDate('2026-11-22')
        ->where('attendance_group_id', $group->id)
        ->forSchoolUnit($unit->id)
        ->firstOrFail();

    expect($global->school_unit_id)->toBeNull()
        ->and($global->schoolUnit)->toBeNull()
        ->and($unitRule->school_unit_id)->toBe($unit->id)
        ->and($global->id)->not->toBe($unitRule->id);
});

it('preserves void history after a replacement rule is created', function () {
    $group = g41DateRuleGroup();
    $admin = g41DateRuleAdmin();

    $old = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    $old->update([
        'voided_at' => now(),
        'voided_by' => $admin->id,
        'void_reason' => 'Perubahan kebijakan.',
    ]);

    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    $voided = $old->fresh();

    expect($voided->voided_at)->not->toBeNull()
        ->and($voided->voided_by)->toBe($admin->id)
        ->and($voided->void_reason)->toBe('Perubahan kebijakan.')
        ->and($voided->school_unit_id)->toBeNull()
        ->and(AttendanceGroupDateRule::query()->count())->toBe(2);
});

it('forbids changing the school unit scope in place', function () {
    $admin = g41DateRuleAdmin();
    $sd = g41DateRuleUnit('SD');
    $smp = g41DateRuleUnit('SMP');
    $rule = AttendanceGroupDateRule::factory()->forUnit($sd)->create([
        'attendance_group_id' => g41DateRuleGroup()->id,
        'work_date' => '2026-11-21',
        'created_by' => $admin->id,
    ]);

    $rule->school_unit_id = $smp->id;

    expect(fn () => $rule->save())->toThrow(InvalidArgumentException::class);

    $rule->refresh();
    $rule->school_unit_id = null;

    expect(fn () => $rule->save())->toThrow(InvalidArgumentException::class);
});

it('forbids deleting date rule history', function () {
    $rule = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => g41DateRuleGroup()->id,
        'work_date' => '2026-11-21',
        'created_by' => g41DateRuleAdmin()->id,
    ]);

    expect(fn () => $rule->delete())->toThrow(InvalidArgumentException::class);
});

it('defaults the factory to a global rule', function () {
    $rule = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => g41DateRuleGroup()->id,
        'work_date' => '2026-11-21',
        'created_by' => g41DateRuleAdmin()->id,
    ]);

    expect($rule->school_unit_id)->toBeNull()
        ->and($rule->schoolUnit)->toBeNull()
        ->and((int) DB::table('attendance_group_date_rules')->where('id', $rule->id)->value('unit_scope_school_unit_id'))->toBe(0);
});

it('supports the minimal unit specific factory helper', function () {
    $unit = g41DateRuleUnit('SD');
    $rule = AttendanceGroupDateRule::factory()->forUnit($unit)->create([
        'attendance_group_id' => g41DateRuleGroup()->id,
        'work_date' => '2026-11-21',
        'created_by' => g41DateRuleAdmin()->id,
    ]);

    expect($rule->school_unit_id)->toBe($unit->id)
        ->and($rule->schoolUnit->id)->toBe($unit->id)
        ->and((int) DB::table('attendance_group_date_rules')->where('id', $rule->id)->value('unit_scope_school_unit_id'))->toBe($unit->id);
});
