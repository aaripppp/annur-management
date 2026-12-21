<?php

use App\Enums\AttendanceScheduleMode;
use App\Livewire\AttendanceGroupCalendarManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g442Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function g442Group(): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'name' => 'Guru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g442Unit(string $code, string $name): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'code' => $code,
        'name' => $name,
        'is_active' => true,
    ]);
}

function g442Employee(): Employee
{
    return Employee::factory()->create(['joined_at' => '2025-01-01']);
}

function g442Assign(Employee $employee, AttendanceGroup $group, string $from, ?string $until = null): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);
}

function g442UnitAssignment(
    Employee $employee,
    SchoolUnit $unit,
    string $from,
    ?string $until,
    bool $isPrimary,
): EmployeeUnit {
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => $from,
        'effective_until' => $until,
        'is_primary' => $isPrimary,
    ]);
}

function g442Individual(Employee $employee, int $weekday, string $from = '2026-01-01'): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'effective_from' => $from,
    ]);
}

function g442Exception(Employee $employee, string $date): ScheduleException
{
    return ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => $date,
    ]);
}

/** @param list<string> $dates */
function g442Preview(AttendanceGroup $group, array $dates, ?SchoolUnit $unit, User $admin): array
{
    return app(AttendanceGroupDateRuleService::class)->preview(
        $group->id,
        $dates,
        'holiday',
        null,
        'Libur bersama.',
        $admin->id,
        $unit?->id,
    );
}

/** @return mixed */
function g442Component(User $admin)
{
    return Livewire::actingAs($admin)->test(AttendanceGroupCalendarManagement::class);
}

it('keeps global impact across every relevant group member', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $first = g442Employee();
    $second = g442Employee();

    g442Assign($first, $group, '2026-01-01');
    g442Assign($second, $group, '2026-11-21');
    g442UnitAssignment($first, $sd, '2026-01-01', null, true);
    g442UnitAssignment($second, $smp, '2026-01-01', null, true);

    $preview = g442Preview($group, ['2026-11-21'], null, g442Admin());

    expect($preview['school_unit_id'])->toBeNull()
        ->and($preview['member_count'])->toBe(2);
});

it('counts only the primary unit when previewing a unit scope', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $primarySmp = g442Employee();
    $primarySdWithSmpSecondary = g442Employee();
    $primarySdOnly = g442Employee();

    foreach ([$primarySmp, $primarySdWithSmpSecondary, $primarySdOnly] as $employee) {
        g442Assign($employee, $group, '2026-01-01');
    }

    g442UnitAssignment($primarySmp, $smp, '2026-01-01', null, true);
    g442UnitAssignment($primarySmp, $sd, '2026-01-01', null, false);
    g442UnitAssignment($primarySdWithSmpSecondary, $sd, '2026-01-01', null, true);
    g442UnitAssignment($primarySdWithSmpSecondary, $smp, '2026-01-01', null, false);
    g442UnitAssignment($primarySdOnly, $sd, '2026-01-01', null, true);

    $preview = g442Preview($group, ['2026-11-21'], $smp, g442Admin());

    expect($preview['member_count'])->toBe(1);
});

it('does not count a secondary SMP placement when the primary unit is SD', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', null, true);
    g442UnitAssignment($employee, $smp, '2026-01-01', null, false);

    $global = g442Preview($group, ['2026-11-21'], null, g442Admin());
    $scoped = g442Preview($group, ['2026-11-21'], $smp, g442Admin());

    expect($global['member_count'])->toBe(1)
        ->and($scoped['member_count'])->toBe(0);
});

it('excludes employees without any unit from a unit scope', function () {
    $group = g442Group();
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');

    $global = g442Preview($group, ['2026-11-21'], null, g442Admin());
    $scoped = g442Preview($group, ['2026-11-21'], $smp, g442Admin());

    expect($global['member_count'])->toBe(1)
        ->and($scoped['member_count'])->toBe(0);
});

it('uses the unit primary as of each selected date', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();
    $admin = g442Admin();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', '2026-11-21', true);
    g442UnitAssignment($employee, $smp, '2026-11-21', null, true);

    $before = g442Preview($group, ['2026-11-20'], $smp, $admin);
    $after = g442Preview($group, ['2026-11-21'], $smp, $admin);

    expect($before['member_count'])->toBe(0)
        ->and($after['member_count'])->toBe(1);
});

it('rejects an ambiguous unit primary with a controlled validation error', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', null, false);
    g442UnitAssignment($employee, $smp, '2026-01-01', null, false);

    expect(fn () => g442Preview($group, ['2026-11-21'], $smp, g442Admin()))
        ->toThrow(ValidationException::class);
});

it('keeps multi-date member_count unique across scoped dates', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', '2026-11-21', true);
    g442UnitAssignment($employee, $smp, '2026-11-21', null, true);

    $preview = g442Preview($group, ['2026-11-20', '2026-11-21'], $smp, g442Admin());

    expect($preview['member_count'])->toBe(1);
});

it('counts individual schedules only on scoped members and dates', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', '2026-11-21', true);
    g442UnitAssignment($employee, $smp, '2026-11-21', null, true);
    g442Individual($employee, 5);
    g442Individual($employee, 6);

    $preview = g442Preview($group, ['2026-11-20', '2026-11-21'], $smp, g442Admin());

    expect($preview['member_count'])->toBe(1)
        ->and($preview['individual_schedule_count'])->toBe(1);
});

it('counts exceptions only on scoped members and dates', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', '2026-11-21', true);
    g442UnitAssignment($employee, $smp, '2026-11-21', null, true);
    g442Exception($employee, '2026-11-20');
    g442Exception($employee, '2026-11-21');

    $preview = g442Preview($group, ['2026-11-20', '2026-11-21'], $smp, g442Admin());

    expect($preview['member_count'])->toBe(1)
        ->and($preview['exception_count'])->toBe(1);
});

it('does not mutate any table while previewing impact', function () {
    $group = g442Group();
    $smp = g442Unit('SMP', 'SMP');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $smp, '2026-01-01', null, true);
    g442Exception($employee, '2026-11-21');

    $before = [
        AttendanceGroupDateRule::query()->count(),
        EmployeeAttendanceGroupAssignment::query()->count(),
        EmployeeUnit::query()->count(),
        EmployeeWorkSchedule::query()->count(),
        ScheduleException::query()->count(),
    ];

    g442Preview($group, ['2026-11-21'], $smp, g442Admin());

    $after = [
        AttendanceGroupDateRule::query()->count(),
        EmployeeAttendanceGroupAssignment::query()->count(),
        EmployeeUnit::query()->count(),
        EmployeeWorkSchedule::query()->count(),
        ScheduleException::query()->count(),
    ];

    expect($after)->toBe($before);
});

it('keeps preview queries bounded as member count grows', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $admin = g442Admin();

    $seed = function (int $count) use ($group, $sd): void {
        for ($offset = 0; $offset < $count; $offset++) {
            $employee = g442Employee();
            g442Assign($employee, $group, '2026-01-01');
            g442UnitAssignment($employee, $sd, '2026-01-01', null, true);
        }
    };

    $capture = function () use ($group, $sd, $admin): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        g442Preview($group, ['2026-11-21'], $sd, $admin);
        $queries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        return $queries;
    };

    $seed(1);
    $single = $capture();
    $seed(4);
    $many = $capture();

    $countTable = function (array $queries, string $table): int {
        return collect($queries)
            ->filter(fn (string $sql): bool => str_contains(strtolower($sql), $table))
            ->count();
    };

    expect(count($many))->toBe(count($single))
        ->and($countTable($many, 'employee_units'))->toBe(1)
        ->and($countTable($many, 'employee_attendance_group_assignments'))->toBe(1)
        ->and($countTable($many, 'employee_work_schedules'))->toBe(1)
        ->and($countTable($many, 'schedule_exceptions'))->toBe(1);
});

it('shows a confirmation title that matches the selected action', function () {
    $group = g442Group();
    $shift = WorkShift::factory()->create([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur bersama.')
        ->call('preview')
        ->assertSee('Konfirmasi Libur Bersama');

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->set('workShiftId', (string) $shift->id)
        ->set('reason', 'Masuk bersama.')
        ->call('preview')
        ->assertSee('Konfirmasi Masuk Bersama');
});

it('shows the selected scope and the calculated employee count in the modal', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');
    g442UnitAssignment($employee, $sd, '2026-01-01', null, true);

    g442Component(g442Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan SD.')
        ->call('preview')
        ->assertSet('confirmationSummary.member_count', 1)
        ->assertSee('Berlaku untuk')
        ->assertSee('SD')
        ->assertSee('Jumlah Pegawai')
        ->assertSee('1 orang');
});

it('removes the technical cards from the confirmation modal', function () {
    g442Group();

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur bersama.')
        ->call('preview')
        ->assertDontSee('Anggota terdampak')
        ->assertDontSee('Jadwal individual tertimpa')
        ->assertDontSee('Jadwal khusus tetap menang');
});

it('shows the priority note with a close control', function () {
    g442Group();

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur bersama.')
        ->call('preview')
        ->assertSee('Jadwal khusus perorangan tetap berlaku jika ada.')
        ->assertSeeHtml('aria-label="Tutup konfirmasi"');
});

it('shows the polished confirmation sections with dynamic summary values', function () {
    $group = g442Group();
    $employee = g442Employee();

    g442Assign($employee, $group, '2026-01-01');

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur akhir bulan.')
        ->call('preview')
        ->assertSeeHtml('max-h-[calc(100vh-4rem)] w-full max-w-3xl overflow-y-auto')
        ->assertSeeHtml('grid grid-cols-1 overflow-hidden rounded-xl border border-outline-variant/70 bg-surface-container-low/60 sm:grid-cols-2')
        ->assertDontSeeHtml('lg:grid-cols-4')
        ->assertSee('Ringkasan Pengaturan')
        ->assertSee('Kelompok')
        ->assertSee('Guru')
        ->assertSee('Berlaku untuk')
        ->assertSee('Semua Unit')
        ->assertSee('Tanggal')
        ->assertSee('21 November 2026')
        ->assertSee('Jumlah Pegawai')
        ->assertSee('1 orang')
        ->assertSee('Alasan:')
        ->assertSee('Libur akhir bulan.')
        ->assertSee('Perubahan yang akan diterapkan')
        ->assertSee('Sebelum')
        ->assertSee('Sesudah');
});

it('shows shift details only for working actions and flags unchanged schedules honestly', function () {
    $group = g442Group();
    $admin = g442Admin();
    $shift = WorkShift::factory()->create([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);

    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'weekday' => 6,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
    ]);

    g442Component($admin)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur bersama.')
        ->call('preview')
        ->assertDontSee('Detail Shift');

    g442Component($admin)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->set('workShiftId', (string) $shift->id)
        ->set('reason', 'Masuk sesuai jadwal.')
        ->call('preview')
        ->assertSee('Detail Shift')
        ->assertSee('Nama shift')
        ->assertSee('Jam masuk')
        ->assertSee('Jam pulang')
        ->assertSee('Tidak ada perubahan jadwal');
});

it('marks an overnight shift with a besok hint in the confirmation modal', function () {
    g442Group();
    $shift = WorkShift::factory()->create([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '22:00:00',
        'end_time' => '07:00:00',
        'ends_next_day' => true,
    ]);

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->set('workShiftId', (string) $shift->id)
        ->set('reason', 'Masuk malam.')
        ->call('preview')
        ->assertSee('22:00')
        ->assertSee('07:00')
        ->assertSee('besok');
});

it('keeps shift name and clock times visible for a working action', function () {
    g442Group();
    $shift = WorkShift::factory()->create([
        'school_unit_id' => null,
        'code' => 'GR-01',
        'name' => 'Guru Reguler',
        'is_active' => true,
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->set('workShiftId', (string) $shift->id)
        ->set('reason', 'Masuk kegiatan sekolah.')
        ->call('preview')
        ->assertSee('Nama shift')
        ->assertSee('Jam masuk')
        ->assertSee('Jam pulang')
        ->assertSee('Guru Reguler')
        ->assertSee('07:00')
        ->assertSee('15:30');
});

it('keeps the reason and date details in the compact modal', function () {
    g442Group();

    g442Component(g442Admin())
        ->call('selectDate', '2026-11-21')
        ->call('selectDate', '2026-11-28')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur dua hari sekolah.')
        ->call('preview')
        ->assertSee('Alasan:')
        ->assertSee('Libur dua hari sekolah.')
        ->assertSee('2 tanggal')
        ->assertSee('21 November 2026')
        ->assertSee('28 November 2026');
});

it('still applies the rule through the redesigned confirmation', function () {
    $group = g442Group();
    $sd = g442Unit('SD', 'SD');

    g442Component(g442Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur khusus SD.')
        ->call('preview')
        ->assertSee('Konfirmasi Libur')
        ->call('confirm')
        ->assertSet('isConfirmationOpen', false);

    expect(AttendanceGroupDateRule::query()->firstOrFail()->school_unit_id)->toBe($sd->id);
});

it('keeps authorization enforced for the confirmation modal', function () {
    g442Group();
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);

    Livewire::actingAs($employee)
        ->test(AttendanceGroupCalendarManagement::class)
        ->assertForbidden();

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});
