<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\SchoolLevel;
use App\Livewire\AttendanceGroupWorkScheduleManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\EmployeeAttendance;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupAllowedShiftService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-03 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function allowedShiftCfgAdmin(string $role = User::ROLE_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function allowedShiftCfgGroup(string $mode = 'shift'): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'schedule_mode' => $mode === 'shift' ? AttendanceScheduleMode::Shift : AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

/** @param array<string, mixed> $overrides */
function allowedShiftCfgShift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
    ], $overrides));
}

function allowedShiftCfgService(): AttendanceGroupAllowedShiftService
{
    return app(AttendanceGroupAllowedShiftService::class);
}

/** @return list<array{work_shift_id: int, sort_order: int}> */
function allowedShiftCfgRows(AttendanceGroup $group): array
{
    return DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->orderBy('sort_order')
        ->orderBy('work_shift_id')
        ->get(['work_shift_id', 'sort_order'])
        ->map(fn (object $row): array => [
            'work_shift_id' => (int) $row->work_shift_id,
            'sort_order' => (int) $row->sort_order,
        ])
        ->all();
}

it('creates the allowed shift table with referential and unique constraints', function () {
    expect(Schema::hasTable('attendance_group_allowed_shifts'))->toBeTrue()
        ->and(Schema::hasColumns('attendance_group_allowed_shifts', [
            'attendance_group_id',
            'work_shift_id',
            'sort_order',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    DB::table('attendance_group_allowed_shifts')->insert([
        'attendance_group_id' => $group->id,
        'work_shift_id' => $shift->id,
    ]);

    expect(fn () => DB::table('attendance_group_allowed_shifts')->insert([
        'attendance_group_id' => $group->id,
        'work_shift_id' => $shift->id,
    ]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('attendance_group_allowed_shifts')->insert([
            'attendance_group_id' => 999999,
            'work_shift_id' => $shift->id,
        ]))->toThrow(QueryException::class);
});

it('exposes allowed shift relations from both attendance group and work shift', function () {
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    $group->allowedShifts()->attach($shift);

    expect($group->fresh()->allowedShifts->pluck('id')->all())->toBe([$shift->id])
        ->and($group->fresh()->allowedShifts->first()->pivot->sort_order)->toBe(0)
        ->and($shift->fresh()->allowedAttendanceGroups->pluck('id')->all())->toBe([$group->id])
        ->and($shift->fresh()->allowedAttendanceGroups->first()->pivot->sort_order)->toBe(0);
});

it('backfills existing allowed shifts per group using the previous pwa order', function () {
    $firstGroup = allowedShiftCfgGroup();
    $secondGroup = allowedShiftCfgGroup();
    $full = allowedShiftCfgShift([
        'start_time' => '07:00:00',
        'end_time' => '22:00:00',
    ]);
    $first = allowedShiftCfgShift([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'is_active' => false,
    ]);
    $second = allowedShiftCfgShift([
        'start_time' => '15:00:00',
        'end_time' => '22:00:00',
    ]);
    $overnight = allowedShiftCfgShift([
        'start_time' => '07:00:00',
        'end_time' => '06:00:00',
        'ends_next_day' => true,
    ]);
    $firstGroup->allowedShifts()->attach([$second->id, $full->id, $overnight->id, $first->id]);
    $secondGroup->allowedShifts()->attach([$second->id, $first->id]);

    $migration = require database_path('migrations/2026_12_06_135257_add_sort_order_to_attendance_group_allowed_shifts_table.php');
    $migration->down();
    $migration->up();

    expect(allowedShiftCfgRows($firstGroup))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $full->id, 'sort_order' => 2],
        ['work_shift_id' => $overnight->id, 'sort_order' => 3],
        ['work_shift_id' => $second->id, 'sort_order' => 4],
    ])->and(allowedShiftCfgRows($secondGroup))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $second->id, 'sort_order' => 2],
    ]);
});

it('stores an explicit manual order independently for each group', function () {
    $service = allowedShiftCfgService();
    $firstGroup = allowedShiftCfgGroup();
    $secondGroup = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $third = allowedShiftCfgShift();

    $service->syncOrdered(
        $firstGroup->id,
        [$second->id, $first->id, $third->id],
        [],
        $service->stateVersion($firstGroup->id),
    );
    $service->syncOrdered(
        $secondGroup->id,
        [$third->id, $second->id],
        [],
        $service->stateVersion($secondGroup->id),
    );

    expect(allowedShiftCfgRows($firstGroup))->toBe([
        ['work_shift_id' => $second->id, 'sort_order' => 1],
        ['work_shift_id' => $first->id, 'sort_order' => 2],
        ['work_shift_id' => $third->id, 'sort_order' => 3],
    ])->and(allowedShiftCfgRows($secondGroup))->toBe([
        ['work_shift_id' => $third->id, 'sort_order' => 1],
        ['work_shift_id' => $second->id, 'sort_order' => 2],
    ])->and($service->allowedShifts($firstGroup->id)->pluck('id')->all())
        ->toBe([$second->id, $first->id, $third->id]);
});

it('keeps the legacy sync caller order stable and appends new shifts last', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift(['start_time' => '15:00:00', 'end_time' => '22:00:00']);
    $second = allowedShiftCfgShift(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $newLater = allowedShiftCfgShift(['start_time' => '20:00:00', 'end_time' => '23:00:00']);
    $newEarlier = allowedShiftCfgShift(['start_time' => '18:00:00', 'end_time' => '20:00:00']);

    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );
    $service->sync(
        $group->id,
        [$second->id, $newLater->id, $first->id, $newEarlier->id],
        [],
        $service->stateVersion($group->id),
    );

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $second->id, 'sort_order' => 2],
        ['work_shift_id' => $newEarlier->id, 'sort_order' => 3],
        ['work_shift_id' => $newLater->id, 'sort_order' => 4],
    ]);
});

it('preserves an inactive shift position and restores it unchanged after reactivation', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $inactive = allowedShiftCfgShift();
    $third = allowedShiftCfgShift();

    $service->syncOrdered(
        $group->id,
        [$first->id, $inactive->id, $third->id],
        [],
        $service->stateVersion($group->id),
    );
    $inactive->update(['is_active' => false]);

    $service->sync(
        $group->id,
        [$third->id, $first->id],
        [],
        $service->stateVersion($group->id),
    );

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $inactive->id, 'sort_order' => 2],
        ['work_shift_id' => $third->id, 'sort_order' => 3],
    ]);

    $inactive->update(['is_active' => true]);

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $inactive->id, 'sort_order' => 2],
        ['work_shift_id' => $third->id, 'sort_order' => 3],
    ]);
});

it('normalizes positions after explicitly releasing an inactive shift', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $released = allowedShiftCfgShift();
    $third = allowedShiftCfgShift();

    $service->syncOrdered(
        $group->id,
        [$first->id, $released->id, $third->id],
        [],
        $service->stateVersion($group->id),
    );
    $released->update(['is_active' => false]);
    $service->sync(
        $group->id,
        [$first->id, $third->id],
        [$released->id],
        $service->stateVersion($group->id),
    );

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $third->id, 'sort_order' => 2],
    ]);
});

it('rejects duplicate and fake explicit orders', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );

    expect(fn () => $service->syncOrdered(
        $group->id,
        [$first->id, $first->id],
        [],
        $service->stateVersion($group->id),
    ))->toThrow(ValidationException::class)
        ->and(fn () => $service->syncOrdered(
            $group->id,
            [$first->id, $second->id, 999999],
            [],
            $service->stateVersion($group->id),
        ))->toThrow(ValidationException::class);

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $second->id, 'sort_order' => 2],
    ]);
});

it('removes an unchecked active shift from the explicit order without releasing it', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );

    $service->syncOrdered(
        $group->id,
        [$first->id],
        [],
        $service->stateVersion($group->id),
    );

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
    ]);
});

it('saves an empty allowed shift list when every active shift is unchecked', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );

    $service->syncOrdered(
        $group->id,
        [],
        [],
        $service->stateVersion($group->id),
    );

    expect($group->fresh()->allowedShifts)->toHaveCount(0);
});

it('keeps inactive shifts linked while unchecking all active shifts', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $active = allowedShiftCfgShift();
    $inactive = allowedShiftCfgShift();
    $service->syncOrdered(
        $group->id,
        [$active->id, $inactive->id],
        [],
        $service->stateVersion($group->id),
    );
    $inactive->update(['is_active' => false]);

    $service->syncOrdered(
        $group->id,
        [$inactive->id],
        [],
        $service->stateVersion($group->id),
    );

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $inactive->id, 'sort_order' => 1],
    ]);
});

it('detects stale reorder state and keeps double submissions free of duplicates', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );
    $staleVersion = $service->stateVersion($group->id);

    $service->syncOrdered($group->id, [$second->id, $first->id], [], $staleVersion);

    expect(fn () => $service->syncOrdered(
        $group->id,
        [$second->id, $first->id],
        [],
        $staleVersion,
    ))->toThrow(ValidationException::class)
        ->and(fn () => $service->syncOrdered(
            $group->id,
            [$first->id, $second->id],
            [],
            $staleVersion,
        ))->toThrow(ValidationException::class)
        ->and(DB::table('attendance_group_allowed_shifts')
            ->where('attendance_group_id', $group->id)
            ->count())->toBe(2)
        ->and(allowedShiftCfgRows($group))->toBe([
            ['work_shift_id' => $second->id, 'sort_order' => 1],
            ['work_shift_id' => $first->id, 'sort_order' => 2],
        ]);
});

it('reads ordered and global shift configuration without mutating it or another group', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $otherGroup = allowedShiftCfgGroup();
    $global = allowedShiftCfgShift();
    $unitShift = allowedShiftCfgShift(['school_unit_id' => SchoolUnit::factory()->create()->id]);
    $service->syncOrdered(
        $group->id,
        [$unitShift->id, $global->id],
        [],
        $service->stateVersion($group->id),
    );
    $before = DB::table('attendance_group_allowed_shifts')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all();

    expect($service->allowedShifts($group->id)->pluck('id')->all())
        ->toBe([$unitShift->id, $global->id])
        ->and($service->stateVersion($group->id))->not->toBe('')
        ->and($service->allowedShifts($otherGroup->id))->toBeEmpty();

    expect(DB::table('attendance_group_allowed_shifts')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all())->toBe($before);
});

it('saves allowed shifts for a shift group and rejects regular groups', function () {
    $service = allowedShiftCfgService();
    $shiftGroup = allowedShiftCfgGroup();
    $regularGroup = allowedShiftCfgGroup('regular');
    $globalShift = allowedShiftCfgShift();
    $unitShift = allowedShiftCfgShift(['school_unit_id' => SchoolUnit::factory()->create()->id]);

    $service->sync($shiftGroup->id, [$globalShift->id, $unitShift->id], [], $service->stateVersion($shiftGroup->id));

    expect($shiftGroup->fresh()->allowedShifts->pluck('id')->sort()->values()->all())
        ->toBe(collect([$globalShift->id, $unitShift->id])->sort()->values()->all());

    expect(fn () => $service->sync(
        $regularGroup->id,
        [$globalShift->id],
        [],
        $service->stateVersion($regularGroup->id),
    ))->toThrow(ValidationException::class);

    expect($regularGroup->fresh()->allowedShifts)->toHaveCount(0);
});

it('allows an empty allowed shift configuration', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();

    $service->sync($group->id, [], [], $service->stateVersion($group->id));

    expect($group->fresh()->allowedShifts)->toHaveCount(0);
});

it('lets an authorized admin open and save allowed shifts from the attendance group page', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Shift yang Diizinkan')
        ->assertSee('Atur Shift')
        ->assertDontSee('Tambah Aturan')
        ->call('openAllowedShiftForm')
        ->assertSet('isAllowedShiftFormOpen', true)
        ->assertSee('Atur Shift yang Diizinkan')
        ->set('allowedShiftIds', [(string) $shift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors()
        ->assertSet('isAllowedShiftFormOpen', false)
        ->assertDispatched('annur-toast');

    expect(DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->where('work_shift_id', $shift->id)
        ->exists())->toBeTrue();
});

it('opens the modal in persisted order without mutating the database', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift(['name' => 'Urutan Pertama']);
    $second = allowedShiftCfgShift(['name' => 'Urutan Kedua']);
    $third = allowedShiftCfgShift(['name' => 'Urutan Ketiga']);
    $service = allowedShiftCfgService();
    $service->syncOrdered(
        $group->id,
        [$second->id, $third->id, $first->id],
        [],
        $service->stateVersion($group->id),
    );
    $before = DB::table('attendance_group_allowed_shifts')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all();

    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->assertSet('orderedAllowedShiftIds', [(string) $second->id, (string) $third->id, (string) $first->id])
        ->assertSeeHtmlInOrder([$second->name, $third->name, $first->name])
        ->assertSee('Urutan Shift PWA');

    expect(DB::table('attendance_group_allowed_shifts')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all())->toBe($before)
        ->and($component->get('isAllowedShiftFormOpen'))->toBeTrue();
});

it('moves selected shifts up and down in local state with disabled boundaries', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift(['name' => 'Geser Pertama']);
    $second = allowedShiftCfgShift(['name' => 'Geser Kedua']);
    $third = allowedShiftCfgShift(['name' => 'Geser Ketiga']);
    $service = allowedShiftCfgService();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id, $third->id],
        [],
        $service->stateVersion($group->id),
    );
    $before = allowedShiftCfgRows($group);

    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm');
    $html = $component->html();

    expect($html)->toMatch('/data-testid="move-allowed-shift-up-'.$first->id.'"[^>]*disabled/')
        ->and($html)->toMatch('/data-testid="move-allowed-shift-down-'.$third->id.'"[^>]*disabled/');

    $component
        ->call('moveAllowedShiftDown', $first->id)
        ->assertSet('orderedAllowedShiftIds', [(string) $second->id, (string) $first->id, (string) $third->id])
        ->call('moveAllowedShiftUp', $third->id)
        ->assertSet('orderedAllowedShiftIds', [(string) $second->id, (string) $third->id, (string) $first->id]);

    expect(allowedShiftCfgRows($group))->toBe($before);
});

it('appends newly checked shifts and removes unchecked active shifts from local order', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $newShift = allowedShiftCfgShift();
    $service = allowedShiftCfgService();
    $service->syncOrdered($group->id, [$first->id], [], $service->stateVersion($group->id));

    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $first->id, (string) $newShift->id])
        ->assertSet('orderedAllowedShiftIds', [(string) $first->id, (string) $newShift->id])
        ->set('allowedShiftIds', [(string) $newShift->id])
        ->assertSet('orderedAllowedShiftIds', [(string) $newShift->id]);

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
    ]);

    $component
        ->call('closeAllowedShiftForm')
        ->call('openAllowedShiftForm')
        ->assertSet('orderedAllowedShiftIds', [(string) $first->id]);
});

it('saves manual order and restores it when the modal is reopened', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $third = allowedShiftCfgShift();
    $service = allowedShiftCfgService();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id, $third->id],
        [],
        $service->stateVersion($group->id),
    );

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->call('moveAllowedShiftDown', $first->id)
        ->call('moveAllowedShiftDown', $first->id)
        ->call('saveAllowedShifts')
        ->assertHasNoErrors()
        ->assertSet('isAllowedShiftFormOpen', false)
        ->call('openAllowedShiftForm')
        ->assertSet('orderedAllowedShiftIds', [(string) $second->id, (string) $third->id, (string) $first->id]);

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $second->id, 'sort_order' => 1],
        ['work_shift_id' => $third->id, 'sort_order' => 2],
        ['work_shift_id' => $first->id, 'sort_order' => 3],
    ]);
});

it('keeps inactive links in the complete order while reordering active shifts', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $inactive = allowedShiftCfgShift();
    $third = allowedShiftCfgShift();
    $service = allowedShiftCfgService();
    $service->syncOrdered(
        $group->id,
        [$first->id, $inactive->id, $third->id],
        [],
        $service->stateVersion($group->id),
    );
    $inactive->update(['is_active' => false]);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->assertSet('inactiveAllowedShiftIds', [(string) $inactive->id])
        ->call('moveAllowedShiftUp', $third->id)
        ->call('saveAllowedShifts')
        ->assertHasNoErrors();

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $third->id, 'sort_order' => 2],
        ['work_shift_id' => $inactive->id, 'sort_order' => 3],
    ]);
});

it('allows an admin kepegawaian to manage allowed shifts', function () {
    $admin = allowedShiftCfgAdmin(User::ROLE_ADMIN_KEPEGAWAIAN);
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    expect(Gate::forUser($admin)->allows('update', $group))->toBeTrue();

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $shift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors();

    expect($group->fresh()->allowedShifts->pluck('id')->all())->toBe([$shift->id]);
});

it('denies allowed shift configuration to roles without kepegawaian access', function () {
    $tuUnit = User::factory()->create([
        'role' => User::ROLE_TU_UNIT,
        'school_level' => SchoolLevel::SD,
        'is_active' => true,
    ]);
    $group = allowedShiftCfgGroup();

    expect(Gate::forUser($tuUnit)->denies('update', $group))->toBeTrue();

    $this->actingAs($tuUnit)
        ->get(route('attendance-group-work-schedules.index'))
        ->assertRedirect(route('tu.pending'));
});

it('rejects unknown and duplicate shift ids', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', ['999999'])
        ->call('saveAllowedShifts')
        ->assertHasErrors(['allowedShiftIds.0']);

    expect($group->fresh()->allowedShifts)->toHaveCount(0);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $shift->id, (string) $shift->id])
        ->call('saveAllowedShifts')
        ->assertHasErrors(['allowedShiftIds.0']);

    expect($group->fresh()->allowedShifts)->toHaveCount(0);
});

it('deduplicates shift ids at the service boundary', function () {
    $service = allowedShiftCfgService();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    $service->sync($group->id, [$shift->id, $shift->id], [], $service->stateVersion($group->id));

    expect(DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->count())->toBe(1);
});

it('rejects allowed shift configuration when a regular group is forced through the ui', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup('regular');

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->assertHasErrors(['allowed_shifts'])
        ->assertSet('isAllowedShiftFormOpen', false);
});

it('keeps inactive shifts linked when saving other changes', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $activeShift = allowedShiftCfgShift();
    $inactiveShift = allowedShiftCfgShift(['is_active' => false]);
    $group->allowedShifts()->attach([$activeShift->id, $inactiveShift->id]);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $activeShift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors();

    expect($group->fresh()->allowedShifts->pluck('id')->sort()->values()->all())
        ->toBe(collect([$activeShift->id, $inactiveShift->id])->sort()->values()->all());
});

it('releases an inactive shift only when the admin explicitly releases it', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $activeShift = allowedShiftCfgShift();
    $inactiveShift = allowedShiftCfgShift(['is_active' => false]);
    $group->allowedShifts()->attach([$activeShift->id, $inactiveShift->id]);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->call('toggleAllowedShiftRelease', $inactiveShift->id)
        ->assertSet('releasedAllowedShiftIds', [(string) $inactiveShift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors();

    expect($group->fresh()->allowedShifts->pluck('id')->all())->toBe([$activeShift->id]);
});

it('does not allow an active shift to be released as historical configuration', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $activeShift = allowedShiftCfgShift();
    $group->allowedShifts()->attach($activeShift);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->call('toggleAllowedShiftRelease', $activeShift->id)
        ->assertHasErrors(['allowed_shifts']);

    expect($group->fresh()->allowedShifts->pluck('id')->all())->toBe([$activeShift->id]);
});

it('rejects a stale configuration saved from an open modal', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();
    $otherShift = allowedShiftCfgShift();
    $group->allowedShifts()->attach($shift);

    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $shift->id]);

    $group->allowedShifts()->attach($otherShift);

    $component
        ->call('saveAllowedShifts')
        ->assertHasErrors(['allowed_shifts'])
        ->assertSet('isAllowedShiftFormOpen', true);
});

it('keeps a repeated save safe after the modal has already closed', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();

    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $shift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors()
        ->assertSet('isAllowedShiftFormOpen', false);

    $component
        ->call('saveAllowedShifts')
        ->assertHasErrors(['allowed_shifts']);

    expect(DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->where('work_shift_id', $shift->id)
        ->count())->toBe(1);
});

it('reauthorizes manual ordering actions after the modal is open', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $first = allowedShiftCfgShift();
    $second = allowedShiftCfgShift();
    $service = allowedShiftCfgService();
    $service->syncOrdered(
        $group->id,
        [$first->id, $second->id],
        [],
        $service->stateVersion($group->id),
    );
    $component = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm');
    $admin->update(['is_active' => false]);

    $component
        ->call('moveAllowedShiftDown', $first->id)
        ->assertForbidden();

    expect(allowedShiftCfgRows($group))->toBe([
        ['work_shift_id' => $first->id, 'sort_order' => 1],
        ['work_shift_id' => $second->id, 'sort_order' => 2],
    ]);
});

it('does not modify existing group schedules or attendance history when saving allowed shifts', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();
    $otherGroup = allowedShiftCfgGroup('regular');
    $otherShift = allowedShiftCfgShift();

    $schedule = AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $otherGroup->id,
        'work_shift_id' => $otherShift->id,
        'school_unit_id' => null,
        'created_by' => $admin->id,
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create();
    $scheduleSnapshot = DB::table('attendance_group_work_schedules')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all();
    $attendanceSnapshot = DB::table('employee_attendances')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all();

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->set('allowedShiftIds', [(string) $shift->id])
        ->call('saveAllowedShifts')
        ->assertHasNoErrors();

    expect(DB::table('attendance_group_work_schedules')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all())->toBe($scheduleSnapshot)
        ->and(DB::table('employee_attendances')->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all())->toBe($attendanceSnapshot);
});

it('renders the allowed shift panel with single line badges and a responsive modal', function () {
    $admin = allowedShiftCfgAdmin();
    $group = allowedShiftCfgGroup();
    $shift = allowedShiftCfgShift();
    $group->allowedShifts()->attach($shift);

    $html = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->html();

    expect($html)->toContain('data-testid="allowed-shift-panel"')
        ->and($html)->toContain('data-testid="manage-allowed-shifts-button"')
        ->and($html)->toContain('data-testid="allowed-shift-list"');

    preg_match('/data-testid="allowed-shift-panel".*?<\/section>/s', $html, $panelMatch);
    preg_match_all('/<span class="[^"]*rounded-full[^"]*"/', $panelMatch[0] ?? '', $badges);

    expect($badges[0])->not->toBeEmpty();

    foreach ($badges[0] as $badge) {
        expect($badge)->toContain('whitespace-nowrap');
    }

    $modalHtml = Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openAllowedShiftForm')
        ->html();

    expect($modalHtml)->toContain('data-testid="allowed-shift-modal"')
        ->and($modalHtml)->toContain('max-w-4xl')
        ->and($modalHtml)->toContain('sm:flex-row')
        ->and($modalHtml)->toContain('data-testid="allowed-shift-order-section"')
        ->and($modalHtml)->toContain('data-testid="allowed-shift-order-list"')
        ->and($modalHtml)->toContain('grid shrink-0 grid-cols-2')
        ->and($modalHtml)->toContain('shrink-0 whitespace-nowrap rounded-full')
        ->and($modalHtml)->toContain('whitespace-nowrap rounded-lg')
        ->and($modalHtml)->toContain('data-testid="save-allowed-shifts-button"')
        ->and($modalHtml)->toContain('data-testid="allowed-shift-checkbox-'.$shift->id.'"');
});
