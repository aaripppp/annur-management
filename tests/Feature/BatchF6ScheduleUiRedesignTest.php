<?php

use App\Enums\EmploymentType;
use App\Enums\ScheduleExceptionType;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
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

function f6Admin(): User
{
    return User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);
}

function f6Employee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ], $attributes));
}

it('keeps every primary Kepegawaian navigation item on one line without shrinking icons', function () {
    $response = $this->actingAs(f6Admin())->get(route('employee-schedules.index'));

    $response->assertOk();

    foreach (['Data Pegawai', 'Unit Sekolah', 'Jadwal Kerja', 'Pengaturan Jam Kerja', 'Kalender Bersama', 'Master Shift'] as $label) {
        $response->assertSee($label);
    }

    expect(substr_count($response->getContent(), 'whitespace-nowrap'))->toBeGreaterThanOrEqual(6)
        ->and(substr_count($response->getContent(), 'shrink-0 text-[20px]'))->toBeGreaterThanOrEqual(6);

    $response
        ->assertDontSee('Template Jadwal', false)
        ->assertDontSee('Terapkan Jadwal', false);
});

it('renders friendly unit labels while preserving unit option values in every schedule editor', function () {
    $admin = f6Admin();
    $employee = f6Employee();
    $unit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->assertSeeHtml('<option value="'.$unit->id.'">SD</option>')
        ->assertDontSee('SD — SD')
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->assertSeeHtml('value="'.$unit->id.'"')
        ->assertSee('SD')
        ->assertDontSee('SD — SD');
});

it('uses middle dots for compact employee metadata without empty separators', function () {
    $admin = f6Admin();
    $unit = SchoolUnit::factory()->create(['name' => 'SMA']);
    $employee = f6Employee([
        'name' => 'Arip',
        'employee_number' => 'TEST002',
        'employment_type' => EmploymentType::Teacher,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
        'is_primary' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('TEST002 · Guru · SMA')
        ->assertDontSee('TEST002 — Guru')
        ->assertDontSee('· ·');

    $employeeWithoutUnit = f6Employee([
        'name' => 'Tanpa Unit',
        'employee_number' => 'TEST003',
        'employment_type' => EmploymentType::Teacher,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employeeWithoutUnit->id)
        ->assertSee('TEST003 · Guru')
        ->assertDontSee('TEST003 · Guru ·');
});

it('shows only Kalender and Riwayat as primary tabs while retaining advanced schedule access', function () {
    $component = Livewire::actingAs(f6Admin())
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', f6Employee()->id)
        ->assertSeeHtml('data-testid="primary-schedule-tabs"')
        ->assertSee('Kalender')
        ->assertSee('Riwayat')
        ->assertSee('Pengaturan Lanjutan')
        ->assertSeeHtml('href="'.route('schedule-templates.index').'"')
        ->assertSeeHtml('href="'.route('bulk-schedule-assignments.index').'"');

    expect(substr_count($component->html(), 'data-testid="primary-schedule-tab"'))->toBe(2);

    $component
        ->call('setActiveSection', 'routine')
        ->assertSet('activeSection', 'routine')
        ->assertSee('Atur Jadwal Rutin');
});

it('renders a compact selectable employee list with clear selected state', function () {
    $admin = f6Admin();
    $selected = f6Employee(['name' => 'Ahmad Testing', 'employee_number' => 'TEST001']);
    f6Employee(['name' => 'Arip', 'employee_number' => 'TEST002']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->assertSee('Daftar Pegawai')
        ->assertSee('2 pegawai ditemukan')
        ->assertSee('Ahmad Testing')
        ->assertSee('Arip')
        ->call('selectEmployee', $selected->id)
        ->assertSeeHtml('aria-pressed="true"')
        ->assertSeeHtml('border-primary bg-primary-fixed')
        ->assertSeeHtml('data-testid="selected-employee-metadata"');

    expect(substr_count($component->html(), 'data-testid="employee-list-item"'))->toBe(2);
});

it('keeps employee search unit filtering and pagination functional', function () {
    $admin = f6Admin();
    $targetUnit = SchoolUnit::factory()->create(['name' => 'SMP']);
    $otherUnit = SchoolUnit::factory()->create(['name' => 'SMA']);
    $target = f6Employee(['name' => 'Target Jadwal', 'employee_number' => 'TARGET-01']);
    EmployeeUnit::factory()->create([
        'employee_id' => $target->id,
        'school_unit_id' => $targetUnit->id,
        'effective_from' => '2026-01-01',
    ]);
    foreach (Employee::factory()->count(11)->create(['joined_at' => '2025-01-01']) as $employee) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $otherUnit->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class);

    expect($component->viewData('employees')->total())->toBe(12)
        ->and($component->viewData('employees')->lastPage())->toBe(2);

    $component
        ->set('search', 'TARGET-01')
        ->assertSee('Target Jadwal')
        ->assertDontSee('11 pegawai ditemukan')
        ->set('search', '')
        ->set('unitFilter', (string) $targetUnit->id)
        ->assertSee('Target Jadwal');

    expect($component->viewData('employees')->total())->toBe(1);
});

it('keeps the calendar date detail and F5 actions usable after the redesign', function () {
    $admin = f6Admin();
    $employee = f6Employee();
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 6,
        'is_working_day' => false,
        'work_shift_id' => null,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('November 2026')
        ->call('selectCalendarDate', '2026-11-21')
        ->assertSet('selectedDate', '2026-11-21')
        ->assertSee('Tanggal terpilih')
        ->assertSee('Masuk Khusus')
        ->call('openExceptionEditor', ScheduleExceptionType::Additional->value)
        ->assertSet('isExceptionFormOpen', true)
        ->assertSeeHtml('data-testid="schedule-modal"');
});

it('keeps routine and special history together in the Riwayat tab', function () {
    $admin = f6Admin();
    $employee = f6Employee();
    $shift = WorkShift::factory()->create();
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 4,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
        'change_reason' => 'Pola kerja awal',
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-19',
        'exception_type' => ScheduleExceptionType::DayOff,
        'reason' => 'Libur keperluan keluarga',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'history')
        ->assertSee('Riwayat Perubahan')
        ->assertSee('Perubahan Jadwal Rutin')
        ->assertSee('Riwayat Jadwal Khusus')
        ->assertSee('Pola kerja awal')
        ->assertSee('Libur keperluan keluarga');
});

it('keeps Template and Terapkan Jadwal routes authorized and reachable', function () {
    $admin = f6Admin();

    $this->actingAs($admin)->get(route('schedule-templates.index'))->assertOk();
    $this->actingAs($admin)->get(route('bulk-schedule-assignments.index'))->assertOk();

    $employeeUser = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    Employee::factory()->create([
        'user_id' => $employeeUser->id,
        'joined_at' => '2025-01-01',
    ]);

    $this->actingAs($employeeUser)
        ->get(route('employee-schedules.index'))
        ->assertRedirect(route('employee.home'));
});

it('keeps employee list queries bounded with eager loaded unit metadata', function () {
    $admin = f6Admin();
    $unit = SchoolUnit::factory()->create();
    foreach (Employee::factory()->count(12)->create(['joined_at' => '2025-01-01']) as $employee) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class);
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(13);
});
