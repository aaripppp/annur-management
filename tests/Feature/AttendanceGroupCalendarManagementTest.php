<?php

use App\Enums\AttendanceScheduleMode;
use App\Livewire\AttendanceGroupCalendarManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f4CalendarAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function f4CalendarGroup(string $name = 'Guru'): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'name' => $name,
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

it('filters the calendar by selected group', function () {
    $first = f4CalendarGroup('Guru');
    $second = f4CalendarGroup('TU');

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->assertSet('selectedGroupId', $first->id)
        ->call('selectGroup', $second->id)
        ->assertSet('selectedGroupId', $second->id)
        ->assertSee('TU');
});

it('excludes Satpam non attendance and inactive groups from selection', function () {
    f4CalendarGroup('Guru');
    AttendanceGroup::factory()->create(['name' => 'Satpam', 'schedule_mode' => AttendanceScheduleMode::Shift, 'is_attendance_required' => true, 'is_active' => true]);
    AttendanceGroup::factory()->create(['name' => 'Tidak Absensi', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => false, 'is_active' => true]);
    AttendanceGroup::factory()->create(['name' => 'Nonaktif', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => true, 'is_active' => false]);

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->assertSee('Guru')
        ->assertDontSee('Satpam')
        ->assertDontSee('Tidak Absensi')
        ->assertDontSee('Nonaktif');
});

it('navigates months and resets selected dates', function () {
    f4CalendarGroup();

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->assertSet('selectedDates', ['2026-11-21'])
        ->call('nextMonth')
        ->assertSet('calendarMonth', '2026-12')
        ->assertSet('selectedDates', [])
        ->assertSee('Desember 2026');
});

it('supports multi select and resets it when the group changes', function () {
    f4CalendarGroup('Guru');
    $second = f4CalendarGroup('Direktorat');

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('selectDate', '2026-11-28')
        ->assertSet('selectedDates', ['2026-11-21', '2026-11-28'])
        ->call('selectGroup', $second->id)
        ->assertSet('selectedDates', []);
});

it('uses the work schedule high contrast selected date styling', function () {
    $group = f4CalendarGroup('Guru');
    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
    ]);

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->assertSeeHtml('border-primary bg-white text-on-surface ring-2 ring-primary/20 shadow-sm')
        ->assertSeeHtml('bg-primary text-white shadow-sm')
        ->assertSeeHtml('bg-primary-fixed px-2.5 py-1 text-on-primary-fixed')
        ->assertSeeHtml('bg-surface-container-high text-on-surface-variant')
        ->assertSeeHtml('bg-secondary-container px-2 py-0.5 text-[10px] font-bold text-on-secondary-container')
        ->assertSee('Aturan Bersama')
        ->assertDontSeeHtml('bg-primary-container ring-1 ring-primary');
});

it('opens an action modal and requires a reason', function () {
    f4CalendarGroup();

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->assertSet('isActionModalOpen', true)
        ->assertSee('Atur Libur Bersama')
        ->call('preview')
        ->assertHasErrors(['reason']);
});

it('shows bounded impact preview for members schedules and exceptions', function () {
    $group = f4CalendarGroup();
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeAttendanceGroupAssignment::factory()->create(['employee_id' => $employee->id, 'attendance_group_id' => $group->id, 'effective_from' => '2026-01-01']);
    EmployeeWorkSchedule::factory()->create(['employee_id' => $employee->id, 'weekday' => 6, 'effective_from' => '2026-01-01']);
    ScheduleException::factory()->create(['employee_id' => $employee->id, 'work_date' => '2026-11-21']);

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan yayasan.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.member_count', 1)
        ->assertSet('confirmationSummary.individual_schedule_count', 1)
        ->assertSet('confirmationSummary.exception_count', 1)
        ->assertSee('Jadwal khusus perorangan tetap berlaku jika ada.')
        ->assertDontSee('Jadwal individual tertimpa')
        ->assertDontSee('Jadwal khusus tetap menang');
});

it('cancels confirmation without mutating rules', function () {
    $group = f4CalendarGroup();

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan yayasan.')
        ->call('preview')
        ->call('cancelConfirmation')
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('isActionModalOpen', true);

    expect(AttendanceGroupDateRule::query()->where('attendance_group_id', $group->id)->count())->toBe(0);
});

it('confirms a mutation resets selection and dispatches the Annur toast', function () {
    $group = f4CalendarGroup();

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan yayasan.')
        ->call('preview')
        ->call('confirm')
        ->assertSet('selectedDates', [])
        ->assertSet('isActionModalOpen', false)
        ->assertDispatched('annur-toast', message: 'Tanggal bersama berhasil diliburkan.', type: 'success');

    expect(AttendanceGroupDateRule::query()->where('attendance_group_id', $group->id)->active()->count())->toBe(1);
});

it('prefills an actual shift for working actions only when weekly defaults agree', function () {
    $group = f4CalendarGroup();
    $shift = WorkShift::factory()->create(['school_unit_id' => null]);
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 6,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->assertSet('workShiftId', (string) $shift->id)
        ->set('reason', 'Masuk kegiatan khusus.')
        ->call('preview')
        ->assertSet('confirmationSummary.shift_id', $shift->id)
        ->assertSee($shift->name);
});

it('keeps historic dates read only', function () {
    f4CalendarGroup();

    Livewire::actingAs(f4CalendarAdmin())
        ->test(AttendanceGroupCalendarManagement::class)
        ->call('selectDate', '2026-11-19')
        ->assertSet('selectedDates', []);
});

it('blocks employee accounts from the component and route', function () {
    f4CalendarGroup();
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);

    Livewire::actingAs($employee)->test(AttendanceGroupCalendarManagement::class)->assertForbidden();
});

it('keeps monthly calendar query count bounded as groups grow', function () {
    $admin = f4CalendarAdmin();
    f4CalendarGroup('Guru Utama');

    $queryCount = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($admin)->test(AttendanceGroupCalendarManagement::class)->html();
        $count = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))->count();
        DB::disableQueryLog();

        return $count;
    };

    $oneGroupQueries = $queryCount();
    AttendanceGroup::factory()->count(10)->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);

    expect($oneGroupQueries)->toBe($queryCount())
        ->and($oneGroupQueries)->toBeLessThanOrEqual(9);
});
