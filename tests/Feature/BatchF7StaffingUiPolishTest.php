<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\AttendanceGroupCalendarManagement;
use App\Livewire\AttendanceGroupWorkScheduleManagement;
use App\Livewire\EmployeeManagement;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Livewire\SchoolUnitManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f7Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

it('opens and cancels the Annur unit status modal without mutating the unit', function () {
    $unit = SchoolUnit::factory()->create(['name' => 'SMP', 'is_active' => true]);

    Livewire::actingAs(f7Admin())
        ->test(SchoolUnitManagement::class)
        ->call('requestToggleActive', $unit->id)
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSeeHtml('data-testid="school-unit-status-modal"')
        ->assertSee('Unit ini tidak akan tersedia untuk penempatan baru.')
        ->call('cancelStatusConfirmation')
        ->assertSet('isStatusConfirmationOpen', false);

    expect($unit->refresh()->is_active)->toBeTrue();
});

it('uses one friendly school unit label while keeping filter values unchanged', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'DAYCARE', 'name' => 'Daycare']);

    expect($unit->displayLabel())->toBe('Daycare');

    Livewire::actingAs(f7Admin())
        ->test(EmployeeManagement::class)
        ->assertSeeHtml('<option value="'.$unit->id.'">Daycare</option>')
        ->assertDontSee('DAYCARE — Daycare');
});

it('keeps employee type attendance group and optional position visually distinct', function () {
    $group = AttendanceGroup::factory()->create(['name' => 'Guru']);

    Livewire::actingAs(f7Admin())
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->assertSee('Jenis Pegawai')
        ->assertSee('Kategori operasional Guru atau Karyawan.')
        ->assertSee('Kelompok Absensi')
        ->assertSee('terpisah dari Jenis Pegawai')
        ->assertSee('Jabatan')
        ->assertSee('(opsional)')
        ->set('employeeNumber', 'F7-001')
        ->set('name', 'Pegawai F7')
        ->set('employmentType', EmploymentType::Teacher->value)
        ->set('position', '')
        ->set('joinedAt', '2026-01-01')
        ->set('attendanceGroupId', (string) $group->id)
        ->set('attendanceGroupEffectiveFrom', '2026-11-20')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect(Employee::query()->where('employee_number', 'F7-001')->value('position'))->toBeNull();
});

it('renders compact workday cards with a distinct Saturday and revision history', function () {
    $admin = f7Admin();
    $group = AttendanceGroup::factory()->create([
        'name' => 'Guru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    $weekdayShift = WorkShift::factory()->create(['name' => 'Reguler', 'start_time' => '07:00', 'end_time' => '15:00']);
    $saturdayShift = WorkShift::factory()->create(['name' => 'Sabtu', 'start_time' => '07:00', 'end_time' => '12:00']);
    $revisionKey = (string) Str::uuid();

    foreach (range(1, 7) as $weekday) {
        AttendanceGroupWorkSchedule::factory()->create([
            'attendance_group_id' => $group->id,
            'weekday' => $weekday,
            'is_working_day' => $weekday !== 7,
            'work_shift_id' => $weekday === 7 ? null : ($weekday === 6 ? $saturdayShift->id : $weekdayShift->id),
            'effective_from' => '2026-01-01',
            'revision_key' => $revisionKey,
            'change_reason' => 'Jadwal aktif F7',
            'created_by' => $admin->id,
        ]);
    }

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->assertSee('Aturan Jam Kerja')
        ->assertSeeHtml('data-testid="rule-card-global"')
        ->assertSee('07:00–12:00')
        ->assertSee('Riwayat Perubahan')
        ->assertSee('Jadwal aktif F7')
        ->assertDontSee('Detail Jadwal')
        ->call('openDetail', null)
        ->assertSeeHtml('data-testid="schedule-detail-modal"')
        ->assertSeeHtml('data-testid="modal-detail-day-6"')
        ->assertSee('07:00–12:00');
});

it('uses matching semantic calendar cells legends and a compact employee date detail', function () {
    $admin = f7Admin();
    AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupCalendarManagement::class)
        ->assertSee('Masuk')
        ->assertSee('Libur')
        ->assertSee('Aturan Bersama')
        ->assertSeeHtml('min-h-28 rounded-xl border');

    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('Masuk')
        ->assertSee('Libur')
        ->assertSee('Jadwal Kelompok')
        ->assertSeeHtml('min-h-28 rounded-xl border')
        ->assertSeeHtml('data-testid="compact-date-detail"')
        ->assertDontSee('Global');
});

it('retains advanced routes and nowrap staffing navigation', function () {
    $response = $this->actingAs(f7Admin())->get(route('employee-schedules.index'));

    $response
        ->assertOk()
        ->assertDontSee('Template Jadwal', false)
        ->assertDontSee('Terapkan Jadwal', false)
        ->assertSee('whitespace-nowrap', false);

    $this->actingAs(f7Admin())->get(route('schedule-templates.index'))->assertOk();
    $this->actingAs(f7Admin())->get(route('bulk-schedule-assignments.index'))->assertOk();
});
