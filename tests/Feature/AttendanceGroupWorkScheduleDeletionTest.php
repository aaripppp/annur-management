<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSource;
use App\Livewire\AttendanceGroupWorkScheduleManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupWorkScheduleService;
use App\Services\EmployeeScheduleResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-02 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function futureScheduleDeletionAdmin(string $role = User::ROLE_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function futureScheduleDeletionGroup(array $attributes = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $attributes));
}

function futureScheduleDeletionShift(string $start = '07:00:00', string $end = '15:00:00'): WorkShift
{
    return WorkShift::factory()->create([
        'school_unit_id' => null,
        'start_time' => $start,
        'end_time' => $end,
        'ends_next_day' => false,
        'is_active' => true,
    ]);
}

/** @return list<array{weekday:int,is_working_day:bool,work_shift_id:?int,late_tolerance_minutes:int}> */
function futureScheduleDeletionDays(WorkShift $shift): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 6,
        'work_shift_id' => $weekday <= 6 ? $shift->id : null,
        'late_tolerance_minutes' => $weekday <= 6 ? 10 : 0,
    ])->all();
}

/** @return Collection<int, AttendanceGroupWorkSchedule> */
function futureScheduleDeletionSave(
    AttendanceGroup $group,
    WorkShift $shift,
    string $date,
    User $admin,
    ?int $schoolUnitId = null,
    string $reason = 'Perubahan aturan jam kerja.',
): Collection {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $days = futureScheduleDeletionDays($shift);
    $preview = $service->preview($group->id, $days, $date, $reason, $admin->id, $schoolUnitId);

    return $service->saveRevision(
        $group->id,
        $days,
        $date,
        $reason,
        $admin->id,
        $preview['state_version'],
        $schoolUnitId,
    );
}

/**
 * @return array{
 *     admin:User,
 *     group:AttendanceGroup,
 *     active:Collection<int, AttendanceGroupWorkSchedule>,
 *     future:Collection<int, AttendanceGroupWorkSchedule>,
 *     later:Collection<int, AttendanceGroupWorkSchedule>,
 *     active_shift:WorkShift,
 *     future_shift:WorkShift,
 *     later_shift:WorkShift
 * }
 */
function futureScheduleDeletionChain(bool $withLater = true): array
{
    Date::setTestNow('2026-11-01 08:00:00');
    $admin = futureScheduleDeletionAdmin();
    $group = futureScheduleDeletionGroup();
    $activeShift = futureScheduleDeletionShift('07:00:00', '15:00:00');
    $futureShift = futureScheduleDeletionShift('08:00:00', '16:00:00');
    $laterShift = futureScheduleDeletionShift('09:00:00', '17:00:00');
    $active = futureScheduleDeletionSave($group, $activeShift, '2026-11-01', $admin, reason: 'Aturan aktif.');
    $future = futureScheduleDeletionSave($group, $futureShift, '2026-12-05', $admin, reason: 'Aturan masa depan.');
    $later = $withLater
        ? futureScheduleDeletionSave($group, $laterShift, '2026-12-10', $admin, reason: 'Aturan masa depan berikutnya.')
        : collect();
    Date::setTestNow('2026-12-02 08:00:00');

    return [
        'admin' => $admin,
        'group' => $group,
        'active' => $active,
        'future' => $future,
        'later' => $later,
        'active_shift' => $activeShift,
        'future_shift' => $futureShift,
        'later_shift' => $laterShift,
    ];
}

it('hard deletes a future revision and restores the predecessor interval without a gap', function () {
    $chain = futureScheduleDeletionChain();
    $futureRevisionKey = $chain['future']->first()->revision_key;
    $laterRevisionKey = $chain['later']->first()->revision_key;

    app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $chain['group']->id,
        $futureRevisionKey,
        $chain['admin']->id,
    );

    $activeRows = AttendanceGroupWorkSchedule::query()
        ->where('revision_key', $chain['active']->first()->revision_key)
        ->get();
    $laterRows = AttendanceGroupWorkSchedule::query()->where('revision_key', $laterRevisionKey)->get();

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $futureRevisionKey)->count())->toBe(0)
        ->and(AttendanceGroupWorkSchedule::query()->whereNotNull('cancelled_at')->count())->toBe(0)
        ->and($activeRows)->toHaveCount(7)
        ->and($activeRows->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->effective_until?->toDateString() === '2026-12-10'))->toBeTrue()
        ->and($laterRows)->toHaveCount(7)
        ->and($laterRows->every(fn (AttendanceGroupWorkSchedule $row): bool => $row->effective_from->toDateString() === '2026-12-10'))->toBeTrue()
        ->and(app(AttendanceGroupWorkScheduleService::class)->effectiveRevision($chain['group']->id, '2026-12-09')->first()->work_shift_id)->toBe($chain['active_shift']->id)
        ->and(app(AttendanceGroupWorkScheduleService::class)->effectiveRevision($chain['group']->id, '2026-12-10')->first()->work_shift_id)->toBe($chain['later_shift']->id);
});

it('restores an open ended active revision when deleting the latest future revision', function () {
    $chain = futureScheduleDeletionChain(false);

    app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $chain['group']->id,
        $chain['future']->first()->revision_key,
        $chain['admin']->id,
    );

    expect(AttendanceGroupWorkSchedule::query()
        ->where('revision_key', $chain['active']->first()->revision_key)
        ->whereNull('effective_until')
        ->count())->toBe(7)
        ->and(app(AttendanceGroupWorkScheduleService::class)->effectiveRevision($chain['group']->id, '2027-01-01')->first()->work_shift_id)->toBe($chain['active_shift']->id);
});

it('deletes only the selected unit revision and leaves the default scope unchanged', function () {
    Date::setTestNow('2026-11-01 08:00:00');
    $admin = futureScheduleDeletionAdmin();
    $group = futureScheduleDeletionGroup();
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    $globalShift = futureScheduleDeletionShift('07:00:00', '15:00:00');
    $unitShift = WorkShift::factory()->forUnit($unit)->create([
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => true,
    ]);
    $unitFutureShift = WorkShift::factory()->forUnit($unit)->create([
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'is_active' => true,
    ]);
    $global = futureScheduleDeletionSave($group, $globalShift, '2026-11-01', $admin);
    $unitActive = futureScheduleDeletionSave($group, $unitShift, '2026-11-01', $admin, $unit->id);
    $unitFuture = futureScheduleDeletionSave($group, $unitFutureShift, '2026-12-05', $admin, $unit->id);
    Date::setTestNow('2026-12-02 08:00:00');

    app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $group->id,
        $unitFuture->first()->revision_key,
        $admin->id,
    );

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $unitFuture->first()->revision_key)->count())->toBe(0)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $global->first()->revision_key)->count())->toBe(7)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $unitActive->first()->revision_key)->whereNull('effective_until')->count())->toBe(7)
        ->and(app(AttendanceGroupWorkScheduleService::class)->effectiveRevision($group->id, '2026-12-06')->first()->work_shift_id)->toBe($globalShift->id)
        ->and(app(AttendanceGroupWorkScheduleService::class)->effectiveRevision($group->id, '2026-12-06', $unit->id)->first()->work_shift_id)->toBe($unitShift->id);
});

it('makes the resolver use the remaining revision after deletion', function () {
    $chain = futureScheduleDeletionChain();
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01', 'is_active' => true]);
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $chain['group']->id,
        'effective_from' => '2026-11-01',
        'effective_until' => null,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-11-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $chain['group']->id,
        $chain['future']->first()->revision_key,
        $chain['admin']->id,
    );

    $beforeLaterRevision = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-12-07');
    $onLaterRevision = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-12-10');

    expect($beforeLaterRevision['group_revision_key'])->toBe($chain['active']->first()->revision_key)
        ->and($beforeLaterRevision['work_shift_id'])->toBe($chain['active_shift']->id)
        ->and($onLaterRevision['group_revision_key'])->toBe($chain['later']->first()->revision_key)
        ->and($onLaterRevision['work_shift_id'])->toBe($chain['later_shift']->id);
});

it('rejects active and historical revisions', function (string $target) {
    Date::setTestNow('2026-11-01 08:00:00');
    $admin = futureScheduleDeletionAdmin();
    $group = futureScheduleDeletionGroup();
    $historical = futureScheduleDeletionSave($group, futureScheduleDeletionShift(), '2026-11-01', $admin);
    $active = futureScheduleDeletionSave($group, futureScheduleDeletionShift('08:00:00', '16:00:00'), '2026-12-01', $admin);
    Date::setTestNow('2026-12-02 08:00:00');
    $revision = $target === 'active' ? $active : $historical;

    expect(fn () => app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $group->id,
        $revision->first()->revision_key,
        $admin->id,
    ))->toThrow(ValidationException::class)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $revision->first()->revision_key)->count())->toBe(7);
})->with(['active', 'historical']);

it('rejects an unauthorized actor at the deletion service boundary', function () {
    $chain = futureScheduleDeletionChain(false);
    $employeeUser = futureScheduleDeletionAdmin(User::ROLE_EMPLOYEE);

    expect(fn () => app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $chain['group']->id,
        $chain['future']->first()->revision_key,
        $employeeUser->id,
    ))->toThrow(ValidationException::class)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $chain['future']->first()->revision_key)->count())->toBe(7);
});

it('blocks deletion when the future revision has already produced an attendance session', function () {
    Date::setTestNow('2026-11-01 08:00:00');
    $admin = futureScheduleDeletionAdmin();
    $group = futureScheduleDeletionGroup();
    futureScheduleDeletionSave($group, futureScheduleDeletionShift(), '2026-11-01', $admin);
    $future = futureScheduleDeletionSave($group, futureScheduleDeletionShift('01:00:00', '09:00:00'), '2026-12-03', $admin);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01', 'is_active' => true]);
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-11-01',
        'effective_until' => null,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-11-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    Date::setTestNow('2026-12-02 23:30:00');
    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-12-03');
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-03',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-03'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $resolved['work_shift_id'],
        'school_unit_id' => $resolved['school_unit_id'],
        'scheduled_start_at' => $resolved['scheduled_start_at'],
        'scheduled_end_at' => $resolved['scheduled_end_at'],
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-02 23:30:00',
    ]);

    expect(fn () => app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $group->id,
        $future->first()->revision_key,
        $admin->id,
    ))->toThrow(ValidationException::class)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $future->first()->revision_key)->count())->toBe(7);
});

it('requires UI confirmation and only renders delete actions for future revisions', function () {
    $chain = futureScheduleDeletionChain();
    $futureKey = $chain['future']->first()->revision_key;
    $activeKey = $chain['active']->first()->revision_key;

    $component = Livewire::actingAs($chain['admin'])
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $chain['group']->id)
        ->assertSeeHtml('data-testid="delete-future-schedule-'.$futureKey.'"')
        ->assertDontSeeHtml('data-testid="delete-future-schedule-'.$activeKey.'"')
        ->call('openDeleteConfirmation', $futureKey)
        ->assertSet('isDeleteConfirmationOpen', true)
        ->assertSee('Hapus permanen aturan jam kerja ini? Jadwal yang belum berlaku akan dihapus dan tidak dapat dikembalikan.')
        ->assertSee('Batal')
        ->assertSee('Hapus Permanen');

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $futureKey)->count())->toBe(7);

    $component->call('cancelDeleteConfirmation')->assertSet('isDeleteConfirmationOpen', false);

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $futureKey)->count())->toBe(7);
});

it('revalidates deletion eligibility during confirmation and refreshes history after success', function () {
    $chain = futureScheduleDeletionChain(false);
    $futureKey = $chain['future']->first()->revision_key;
    $component = Livewire::actingAs($chain['admin'])
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $chain['group']->id)
        ->call('openDeleteConfirmation', $futureKey);

    Date::setTestNow('2026-12-05 00:00:00');
    $component
        ->call('confirmPermanentDeletion')
        ->assertHasErrors('deletion');

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $futureKey)->count())->toBe(7);

    Date::setTestNow('2026-12-02 08:00:00');
    $component
        ->call('confirmPermanentDeletion')
        ->assertHasNoErrors()
        ->assertSet('isDeleteConfirmationOpen', false)
        ->assertDontSeeHtml('data-testid="history-'.$futureKey.'"')
        ->assertDispatched('annur-toast', message: 'Aturan jam kerja masa depan berhasil dihapus permanen.', type: 'success');

    expect(AttendanceGroupWorkSchedule::query()->where('revision_key', $futureKey)->count())->toBe(0);
});

it('handles a repeated service deletion safely', function () {
    $chain = futureScheduleDeletionChain(false);
    $revisionKey = $chain['future']->first()->revision_key;
    $service = app(AttendanceGroupWorkScheduleService::class);
    $service->deleteFutureRevision($chain['group']->id, $revisionKey, $chain['admin']->id);

    expect(fn () => $service->deleteFutureRevision($chain['group']->id, $revisionKey, $chain['admin']->id))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupWorkSchedule::query()->where('revision_key', $revisionKey)->count())->toBe(0);
});

it('does not affect shift mode groups or their work shifts', function () {
    $chain = futureScheduleDeletionChain(false);
    $shiftGroup = futureScheduleDeletionGroup(['schedule_mode' => AttendanceScheduleMode::Shift]);
    $satpamShift = WorkShift::factory()->overnight()->create([
        'school_unit_id' => null,
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
        'is_active' => true,
    ]);
    $shiftGroupId = $shiftGroup->id;
    $satpamShiftId = $satpamShift->id;

    app(AttendanceGroupWorkScheduleService::class)->deleteFutureRevision(
        $chain['group']->id,
        $chain['future']->first()->revision_key,
        $chain['admin']->id,
    );

    expect(AttendanceGroup::query()->whereKey($shiftGroupId)->where('schedule_mode', AttendanceScheduleMode::Shift->value)->exists())->toBeTrue()
        ->and(WorkShift::query()->whereKey($satpamShiftId)->exists())->toBeTrue();
});
