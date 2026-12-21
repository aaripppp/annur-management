<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\SchoolLevel;
use App\Livewire\DailyAttendanceMonitoring;
use App\Models\AttendanceGroup;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'attendance.check_out_deadline_minutes' => 120,
    ]);
    CarbonImmutable::setTestNow('2026-12-02 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function gps3bUiActor(string $role = User::ROLE_SUPER_ADMIN, ?SchoolLevel $level = null): User
{
    $user = User::factory()->create([
        'role' => $role,
        'school_level' => $level,
        'is_active' => true,
    ]);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
            'is_active' => true,
        ]);
    }

    return $user;
}

function gps3bUiUnit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'code' => $code,
        'name' => 'Unit '.$code,
        'is_active' => true,
    ]);
}

function gps3bUiEmployee(SchoolUnit $unit, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $overrides));
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    return $employee;
}

function gps3bUiSchedule(Employee $employee, SchoolUnit $unit, string $date = '2026-12-02', array $shiftOverrides = []): WorkShift
{
    $shift = WorkShift::factory()->forUnit($unit)->create(array_merge([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ], $shiftOverrides));
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse($date)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    return $shift;
}

function gps3bUiAttendance(Employee $employee, WorkShift $shift, SchoolUnit $unit, array $overrides = []): EmployeeAttendance
{
    $start = CarbonImmutable::parse('2026-12-02 '.$shift->start_time, 'Asia/Jakarta');
    $end = CarbonImmutable::parse('2026-12-02 '.$shift->end_time, 'Asia/Jakarta');

    if ($shift->ends_next_day) {
        $end = $end->addDay();
    }

    return EmployeeAttendance::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-02',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-02'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => $start,
        'scheduled_end_at' => $end,
        'late_tolerance_minutes' => 10,
        'check_in_at' => $start,
    ], $overrides));
}

function gps3bUiSessionCorrection(
    EmployeeAttendance $attendance,
    AdministrativeAttendanceStatus $status,
    User $editor,
    string $reason = 'Dikonfirmasi admin monitoring.',
): EmployeeAttendanceSessionCorrection {
    return EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => $attendance->attendance_source,
        'work_shift_id' => $attendance->work_shift_id,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => $reason,
        'school_unit_id' => $attendance->school_unit_id,
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
        'updated_by' => $editor->id,
    ]);
}

function gps3bUiDailyDecision(
    Employee $employee,
    AdministrativeAttendanceStatus $status,
    User $editor,
): EmployeeAttendanceDailyDecision {
    return EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-02',
        'administrative_status' => $status,
        'reason' => 'Keputusan harian monitoring.',
        'updated_by' => $editor->id,
    ]);
}

it('allows authorized administrators to open the monitoring page with private headers', function (string $role) {
    $response = $this->actingAs(gps3bUiActor($role))
        ->get(route('daily-attendance-monitoring.index'))
        ->assertOk()
        ->assertSee('Monitoring Absensi');

    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('denies guests and employees from the administration page', function () {
    $this->get(route('daily-attendance-monitoring.index'))->assertRedirect(route('login'));

    $employeeUser = gps3bUiActor(User::ROLE_EMPLOYEE);
    $this->actingAs($employeeUser)
        ->get(route('daily-attendance-monitoring.index'))
        ->assertRedirect(route('employee.home'));
});

it('renders a compact monitoring header without the digital clock and keeps manual refresh', function () {
    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"')
        ->assertSeeHtml('data-testid="monitoring-refresh"')
        ->assertSeeHtml('wire:click="refreshData"')
        ->assertSeeHtml('wire:loading.attr="disabled"')
        ->assertSeeHtml('wire:loading.remove')
        ->assertSeeHtml('animate-spin')
        ->assertDontSeeHtml('data-testid="monitoring-clock"')
        ->assertDontSeeHtml('x-data="monitoringClock()"')
        ->assertDontSee('Waktu sekarang')
        ->assertDontSee('Asia/Jakarta')
        ->assertDontSee('WIB');
});

it('keeps the compact header stable when the monitoring date changes', function () {
    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-11-25')
        ->assertSet('monitoringDate', '2026-11-25')
        ->assertDontSeeHtml('data-testid="monitoring-clock"')
        ->assertDontSee('Waktu sekarang')
        ->assertSee('25 Nov 2026')
        ->assertSeeHtml('data-testid="monitoring-refresh"');
});

it('refreshes monitoring data manually without resetting filters or search', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Refresh']);
    $shift = gps3bUiSchedule($employee, $unit);
    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-12-02')
        ->set('unitFilter', (string) $unit->id)
        ->set('search', 'Refresh')
        ->assertSee('Refresh Data')
        ->assertSeeHtml('wire:click="refreshData"');

    gps3bUiAttendance($employee, $shift, $unit, ['check_in_at' => '2026-12-02 07:00:00']);

    $component->call('openDetail', $employee->id)
        ->assertSet('isDetailOpen', true)
        ->call('refreshData')
        ->assertSet('monitoringDate', '2026-12-02')
        ->assertSet('unitFilter', (string) $unit->id)
        ->assertSet('search', 'Refresh')
        ->assertSet('attendanceTab', 'checked_in')
        ->assertSet('isDetailOpen', true)
        ->assertSee($employee->name)
        ->assertSee('Menunggu Pulang');
});

it('preserves pagination during manual refresh', function () {
    $unit = gps3bUiUnit('SD');

    foreach (range(1, 26) as $index) {
        gps3bUiEmployee($unit, [
            'name' => 'Pegawai Refresh '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
    }

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->call('gotoPage', 2)
        ->assertSet('paginators.page', 2)
        ->call('refreshData')
        ->assertSet('paginators.page', 2)
        ->assertSee('Pegawai Refresh 26');
});

it('does not poll monitoring data automatically', function () {
    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertDontSeeHtml('wire:poll');
});

it('shows check in location and distance in the table with safe null fallbacks', function () {
    $unit = gps3bUiUnit('SD');
    $location = AttendanceLocation::factory()->create(['name' => 'SIT Annur SMP']);
    $withDistance = gps3bUiEmployee($unit, ['name' => 'Pegawai Dengan Jarak']);
    $withoutDistance = gps3bUiEmployee($unit, ['name' => 'Pegawai Tanpa Jarak']);
    $withoutLocation = gps3bUiEmployee($unit, ['name' => 'Pegawai Tanpa Lokasi']);
    $notCheckedIn = gps3bUiEmployee($unit, ['name' => 'Pegawai Belum Check-in']);

    $withDistanceAttendance = gps3bUiAttendance($withDistance, gps3bUiSchedule($withDistance, $unit), $unit, [
        'check_in_location_id' => $location->id,
        'check_in_distance_meters' => 18,
    ]);
    $withoutDistanceAttendance = gps3bUiAttendance($withoutDistance, gps3bUiSchedule($withoutDistance, $unit), $unit, [
        'check_in_location_id' => $location->id,
        'check_in_distance_meters' => null,
    ]);
    $withoutLocationAttendance = gps3bUiAttendance($withoutLocation, gps3bUiSchedule($withoutLocation, $unit), $unit, [
        'check_in_location_id' => null,
        'check_in_distance_meters' => null,
    ]);
    gps3bUiSchedule($notCheckedIn, $unit);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee('Lokasi Absen')
        ->assertSeeHtml('data-testid="table-session-location-'.$withDistanceAttendance->id.'"')
        ->assertSee('SIT Annur SMP')
        ->assertSee('Jarak 18 m')
        ->assertSeeHtml('data-testid="table-session-distance-'.$withDistanceAttendance->id.'"')
        ->assertDontSeeHtml('data-testid="table-session-distance-'.$withoutDistanceAttendance->id.'"')
        ->assertDontSeeHtml('data-testid="table-session-distance-'.$withoutLocationAttendance->id.'"')
        ->assertSee('Lokasi tidak tersedia')
        ->assertDontSee('Jarak 0 m')
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee($notCheckedIn->name)
        ->assertSeeHtml('data-testid="table-location-empty-'.$notCheckedIn->id.'"');
});

it('keeps the nine-column empty state aligned with the location header', function () {
    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee('Lokasi Absen')
        ->assertSeeHtml('colspan="9"')
        ->assertSeeHtml('min-w-[1440px]');
});

it('defaults to checked in and shows summary backed tab counts with contextual empty states', function () {
    $unit = gps3bUiUnit('SD');
    $checkedIn = gps3bUiEmployee($unit, ['name' => 'Pegawai Sudah Absen']);
    $notCheckedIn = gps3bUiEmployee($unit, ['name' => 'Pegawai Belum Absen']);
    $shift = gps3bUiSchedule($checkedIn, $unit);
    gps3bUiSchedule($notCheckedIn, $unit);
    gps3bUiAttendance($checkedIn, $shift, $unit);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSet('attendanceTab', 'checked_in')
        ->assertSeeHtml('data-testid="monitoring-tab-checked_in"')
        ->assertSeeHtml('data-testid="monitoring-tab-count-checked_in" data-count="1"')
        ->assertSeeHtml('data-testid="monitoring-tab-count-not_checked_in" data-count="1"')
        ->assertSee($checkedIn->name)
        ->assertDontSee($notCheckedIn->name)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee($notCheckedIn->name)
        ->assertDontSee($checkedIn->name)
        ->set('search', 'tidak ditemukan')
        ->assertSee('Tidak ada pegawai yang sesuai dengan pencarian.')
        ->assertSeeHtml('data-testid="monitoring-tab-count-checked_in" data-count="1"')
        ->assertSeeHtml('data-testid="monitoring-tab-count-not_checked_in" data-count="1"');
});

it('shows distinct empty states for checked in, not checked in, and no eligible employees', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $shift = gps3bUiSchedule($employee, $unit);

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee('Belum ada pegawai yang melakukan Check-in pada tanggal ini.');

    gps3bUiAttendance($employee, $shift, $unit);

    $component->call('refreshData')
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee('Semua pegawai sudah melakukan Check-in pada tanggal ini.');

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2024-01-01')
        ->assertSee('Tidak ada pegawai pada tanggal dan unit ini.');
});

it('resets pagination and closes detail when switching tabs without resetting filters', function () {
    $unit = gps3bUiUnit('SD');
    $employees = collect();

    foreach (range(1, 26) as $index) {
        $employees->push(gps3bUiEmployee($unit, [
            'name' => 'Pegawai Tab '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]));
    }

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('unitFilter', (string) $unit->id)
        ->set('search', 'Pegawai Tab')
        ->set('attendanceTab', 'not_checked_in')
        ->call('gotoPage', 2)
        ->call('openDetail', $employees->last()->id)
        ->assertSet('isDetailOpen', true)
        ->set('attendanceTab', 'checked_in')
        ->assertSet('paginators.page', 1)
        ->assertSet('isDetailOpen', false)
        ->assertSet('unitFilter', (string) $unit->id)
        ->assertSet('search', 'Pegawai Tab');
});

it('sorts checked in employees by their latest session check in with deterministic ties', function () {
    CarbonImmutable::setTestNow('2026-12-02 23:30:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $latest = gps3bUiEmployee($unit, ['name' => 'Z Satpam Terbaru']);
    $middle = gps3bUiEmployee($unit, ['name' => 'B Pegawai Tengah']);
    $tieAlphabetical = gps3bUiEmployee($unit, ['name' => 'A Pegawai Seri']);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $latest->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
    $morning = WorkShift::factory()->forUnit($unit)->create(['start_time' => '06:00:00', 'end_time' => '10:00:00']);
    $afternoon = WorkShift::factory()->forUnit($unit)->create(['start_time' => '14:00:00', 'end_time' => '22:00:00']);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-02')->create([
        'employee_id' => $latest->id,
        'check_in_at' => '2026-12-02 06:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($afternoon, '2026-12-02')->create([
        'employee_id' => $latest->id,
        'check_in_at' => '2026-12-02 14:00:00',
    ]);

    foreach ([$middle, $tieAlphabetical] as $employee) {
        $shift = gps3bUiSchedule($employee, $unit);
        gps3bUiAttendance($employee, $shift, $unit, ['check_in_at' => '2026-12-02 12:00:00']);
    }

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeInOrder([$latest->name, $tieAlphabetical->name, $middle->name])
        ->assertSeeHtml('data-testid="monitoring-row-number-'.$latest->id.'"')
        ->assertSee('Shift 1')
        ->assertSee('Shift 2');
});

it('scopes TU Unit page and filters to its exact historical primary unit', function () {
    $sd = gps3bUiUnit('SD');
    $smp = gps3bUiUnit('SMP');
    $sdEmployee = gps3bUiEmployee($sd, ['name' => 'Pegawai SD']);
    $smpEmployee = gps3bUiEmployee($smp, ['name' => 'Pegawai SMP']);
    $actor = gps3bUiActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    $this->actingAs($actor)
        ->get(route('daily-attendance-monitoring.index'))
        ->assertOk()
        ->assertSee('Belum ada pegawai yang melakukan Check-in pada tanggal ini.')
        ->assertDontSee($smpEmployee->name)
        ->assertSee('Unit SD')
        ->assertDontSee('Unit SMP');

    Livewire::actingAs($actor)
        ->test(DailyAttendanceMonitoring::class)
        ->assertSet('unitFilter', (string) $sd->id)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee($sdEmployee->name)
        ->assertDontSee($smpEmployee->name)
        ->set('unitFilter', (string) $smp->id)
        ->assertForbidden();
});

it('applies date, unit, and name or NIP search filters inside the authorized report', function () {
    $sd = gps3bUiUnit('SD');
    $smp = gps3bUiUnit('SMP');
    $wanted = gps3bUiEmployee($sd, ['name' => 'Aisyah Target', 'employee_number' => 'NIP-7788']);
    gps3bUiEmployee($sd, ['name' => 'Budi Lain']);
    gps3bUiEmployee($smp, ['name' => 'Aisyah Unit Lain']);
    $actor = gps3bUiActor();

    Livewire::actingAs($actor)
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-12-02')
        ->set('unitFilter', (string) $sd->id)
        ->set('attendanceTab', 'not_checked_in')
        ->set('search', '7788')
        ->assertSee($wanted->name)
        ->assertDontSee('Budi Lain')
        ->assertDontSee('Aisyah Unit Lain')
        ->set('monitoringDate', '2024-01-01')
        ->assertDontSee($wanted->name);
});

it('excludes inactive employees from today list and search results', function () {
    $unit = gps3bUiUnit('SD');
    $active = gps3bUiEmployee($unit, ['name' => 'Pegawai Aktif Hari Ini', 'is_active' => true]);
    $inactive = gps3bUiEmployee($unit, ['name' => 'Pegawai Nonaktif Hari Ini', 'is_active' => false]);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee($active->name)
        ->assertDontSee($inactive->name)
        ->set('search', 'Pegawai Nonaktif Hari Ini')
        ->assertDontSee($inactive->name)
        ->assertSee('Tidak ada pegawai yang sesuai dengan pencarian.');
});

it('paginates unique employees and keeps display numbering continuous across pages', function () {
    $unit = gps3bUiUnit('SD');

    foreach (range(1, 26) as $index) {
        gps3bUiEmployee($unit, [
            'name' => 'Pegawai '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'employee_number' => 'NIP-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
    }

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee('Pegawai 01')
        ->assertDontSee('Pegawai 26')
        ->call('gotoPage', 2)
        ->assertSee('Pegawai 26')
        ->assertSeeHtml('>26</td>')
        ->set('search', 'Pegawai 26')
        ->assertSet('paginators.page', 1)
        ->assertSee('Pegawai 26')
        ->assertSee('1 pegawai ditemukan')
        ->assertSeeHtml('<strong class="font-numeric-data text-headline-md text-on-surface">26</strong>');
});

it('renders backend summary, unchecked employees, and late as an additional flag', function () {
    $unit = gps3bUiUnit('SD');
    $late = gps3bUiEmployee($unit, ['name' => 'Pegawai Terlambat']);
    $missing = gps3bUiEmployee($unit, ['name' => 'Pegawai Belum Masuk']);
    $lateShift = gps3bUiSchedule($late, $unit);
    gps3bUiSchedule($missing, $unit);
    gps3bUiAttendance($late, $lateShift, $unit, ['check_in_at' => '2026-12-02 07:10:01']);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('data-testid="summary-total_employees"')
        ->assertSeeHtml('data-testid="summary-checked_in"')
        ->assertSeeHtml('data-testid="summary-not_checked_in"')
        ->assertSee($late->name)
        ->assertSee('Menunggu Pulang')
        ->assertSee('Telat 10m')
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee($missing->name)
        ->assertSee('Belum Absen');
});

it('renders only three summary cards when no employee is unscheduled', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    gps3bUiSchedule($employee, $unit);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('data-testid="summary-total_employees"')
        ->assertSeeHtml('data-testid="summary-checked_in"')
        ->assertSeeHtml('data-testid="summary-not_checked_in"')
        ->assertSee('TOTAL PEGAWAI')
        ->assertSee('SUDAH ABSEN')
        ->assertSee('BELUM ABSEN')
        ->assertDontSeeHtml('data-testid="summary-not_scheduled"')
        ->assertDontSeeHtml('data-testid="summary-late"')
        ->assertDontSeeHtml('data-testid="summary-checked_out"')
        ->assertDontSeeHtml('data-testid="summary-not_checked_out"')
        ->assertDontSeeHtml('data-testid="summary-waiting_checkout"')
        ->assertDontSeeHtml('data-testid="summary-checkout_open"')
        ->assertDontSeeHtml('data-testid="summary-temporary_absent"')
        ->assertDontSeeHtml('data-testid="summary-without_schedule"')
        ->assertDontSeeHtml('data-testid="summary-shift_without_session"')
        ->assertDontSeeHtml('data-testid="secondary-summary"')
        ->assertDontSee('Ringkasan Lainnya');
});

it('shows the not scheduled card only for regular employees without an effective schedule', function () {
    $unit = gps3bUiUnit('SD');
    $withoutSchedule = gps3bUiEmployee($unit, ['name' => 'Pegawai Belum Terjadwal']);
    $holiday = gps3bUiEmployee($unit, ['name' => 'Pegawai Libur Sah']);
    EmployeeWorkSchedule::factory()->nonWorkingDay()->create([
        'employee_id' => $holiday->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse('2026-12-02')->dayOfWeekIso,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSeeHtml('data-testid="summary-not_scheduled"')
        ->assertSee('BELUM TERJADWAL')
        ->assertSee($withoutSchedule->name)
        ->assertSee($holiday->name)
        ->assertDontSeeHtml('data-testid="summary-without_schedule"')
        ->assertDontSeeHtml('data-testid="secondary-summary"');
});

it('hides the not scheduled card when all eligible regular employees have a valid holiday schedule', function () {
    $unit = gps3bUiUnit('SD');
    $holiday = gps3bUiEmployee($unit, ['name' => 'Pegawai Libur Sah']);
    EmployeeWorkSchedule::factory()->nonWorkingDay()->create([
        'employee_id' => $holiday->id,
        'school_unit_id' => $unit->id,
        'weekday' => CarbonImmutable::parse('2026-12-02')->dayOfWeekIso,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertDontSeeHtml('data-testid="summary-not_scheduled"')
        ->assertDontSeeHtml('data-testid="summary-without_schedule"')
        ->assertSee($holiday->name);
});

it('shows one-line completed and late badges with compact and full duration formats', function () {
    CarbonImmutable::setTestNow('2026-12-02 18:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $attendances = [];

    foreach ([490, 120, 75, 10] as $minutes) {
        $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Telat '.$minutes]);
        $shift = gps3bUiSchedule($employee, $unit);
        $attendances[$minutes] = gps3bUiAttendance($employee, $shift, $unit, [
            'late_tolerance_minutes' => 0,
            'check_in_at' => CarbonImmutable::parse('2026-12-02 07:00:00')->addMinutes($minutes),
            'check_out_at' => '2026-12-02 16:00:00',
        ]);
    }

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee('Telat 8j 10m')
        ->assertSee('Telat 2j')
        ->assertSee('Telat 1j 15m')
        ->assertSee('Telat 10m')
        ->assertSee('Selesai')
        ->assertSeeHtml('class="inline-flex flex-wrap items-center gap-1.5"')
        ->assertSeeHtml('inline-flex items-center whitespace-nowrap rounded-full')
        ->assertSeeHtml('border-[#86EFAC] bg-[#BBF7D0] text-[#166534]')
        ->assertSeeHtml('border-[#FDA4AF] bg-[#FECDD3]')
        ->assertSeeHtml('data-testid="table-primary-status-'.$attendances[490]->id.'"')
        ->assertSeeHtml('data-testid="table-late-status-'.$attendances[490]->id.'"')
        ->assertDontSee('Hadir')
        ->call('openDetail', $attendances[490]->employee_id)
        ->assertSet('isDetailOpen', true)
        ->assertSee('Terlambat 8 jam 10 menit')
        ->assertSeeHtml('data-testid="detail-header-badges"')
        ->assertSeeHtml('data-testid="attendance-detail-close"');

    $component->call('closeDetail')
        ->assertSet('isDetailOpen', false)
        ->assertSet('detail', []);
});

it('does not show a late badge for zero lateness', function () {
    CarbonImmutable::setTestNow('2026-12-02 16:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Tepat Waktu']);
    $shift = gps3bUiSchedule($employee, $unit);
    $attendance = gps3bUiAttendance($employee, $shift, $unit, [
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-02 07:00:00',
        'check_out_at' => '2026-12-02 15:00:00',
    ]);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('data-testid="table-primary-status-'.$attendance->id.'"')
        ->assertDontSeeHtml('data-testid="table-late-status-'.$attendance->id.'"')
        ->call('openDetail', $employee->id)
        ->assertSee('Tidak terlambat')
        ->assertSee('Foto tidak tersedia')
        ->assertSeeHtml('data-testid="selfie-unavailable-check-in-'.$attendance->id.'"')
        ->assertDontSeeHtml('data-testid="detail-late-status-'.$attendance->id.'"');
});

it('shows one employee with every shift and authorized GPS detail in the modal', function () {
    CarbonImmutable::setTestNow('2026-12-02 23:30:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Satpam Dua Shift']);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $location = AttendanceLocation::factory()->create(['name' => 'Gerbang Utama']);
    $secondLocation = AttendanceLocation::factory()->create(['name' => 'Pos Satpam']);
    $firstShift = WorkShift::factory()->forUnit($unit)->create(['name' => 'Shift Pagi', 'start_time' => '06:00:00', 'end_time' => '14:00:00']);
    $secondShift = WorkShift::factory()->forUnit($unit)->create(['name' => 'Shift Sore', 'start_time' => '14:00:00', 'end_time' => '22:00:00']);
    $first = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 06:00:00',
        'check_out_at' => '2026-12-02 14:00:00',
        'check_in_location_id' => $location->id,
        'check_in_accuracy_meters' => 7.5,
        'check_in_distance_meters' => 11.25,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/shift-pagi.png',
        'check_in_selfie_mime_type' => 'image/png',
        'check_out_selfie_path' => 'attendance/selfies/shift-pagi-checkout.png',
        'check_out_selfie_deleted_at' => '2026-12-02 14:30:00',
    ]);
    $second = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 14:00:00',
        'check_out_at' => '2026-12-02 22:00:00',
        'check_in_location_id' => $secondLocation->id,
        'check_in_distance_meters' => 24,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/shift-sore-checkin.png',
        'check_in_selfie_mime_type' => 'image/png',
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => 'attendance/selfies/shift-sore-checkout.png',
        'check_out_selfie_mime_type' => 'image/png',
    ]);

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee($employee->name)
        ->assertSee('Shift 1')
        ->assertSee('Shift 2')
        ->assertSeeHtml('data-testid="table-session-location-'.$first->id.'"')
        ->assertSeeHtml('data-testid="table-session-location-'.$second->id.'"')
        ->assertSeeInOrder(['Gerbang Utama', 'Pos Satpam'])
        ->assertSee('Jarak 11,3 m')
        ->assertSee('Jarak 24 m');

    expect(substr_count($component->html(), 'wire:key="monitoring-employee-'.$employee->id.'"'))->toBe(1);

    $component->call('openDetail', $employee->id)
        ->assertSet('isDetailOpen', true)
        ->assertSeeHtml('data-testid="detail-employee-identity"')
        ->assertSeeHtml('data-testid="detail-employee-avatar"')
        ->assertSee($employee->employee_number)
        ->assertSee('Unit SD')
        ->assertSee('Rabu, 02 Desember 2026')
        ->assertSeeHtml('data-testid="detail-session-'.$first->id.'"')
        ->assertSeeHtml('data-testid="detail-session-'.$second->id.'"')
        ->assertSeeHtml('data-testid="selfie-card-check-in-'.$first->id.'"')
        ->assertSeeHtml('data-testid="selfie-card-check-out-'.$first->id.'"')
        ->assertSee(route('daily-attendance-monitoring.selfie', [$first, 'check-in']), false)
        ->assertSee(route('daily-attendance-monitoring.selfie', [$second, 'check-in']), false)
        ->assertSee(route('daily-attendance-monitoring.selfie', [$second, 'check-out']), false)
        ->assertSee('Foto telah dihapus')
        ->assertSeeHtml('data-testid="selfie-deleted-check-out-'.$first->id.'"')
        ->assertDontSee(route('daily-attendance-monitoring.selfie', [$first, 'check-out']), false)
        ->assertSee('Gerbang Utama')
        ->assertSee('7,5 m')
        ->assertSee('11,3 m')
        ->assertSeeHtml('data-testid="attendance-detail-footer-close"');
});

it('does not render administrative indicators or correction actions without a correction', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    gps3bUiAttendance($employee, gps3bUiSchedule($employee, $unit), $unit);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertDontSeeHtml('data-testid="table-session-correction-')
        ->assertDontSeeHtml('data-testid="table-daily-decision-')
        ->assertDontSee('Simpan Koreksi')
        ->assertDontSee('Batalkan Koreksi');
});

it('renders each session correction status beside operational missing checkout and late evidence', function (AdministrativeAttendanceStatus $status) {
    CarbonImmutable::setTestNow('2026-12-02 18:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $shift = gps3bUiSchedule($employee, $unit);
    $attendance = gps3bUiAttendance($employee, $shift, $unit, [
        'check_in_at' => '2026-12-02 07:16:00',
        'check_out_at' => null,
        'check_in_selfie_path' => 'attendance/selfies/original.jpg',
    ]);
    $editor = gps3bUiActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    gps3bUiSessionCorrection($attendance, $status, $editor);

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('data-testid="table-session-correction-'.$attendance->id.'"')
        ->assertSee('Dikoreksi Admin: '.$status->label())
        ->assertSee('Belum Check-out')
        ->assertSee('Telat 16m')
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="detail-session-correction-'.$attendance->id.'"')
        ->assertSee('Koreksi Sesi: '.$status->label())
        ->assertSee('Dikonfirmasi admin monitoring.')
        ->assertSee($editor->name)
        ->assertSeeHtml('data-testid="selfie-card-check-in-'.$attendance->id.'"')
        ->assertSee(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']), false);
})->with([
    'permitted' => AdministrativeAttendanceStatus::Permitted,
    'sick' => AdministrativeAttendanceStatus::Sick,
    'absent' => AdministrativeAttendanceStatus::Absent,
]);

it('renders every daily decision status separately from the operational status', function (AdministrativeAttendanceStatus $status) {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    gps3bUiAttendance($employee, gps3bUiSchedule($employee, $unit), $unit);
    gps3bUiDailyDecision($employee, $status, gps3bUiActor());

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->assertSeeHtml('data-testid="table-daily-decision-'.$employee->id.'"')
        ->assertSee('Admin: '.$status->label())
        ->assertSee('Menunggu Pulang')
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="detail-daily-decision"')
        ->assertSee('Keputusan Administratif Harian')
        ->assertSee('Keputusan harian monitoring.');
})->with([
    'present' => AdministrativeAttendanceStatus::Present,
    'permitted' => AdministrativeAttendanceStatus::Permitted,
    'sick' => AdministrativeAttendanceStatus::Sick,
    'absent' => AdministrativeAttendanceStatus::Absent,
]);

it('keeps session and daily indicators independent and removes them after cancellation', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $attendance = gps3bUiAttendance($employee, gps3bUiSchedule($employee, $unit), $unit);
    $editor = gps3bUiActor();
    $sessionCorrection = gps3bUiSessionCorrection($attendance, AdministrativeAttendanceStatus::Permitted, $editor);
    $dailyDecision = gps3bUiDailyDecision($employee, AdministrativeAttendanceStatus::Sick, $editor);
    $component = Livewire::actingAs($editor)->test(DailyAttendanceMonitoring::class);

    $component
        ->assertSee('Dikoreksi Admin: Izin')
        ->assertSee('Admin: Sakit');

    $sessionCorrection->delete();
    $component->call('refreshData')
        ->assertDontSeeHtml('data-testid="table-session-correction-'.$attendance->id.'"')
        ->assertSee('Admin: Sakit');

    $dailyDecision->delete();
    $component->call('refreshData')
        ->assertDontSeeHtml('data-testid="table-daily-decision-'.$employee->id.'"');
});

it('renders a virtual regular session correction without inventing an attendance session', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $shift = gps3bUiSchedule($employee, $unit);
    $editor = gps3bUiActor();
    $occurrenceKey = EmployeeAttendance::regularOccurrenceKey('2026-12-02');
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-02',
        'occurrence_key' => $occurrenceKey,
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $shift->id,
        'target_origin' => AttendanceSessionTargetOrigin::ResolvedSchedule,
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Izin jadwal virtual.',
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => '2026-12-02 07:00:00',
        'scheduled_end_at' => '2026-12-02 15:00:00',
        'updated_by' => $editor->id,
    ]);

    Livewire::actingAs($editor)
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSeeHtml('data-testid="table-virtual-correction-'.$employee->id.'"')
        ->assertSee('Dikoreksi Admin: Izin')
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="detail-virtual-session-correction"')
        ->assertSee('Tanpa Attendance Fisik')
        ->assertSee('Izin jadwal virtual.');

    expect(EmployeeAttendance::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('shows a daily decision for an unresolved selected shift without inventing a session correction', function () {
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
    gps3bUiDailyDecision($employee, AdministrativeAttendanceStatus::Absent, gps3bUiActor());

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('attendanceTab', 'not_checked_in')
        ->assertSee('Belum Ada Sesi')
        ->assertSee('Admin: Alfa')
        ->assertDontSeeHtml('data-testid="table-virtual-correction-'.$employee->id.'"');
});

it('attaches corrections only to their selected shift session including overnight sessions', function () {
    CarbonImmutable::setTestNow('2026-12-03 06:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
    $firstShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $overnightShift = WorkShift::factory()->overnight()->forUnit($unit)->create(['start_time' => '23:00:00', 'end_time' => '07:00:00']);
    $first = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 07:00:00',
        'check_out_at' => '2026-12-02 15:00:00',
    ]);
    $overnight = EmployeeAttendance::factory()->selectedShift($overnightShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 23:00:00',
    ]);
    gps3bUiSessionCorrection($first, AdministrativeAttendanceStatus::Sick, gps3bUiActor());

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-12-02')
        ->assertSeeHtml('data-testid="table-session-correction-'.$first->id.'"')
        ->assertDontSeeHtml('data-testid="table-session-correction-'.$overnight->id.'"')
        ->assertSee('Dikoreksi Admin: Sakit');

    expect(substr_count($component->html(), 'wire:key="monitoring-employee-'.$employee->id.'"'))->toBe(1);

    $component->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="detail-session-correction-'.$first->id.'"')
        ->assertDontSeeHtml('data-testid="detail-session-correction-'.$overnight->id.'"')
        ->assertSee('lintas hari');
});

it('keeps correction badges responsive and the monitoring surface read only', function () {
    $blade = file_get_contents(resource_path('views/livewire/daily-attendance-monitoring.blade.php'));

    expect($blade)
        ->toContain('flex flex-wrap items-center gap-1.5')
        ->toContain('inline-flex shrink-0 items-center whitespace-nowrap')
        ->toContain('table-session-correction-')
        ->toContain('table-daily-decision-')
        ->not->toContain('saveSessionCorrection', 'saveDailyDecision', 'cancelSessionCorrection', 'cancelDailyDecision');
});

it('shows correction indicators to TU only for employees in its unit scope', function () {
    $sd = gps3bUiUnit('SD');
    $smp = gps3bUiUnit('SMP');
    $sdEmployee = gps3bUiEmployee($sd, ['name' => 'Pegawai Koreksi SD']);
    $smpEmployee = gps3bUiEmployee($smp, ['name' => 'Pegawai Koreksi SMP']);
    $sdAttendance = gps3bUiAttendance($sdEmployee, gps3bUiSchedule($sdEmployee, $sd), $sd);
    $smpAttendance = gps3bUiAttendance($smpEmployee, gps3bUiSchedule($smpEmployee, $smp), $smp);
    $editor = gps3bUiActor();
    gps3bUiSessionCorrection($sdAttendance, AdministrativeAttendanceStatus::Permitted, $editor);
    gps3bUiSessionCorrection($smpAttendance, AdministrativeAttendanceStatus::Sick, $editor);

    Livewire::actingAs(gps3bUiActor(User::ROLE_TU_UNIT, SchoolLevel::SD))
        ->test(DailyAttendanceMonitoring::class)
        ->assertSee($sdEmployee->name)
        ->assertSee('Dikoreksi Admin: Izin')
        ->assertDontSee($smpEmployee->name)
        ->assertDontSee('Dikoreksi Admin: Sakit');
});

it('rejects a TU Unit Livewire detail request for another unit', function () {
    $sd = gps3bUiUnit('SD');
    $smp = gps3bUiUnit('SMP');
    gps3bUiEmployee($sd);
    $foreignEmployee = gps3bUiEmployee($smp);

    Livewire::actingAs(gps3bUiActor(User::ROLE_TU_UNIT, SchoolLevel::SD))
        ->test(DailyAttendanceMonitoring::class)
        ->call('openDetail', $foreignEmployee->id)
        ->assertNotFound();
});

it('keeps overnight sessions on the selected work date and remains read only', function () {
    CarbonImmutable::setTestNow('2026-12-03 06:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Satpam Malam']);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
    $shift = WorkShift::factory()->overnight()->forUnit($unit)->create([
        'name' => 'Shift Malam',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 22:55:00',
    ]);
    $before = $attendance->getAttributes();

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-12-02')
        ->assertSee('Shift Malam')
        ->call('openDetail', $employee->id)
        ->assertSee('lintas hari');

    expect(EmployeeAttendance::query()->count())->toBe(1)
        ->and($attendance->refresh()->getAttributes())->toEqual($before);
});

it('renders distinct selfie states through the private endpoint without exposing raw storage paths', function () {
    Storage::fake('local');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Status Foto']);
    $shift = gps3bUiSchedule($employee, $unit);
    $checkInPath = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    $checkOutPath = 'attendance/selfies/'.$employee->id.'/2026/12/check-out-'.Str::uuid().'.jpg';
    Storage::disk('local')->put($checkInPath, 'fake-jpeg');
    Storage::disk('local')->put($checkOutPath, 'fake-jpeg');

    $attendance = gps3bUiAttendance($employee, $shift, $unit, [
        'check_out_at' => '2026-12-02 15:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $checkInPath,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-02 07:00:00',
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => $checkOutPath,
        'check_out_selfie_mime_type' => 'image/jpeg',
        'check_out_selfie_captured_at' => '2026-12-02 15:00:00',
        'check_out_selfie_deleted_at' => '2026-12-09 02:00:00',
    ]);

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="selfie-available-check-in-'.$attendance->id.'"')
        ->assertSeeHtml('data-testid="selfie-deleted-check-out-'.$attendance->id.'"')
        ->assertSee(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']), false)
        ->assertDontSee(route('daily-attendance-monitoring.selfie', [$attendance, 'check-out']), false)
        ->assertSee('Foto telah dihapus');

    expect($component->html())
        ->not->toContain($checkInPath)
        ->not->toContain($checkOutPath);
});

it('falls back to an unavailable placeholder when the private selfie endpoint returns 404', function () {
    Storage::fake('local');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Foto Hilang']);
    $shift = gps3bUiSchedule($employee, $unit);
    $missingPath = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    $attendance = gps3bUiAttendance($employee, $shift, $unit, [
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $missingPath,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-02 07:00:00',
    ]);
    $actor = gps3bUiActor();

    Livewire::actingAs($actor)
        ->test(DailyAttendanceMonitoring::class)
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('x-data="{ imageFailed: false }"')
        ->assertSeeHtml('x-show="!imageFailed"')
        ->assertSeeHtml('x-on:error="imageFailed = true"')
        ->assertSeeHtml('x-cloak')
        ->assertSeeHtml('data-testid="selfie-available-check-in-'.$attendance->id.'"')
        ->assertSeeHtml('data-testid="selfie-fallback-check-in-'.$attendance->id.'"')
        ->assertSee('Foto tidak tersedia');

    $this->actingAs($actor)
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertNotFound();
});

it('keeps selfie fallback state isolated across two sessions on the same date', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow('2026-12-02 23:30:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Dua Sesi Foto']);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Shift,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $firstShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '06:00:00', 'end_time' => '14:00:00']);
    $secondShift = WorkShift::factory()->forUnit($unit)->create(['start_time' => '14:00:00', 'end_time' => '22:00:00']);
    $firstCheckIn = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    $secondCheckOut = 'attendance/selfies/'.$employee->id.'/2026/12/check-out-'.Str::uuid().'.jpg';
    Storage::disk('local')->put($firstCheckIn, 'fake-jpeg');
    Storage::disk('local')->put($secondCheckOut, 'fake-jpeg');
    $first = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 06:00:00',
        'check_out_at' => '2026-12-02 14:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $firstCheckIn,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-02 06:00:00',
        'check_out_selfie_path' => 'attendance/selfies/'.$employee->id.'/2026/12/check-out-'.Str::uuid().'.jpg',
        'check_out_selfie_deleted_at' => '2026-12-09 02:00:00',
    ]);
    $second = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-02')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-02 14:00:00',
        'check_out_at' => '2026-12-02 22:00:00',
        'check_in_selfie_path' => 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg',
        'check_in_selfie_deleted_at' => '2026-12-09 02:00:00',
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => $secondCheckOut,
        'check_out_selfie_mime_type' => 'image/jpeg',
        'check_out_selfie_captured_at' => '2026-12-02 22:00:00',
    ]);

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="selfie-available-check-in-'.$first->id.'"')
        ->assertSeeHtml('data-testid="selfie-deleted-check-out-'.$first->id.'"')
        ->assertSeeHtml('data-testid="selfie-deleted-check-in-'.$second->id.'"')
        ->assertSeeHtml('data-testid="selfie-available-check-out-'.$second->id.'"')
        ->assertDontSeeHtml('data-testid="selfie-available-check-in-'.$second->id.'"')
        ->assertDontSeeHtml('data-testid="selfie-available-check-out-'.$first->id.'"');

    $html = $component->html();

    expect(substr_count($html, 'x-data="{ imageFailed: false }"'))->toBe(2)
        ->and(substr_count($html, 'wire:key="monitoring-selfie-'.$first->id.'-check-in"'))->toBe(1)
        ->and(substr_count($html, 'wire:key="monitoring-selfie-'.$second->id.'-check-out"'))->toBe(1)
        ->and(substr_count($html, 'wire:key="monitoring-selfie-'.$first->id.'-check-out"'))->toBe(0);
});

it('resets selfie element keys when the rendered monitoring date changes', function () {
    Storage::fake('local');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Ganti Tanggal']);
    $firstShift = gps3bUiSchedule($employee, $unit, '2026-12-02');
    $secondShift = gps3bUiSchedule($employee, $unit, '2026-12-01');
    $firstPath = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    $secondPath = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    Storage::disk('local')->put($firstPath, 'fake-jpeg');
    Storage::disk('local')->put($secondPath, 'fake-jpeg');
    $first = gps3bUiAttendance($employee, $firstShift, $unit, [
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $firstPath,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-02 07:00:00',
    ]);
    $second = gps3bUiAttendance($employee, $secondShift, $unit, [
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
        'check_in_at' => '2026-12-01 07:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $secondPath,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-01 07:00:00',
    ]);

    $component = Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->set('monitoringDate', '2026-12-02')
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('wire:key="monitoring-selfie-'.$first->id.'-check-in"');

    $component->set('monitoringDate', '2026-12-01')
        ->assertDontSeeHtml('wire:key="monitoring-selfie-'.$first->id.'-check-in"')
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('wire:key="monitoring-selfie-'.$second->id.'-check-in"')
        ->assertDontSeeHtml('wire:key="monitoring-selfie-'.$first->id.'-check-in"');
});

it('keeps selfie rendering read only for operational status late minutes missing checkout and corrections', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow('2026-12-02 18:00:00 Asia/Jakarta');
    $unit = gps3bUiUnit('SD');
    $employee = gps3bUiEmployee($unit, ['name' => 'Pegawai Bukti Baca Saja']);
    $shift = gps3bUiSchedule($employee, $unit);
    $path = 'attendance/selfies/'.$employee->id.'/2026/12/check-in-'.Str::uuid().'.jpg';
    Storage::disk('local')->put($path, 'fake-jpeg');
    $attendance = gps3bUiAttendance($employee, $shift, $unit, [
        'check_in_at' => '2026-12-02 07:16:00',
        'check_out_at' => null,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $path,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => '2026-12-02 07:16:00',
    ]);
    $editor = gps3bUiActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $correction = gps3bUiSessionCorrection($attendance, AdministrativeAttendanceStatus::Permitted, $editor);
    $before = $attendance->refresh()->getAttributes();

    Livewire::actingAs(gps3bUiActor())
        ->test(DailyAttendanceMonitoring::class)
        ->call('openDetail', $employee->id)
        ->assertSeeHtml('data-testid="selfie-available-check-in-'.$attendance->id.'"')
        ->assertSee('Terlambat 16 menit')
        ->assertSee('Belum Check-out')
        ->assertSee('Koreksi Sesi: Izin')
        ->assertSee('Dikonfirmasi admin monitoring.');

    expect($attendance->refresh()->getAttributes())->toEqual($before)
        ->and($correction->refresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($correction->reason)->toBe('Dikonfirmasi admin monitoring.')
        ->and(EmployeeAttendance::query()->count())->toBe(1);
});

it('keeps monitoring selfies on the private route without public storage URLs', function () {
    $blade = file_get_contents(resource_path('views/livewire/daily-attendance-monitoring.blade.php'));

    expect($blade)
        ->toContain("route('daily-attendance-monitoring.selfie'")
        ->toContain('x-on:error="imageFailed = true"')
        ->not->toContain('Storage::url', "asset('", 'asset("', 'storage/');
});
