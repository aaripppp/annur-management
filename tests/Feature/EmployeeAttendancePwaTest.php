<?php

use App\Enums\ScheduleExceptionType;
use App\Livewire\EmployeeHome;
use App\Models\AttendanceGroup;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    Storage::fake('local');
    Storage::fake('public');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} */
function gps2cEmployee(): array
{
    $actor = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $actor->id,
        'name' => 'Pegawai GPS 2C',
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ]);
    $unit = SchoolUnit::factory()->create(['name' => 'Unit GPS 2C', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    $location = AttendanceLocation::factory()->create([
        'latitude' => -6.2,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $location->schoolUnits()->attach($unit);

    return compact('actor', 'employee', 'unit', 'location');
}

/** @param array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} $context */
function gps2cRegularSchedule(array $context, array $shiftAttributes = []): WorkShift
{
    $shift = WorkShift::factory()->forUnit($context['unit'])->create(array_merge([
        'name' => 'Jadwal Pagi GPS 2C',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ], $shiftAttributes));
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 2,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ]);

    return $shift;
}

/** @param array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} $context */
function gps2cShiftMode(array $context): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'name' => 'Satpam GPS 2C',
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $context['employee']->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    return $group;
}

function gps2cAllowShifts(AttendanceGroup $group, WorkShift ...$shifts): void
{
    foreach ($shifts as $shift) {
        $group->allowedShifts()->syncWithoutDetaching([$shift->id]);
    }
}

function gps2cSelfie(string $name = 'selfie.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 640, 480);
}

it('shows the regular employee schedule status and does not render a shift picker', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSee('Pegawai GPS 2C')
        ->assertSee('Unit GPS 2C')
        ->assertSee('Jadwal Reguler')
        ->assertSee('07.00')
        ->assertSee('15.00')
        ->assertSee('Siap Check-in')
        ->assertSet('attendanceOverview.shift_options', [])
        ->assertSeeHtml('data-testid="employee-check-in"')
        ->assertDontSeeHtml('data-testid="employee-shift-picker"');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not offer check in without a schedule or on a holiday without an added schedule', function (bool $holiday) {
    $context = gps2cEmployee();

    if ($holiday) {
        ScheduleException::factory()->create([
            'employee_id' => $context['employee']->id,
            'school_unit_id' => $context['unit']->id,
            'work_date' => '2026-12-01',
            'exception_type' => ScheduleExceptionType::DayOff,
            'work_shift_id' => null,
        ]);
    }

    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);

    $component
        ->assertSet('attendanceOverview.action', null)
        ->assertDontSeeHtml('data-testid="employee-check-in"')
        ->assertSee($holiday ? 'Hari Libur' : 'Belum Ada Jadwal');

    expect(EmployeeAttendance::query()->count())->toBe(0);
})->with([
    'without schedule' => false,
    'holiday' => true,
]);

it('shows only unit-authorized eligible shifts for a shift employee', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $eligible = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Eligible GPS 2C',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $eligible);
    $unauthorized = WorkShift::factory()->forUnit()->create([
        'name' => 'Shift Terlarang GPS 2C',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.mode', 'shift')
        ->assertSeeHtml('data-testid="employee-shift-picker"')
        ->assertSee($eligible->name)
        ->assertDontSee($unauthorized->name)
        ->assertSee('Pilih Shift');
});

it('hides active unit shifts that are not explicitly allowed for the group', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $allowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Diizinkan PWA',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $notAllowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Tidak Diizinkan PWA',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $allowed);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSee($allowed->name)
        ->assertDontSee($notAllowed->name)
        ->assertSet('attendanceOverview.status.code', 'choose_shift');
});

it('fails closed with an informative empty state when the group has no allowed shifts', function () {
    $context = gps2cEmployee();
    gps2cShiftMode($context);
    WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Unit Tanpa Izin',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    WorkShift::factory()->create([
        'name' => 'Shift Guru Global Tanpa Izin',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    WorkShift::factory()->create([
        'name' => 'Shift OB Global Tanpa Izin',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.eligible_shifts', [])
        ->assertSet('attendanceOverview.action', null)
        ->assertSet('attendanceOverview.status.code', 'no_allowed_shift')
        ->assertSee('Belum Ada Shift Diizinkan')
        ->assertSeeHtml('data-testid="employee-shift-empty"')
        ->assertDontSee('Shift Unit Tanpa Izin')
        ->assertDontSee('Shift Guru Global Tanpa Izin')
        ->assertDontSee('Shift OB Global Tanpa Izin')
        ->assertDontSeeHtml('data-testid="employee-shift-picker"');
});

it('reports allowed shifts from an unassigned unit as unavailable', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $otherUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $otherShift = WorkShift::factory()->forUnit($otherUnit)->create([
        'name' => 'Shift Unit Lain PWA',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $otherShift);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertDontSee($otherShift->name)
        ->assertSet('attendanceOverview.eligible_shifts', [])
        ->assertSet('attendanceOverview.status.code', 'no_unit_shift')
        ->assertSee('Shift Tidak Sesuai Unit');
});

it('reports an allowed but inactive shift as unavailable', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $inactive = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Nonaktif PWA',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'is_active' => false,
    ]);
    gps2cAllowShifts($group, $inactive);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertDontSee($inactive->name)
        ->assertSet('attendanceOverview.eligible_shifts', [])
        ->assertSet('attendanceOverview.status.code', 'no_active_shift')
        ->assertSee('Belum Ada Shift Aktif');
});

it('keeps an outside-window shift visible but disabled with its status', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $outsideWindow = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Sore PWA',
        'start_time' => '19:00:00',
        'end_time' => '23:00:00',
    ]);
    gps2cAllowShifts($group, $outsideWindow);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSeeHtml('data-testid="employee-shift-picker"')
        ->assertSee($outsideWindow->name)
        ->assertSee('Sudah Lewat')
        ->assertSee('Jam absennya sudah lewat')
        ->assertDontSee('Window check-in shift ini sudah berakhir.')
        ->assertSeeHtml('data-testid="employee-shift-status-message"')
        ->assertSet('attendanceOverview.eligible_shifts', [])
        ->assertSet('attendanceOverview.shift_options.0.shift_id', $outsideWindow->id)
        ->assertSet('attendanceOverview.shift_options.0.status.code', 'expired')
        ->assertSet('attendanceOverview.shift_options.0.status.message', 'Window check-in shift ini sudah berakhir.')
        ->assertSet('attendanceOverview.shift_options.0.selectable', false)
        ->assertSet('attendanceOverview.action', null)
        ->assertDontSeeHtml('data-testid="employee-check-in"')
        ->assertDontSeeHtml('data-testid="employee-shift-empty"')
        ->assertSet('attendanceOverview.status.code', 'no_shift_window')
        ->assertSee('Belum Masuk Waktu Absensi');
});

it('keeps the shift picker responsive on mobile', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Tampilan PWA Dengan Nama Sangat Panjang Tanpa Dipotong',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSeeHtml('data-testid="employee-shift-picker"')
        ->assertSee($shift->name)
        ->assertSeeHtml('block min-h-40 w-full min-w-0 overflow-hidden rounded-xl')
        ->assertSeeHtml('data-testid="employee-shift-card-grid"')
        ->assertSeeHtml('grid min-w-0 grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-x-2.5')
        ->assertSeeHtml('data-testid="employee-shift-name"')
        ->assertSeeHtml('block min-w-0 break-words text-title-md')
        ->assertSeeHtml('data-testid="employee-shift-details"')
        ->assertSeeHtml('col-start-2 col-end-4 mt-1 block min-w-0')
        ->assertSeeHtml('data-testid="employee-shift-time-row"')
        ->assertSeeHtml('flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1')
        ->assertSeeHtml('data-testid="employee-shift-unit"')
        ->assertSeeHtml('data-testid="employee-shift-work-date"')
        ->assertSee($context['unit']->name)
        ->assertSee('Selasa, 01 Desember 2026')
        ->assertSeeHtml('data-testid="employee-shift-status-message"')
        ->assertSee('Siap untuk absen')
        ->assertSeeHtml('inline-flex shrink-0 items-center self-start whitespace-nowrap rounded-full');
});

it('keeps the shift mode badge on one line', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);
    EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSeeHtml('shrink-0 whitespace-nowrap rounded-full');
});

it('renders every shift option in backend order with statuses', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $early = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Awal PWA 2B1B',
        'start_time' => '06:00:00',
        'end_time' => '10:00:00',
    ]);
    $day = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Siang PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $later = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Lanjut PWA 2B1B',
        'start_time' => '10:00:00',
        'end_time' => '14:00:00',
    ]);
    gps2cAllowShifts($group, $early, $day, $later);
    DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->where('work_shift_id', $early->id)
        ->update(['sort_order' => 1]);
    DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->where('work_shift_id', $later->id)
        ->update(['sort_order' => 2]);
    DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->where('work_shift_id', $day->id)
        ->update(['sort_order' => 3]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSeeHtmlInOrder([$early->name, $later->name, $day->name])
        ->assertSee('Bisa Absen')
        ->assertSee('Belum Dibuka')
        ->assertSee('Siap untuk absen')
        ->assertSee('Shift belum dibuka')
        ->assertDontSee('Window check-in shift ini belum dibuka.')
        ->assertSeeHtml('inline-flex shrink-0 items-center self-start whitespace-nowrap rounded-full')
        ->assertSet('attendanceOverview.shift_options.0.shift_id', $early->id)
        ->assertSet('attendanceOverview.shift_options.1.shift_id', $later->id)
        ->assertSet('attendanceOverview.shift_options.2.shift_id', $day->id)
        ->assertSet('attendanceOverview.shift_options.0.status.code', 'available')
        ->assertSet('attendanceOverview.shift_options.1.status.code', 'not_yet')
        ->assertSet('attendanceOverview.shift_options.1.status.message', 'Window check-in shift ini belum dibuka.')
        ->assertSet('attendanceOverview.shift_options.2.status.code', 'available')
        ->assertSet('attendanceOverview.shift_options.1.selectable', false)
        ->assertSet('attendanceOverview.action', 'check_in');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not auto-select a shift and clears a disabled selection', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $expired = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Kedaluwarsa PWA 2B1B',
        'start_time' => '00:00:00',
        'end_time' => '06:00:00',
    ]);
    $available = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Tersedia PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $expired, $available);

    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);

    $component->assertSet('selectedShiftId', null);

    $component
        ->set('selectedShiftId', $expired->id)
        ->assertSet('selectedShiftId', null);

    $component
        ->set('selectedShiftId', $available->id)
        ->assertSet('selectedShiftId', $available->id)
        ->call('refreshAttendanceOverview')
        ->assertSet('selectedShiftId', $available->id);
});

it('checks in with a selectable shift only after explicit selection', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Check-in PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 20,
    ]);
    gps2cAllowShifts($group, $shift);

    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);

    $component
        ->assertSet('selectedShiftId', null)
        ->assertSet('attendanceOverview.shift_options.0.late_tolerance_minutes', 20);

    $component
        ->set('selectedShiftId', $shift->id)
        ->assertSet('selectedShiftId', $shift->id)
        ->set('selfie', gps2cSelfie('shift-in.jpg'))
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast');

    expect(EmployeeAttendance::query()->sole()->work_shift_id)->toBe($shift->id)
        ->and(EmployeeAttendance::query()->sole()->late_tolerance_minutes)->toBe(20);
});

it('renders recorded and conflicting shifts as disabled with clear status', function () {
    CarbonImmutable::setTestNow('2026-12-01 11:30:00 Asia/Jakarta');
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $previous = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Selesai PWA 2B1B',
        'start_time' => '06:00:00',
        'end_time' => '12:00:00',
    ]);
    $candidate = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Bertumpuk PWA 2B1B',
        'start_time' => '11:30:00',
        'end_time' => '19:00:00',
    ]);
    gps2cAllowShifts($group, $previous, $candidate);
    EmployeeAttendance::factory()->selectedShift($previous)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 06:00:00',
        'check_out_at' => '2026-12-01 11:00:00',
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSee($previous->name)
        ->assertSee($candidate->name)
        ->assertSee('Sudah Absen')
        ->assertSee('Tidak Tersedia')
        ->assertSee('Sudah absen di shift ini')
        ->assertSee('Jadwal shift bertumpang tindih')
        ->assertDontSee('Absensi untuk shift ini sudah tercatat.')
        ->assertDontSee('Shift ini bertumpang tindih dengan sesi absensi yang sudah tercatat.')
        ->assertSet('attendanceOverview.shift_options.0.status.code', 'already_recorded')
        ->assertSet('attendanceOverview.shift_options.0.status.message', 'Absensi untuk shift ini sudah tercatat.')
        ->assertSet('attendanceOverview.shift_options.0.selectable', false)
        ->assertSet('attendanceOverview.shift_options.1.status.code', 'unavailable')
        ->assertSet('attendanceOverview.shift_options.1.status.message', 'Shift ini bertumpang tindih dengan sesi absensi yang sudah tercatat.')
        ->assertSet('attendanceOverview.shift_options.1.disabled_reason', 'overlap')
        ->assertSet('attendanceOverview.shift_options.1.selectable', false)
        ->assertSet('attendanceOverview.action', null)
        ->assertDontSeeHtml('data-testid="employee-check-in"');
});

it('prioritizes check-out over the shift picker while a session is open', function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Checkout PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);
    EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.action', 'check_out')
        ->assertSeeHtml('data-testid="employee-check-out"')
        ->assertDontSeeHtml('data-testid="employee-shift-picker"')
        ->assertDontSeeHtml('data-testid="employee-check-in"');
});

it('shows unit labels for multi-unit shift employees', function () {
    $context = gps2cEmployee();
    $secondUnit = SchoolUnit::factory()->create(['name' => 'Unit Kedua PWA 2B1B', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $secondUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => false,
    ]);
    $group = gps2cShiftMode($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Unit Pertama PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $second = WorkShift::factory()->forUnit($secondUnit)->create([
        'name' => 'Shift Unit Kedua PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $first, $second);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSee($first->name)
        ->assertSee($second->name)
        ->assertSee($context['unit']->name)
        ->assertSee($secondUnit->name);
});

it('labels a global shift as Semua Unit', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $global = WorkShift::factory()->create([
        'name' => 'Shift Global PWA 2B1B',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $global);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSee($global->name)
        ->assertSee('Semua Unit')
        ->assertSet('attendanceOverview.shift_options.0.school_unit_id', null)
        ->assertSet('attendanceOverview.shift_options.0.unit_label', 'Semua Unit');
});

it('revalidates an arbitrary shift selection on the backend', function () {
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $allowed = WorkShift::factory()->forUnit($context['unit'])->create();
    gps2cAllowShifts($group, $allowed);
    $unauthorized = WorkShift::factory()->forUnit($context['unit'])->create();

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selectedShiftId', $unauthorized->id)
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('accepts a selected shift check-in at its own unit location through the PWA', function () {
    $context = gps2cEmployee();
    $shiftUnit = SchoolUnit::factory()->create(['name' => 'Unit Shift PWA 2C1', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $shiftUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $shiftLocation = AttendanceLocation::factory()->create([
        'latitude' => -6.3,
        'longitude' => 106.9,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $shiftLocation->schoolUnits()->attach($shiftUnit);
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selectedShiftId', $shift->id)
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -6.3, 106.9, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast');

    $attendance = EmployeeAttendance::query()->sole();

    expect($attendance->school_unit_id)->toBe($shiftUnit->id)
        ->and($attendance->check_in_location_id)->toBe($shiftLocation->id);
});

it('rejects a selected shift check-in at another assigned unit without a false success toast', function () {
    $context = gps2cEmployee();
    $shiftUnit = SchoolUnit::factory()->create(['name' => 'Unit Shift PWA 2C1', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $shiftUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $shiftLocation = AttendanceLocation::factory()->create([
        'latitude' => -6.3,
        'longitude' => 106.9,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $shiftLocation->schoolUnits()->attach($shiftUnit);
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selectedShiftId', $shift->id)
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects a selected shift check-out at another unit without a false success toast', function () {
    $context = gps2cEmployee();
    $shiftUnit = SchoolUnit::factory()->create(['name' => 'Unit Shift PWA 2C2', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $shiftUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $shiftLocation = AttendanceLocation::factory()->create([
        'latitude' => -6.3,
        'longitude' => 106.9,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $shiftLocation->schoolUnits()->attach($shiftUnit);
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $shift);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selectedShiftId', $shift->id)
        ->set('selfie', gps2cSelfie('in.jpg'))
        ->call('submitAttendance', 'check_in', -6.3, 106.9, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast');

    $attendance = EmployeeAttendance::query()->sole();
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selfie', gps2cSelfie('out.jpg'))
        ->call('submitAttendance', 'check_out', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');

    $fresh = $attendance->fresh();

    expect($fresh->check_out_at)->toBeNull()
        ->and($fresh->check_out_location_id)->toBeNull()
        ->and($fresh->school_unit_id)->toBe($shiftUnit->id)
        ->and($fresh->check_in_location_id)->toBe($shiftLocation->id);
});

it('rejects a global shift check-out at another unit without a false success toast', function () {
    $context = gps2cEmployee();
    $smpUnit = SchoolUnit::factory()->create(['name' => 'SMP PWA 2C3', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $smpUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $smpLocation = AttendanceLocation::factory()->create([
        'latitude' => -6.3,
        'longitude' => 106.9,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $smpLocation->schoolUnits()->attach($smpUnit);

    $group = gps2cShiftMode($context);
    $global = WorkShift::factory()->create([
        'name' => 'Shift Global PWA 2C3',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2cAllowShifts($group, $global);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selectedShiftId', $global->id)
        ->set('selfie', gps2cSelfie('in.jpg'))
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast');

    $attendance = EmployeeAttendance::query()->sole();
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selfie', gps2cSelfie('out.jpg'))
        ->call('submitAttendance', 'check_out', -6.3, 106.9, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');

    $fresh = $attendance->fresh();

    expect($fresh->check_out_at)->toBeNull()
        ->and($fresh->check_out_location_id)->toBeNull()
        ->and($fresh->school_unit_id)->toBeNull()
        ->and($fresh->check_in_location_id)->toBe($context['location']->id);
});

it('submits check in through the attendance service and refreshes persisted status', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast')
        ->assertSet('attendanceOverview.status.code', 'checked_in')
        ->assertSet('attendanceOverview.attendance.check_in_label', '07.00');

    $attendance = EmployeeAttendance::query()->sole();
    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('submits check out through the attendance service and refreshes actual checkout time', function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $context = gps2cEmployee();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
        'check_in_at' => '2026-12-01 07:01:00',
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.action', 'check_out')
        ->set('selfie', gps2cSelfie('checkout.jpg'))
        ->call('submitAttendance', 'check_out', -6.2, 106.8166667, 10)
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast')
        ->assertSet('attendanceOverview.status.code', 'completed')
        ->assertSet('attendanceOverview.attendance.check_out_label', '15.00');

    Storage::disk('local')->assertExists($attendance->fresh()->check_out_selfie_path);
});

it('requires a selfie for both check in and check out', function (string $action) {
    $context = gps2cEmployee();

    if ($action === 'check_in') {
        gps2cRegularSchedule($context);
    } else {
        CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
        EmployeeAttendance::factory()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-12-01',
            'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
            'scheduled_start_at' => '2026-12-01 07:00:00',
            'scheduled_end_at' => '2026-12-01 15:00:00',
            'check_in_at' => '2026-12-01 07:00:00',
        ]);
    }

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->call('submitAttendance', $action, -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');
})->with(['check_in', 'check_out']);

it('rejects an invalid captured file without showing false success', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selfie', UploadedFile::fake()->createWithContent('selfie.jpg', 'invalid-image'))
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast')
        ->assertSet('attendanceOverview.attendance', null);

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not show false success when GPS validation rejects the request', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -7.0, 107.0, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast')
        ->assertSet('attendanceOverview.status.code', 'checkin_open');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('prevents duplicate component submissions from creating a second session', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);
    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);

    $component
        ->set('selfie', gps2cSelfie('first.jpg'))
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasNoErrors()
        ->set('selfie', gps2cSelfie('retry.jpg'))
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance']);

    expect(EmployeeAttendance::query()->where('employee_id', $context['employee']->id)->count())->toBe(1);
});

it('allows a new eligible shift after an unclosed previous session has expired', function () {
    CarbonImmutable::setTestNow('2026-12-01 17:01:00 Asia/Jakarta');
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $oldShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $nextShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Setelah Expired GPS 2C',
        'start_time' => '17:01:00',
        'end_time' => '23:00:00',
    ]);
    gps2cAllowShifts($group, $oldShift, $nextShift);
    EmployeeAttendance::factory()->selectedShift($oldShift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.action', 'check_in')
        ->assertSee($nextShift->name)
        ->assertSee('Sesi sebelumnya belum Check-out');
});

it('keeps the expired session warning while a next day regular check in remains available', function () {
    $context = gps2cEmployee();
    $shift = gps2cRegularSchedule($context);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 3,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ]);
    EmployeeAttendance::factory()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);

    // Yesterday's deadline was 17.00; today's 07.00-15.00 window is open at 07.15.
    CarbonImmutable::setTestNow('2026-12-02 07:15:00 Asia/Jakarta');

    Livewire::actingAs($context['actor'])
        ->test(EmployeeHome::class)
        ->assertSet('attendanceOverview.expired_attendance.work_date', '2026-12-01')
        ->assertSet('attendanceOverview.expired_attendance.checkout_deadline_label', '17.00')
        ->assertSet('attendanceOverview.action', 'check_in')
        ->assertSee('Sesi sebelumnya belum Check-out')
        ->assertSee('Deadline normal pukul 17.00 telah lewat.')
        ->assertSeeHtml('data-testid="employee-check-in"');
});

it('shows an overnight shift with the shift start work date', function () {
    CarbonImmutable::setTestNow('2026-12-02 01:00:00 Asia/Jakarta');
    $context = gps2cEmployee();
    $group = gps2cShiftMode($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->overnight()->create([
        'name' => 'Shift Malam GPS 2C',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    gps2cAllowShifts($group, $shift);

    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);

    $component
        ->assertSee($shift->name)
        ->assertSee('Lintas hari')
        ->assertSeeHtml('data-testid="employee-shift-overnight"')
        ->assertSeeHtml('data-testid="employee-shift-unit"')
        ->assertSeeHtml('data-testid="employee-shift-work-date"')
        ->assertSet('attendanceOverview.eligible_shifts.0.work_date', '2026-12-01')
        ->assertSet('attendanceOverview.eligible_shifts.0.start_label', '23.00')
        ->assertSet('attendanceOverview.eligible_shifts.0.end_label', '07.00')
        ->assertSet('attendanceOverview.shift_options.0.shift_id', $shift->id)
        ->assertSet('attendanceOverview.shift_options.0.work_date', '2026-12-01')
        ->assertSet('attendanceOverview.shift_options.0.start_label', '23.00')
        ->assertSet('attendanceOverview.shift_options.0.end_label', '07.00')
        ->assertSet('attendanceOverview.shift_options.0.ends_next_day', true);

    expect($component->get('attendanceOverview.shift_options'))->toHaveCount(1)
        ->and(substr_count($component->html(), 'data-testid="employee-shift-option"'))->toBe(1);
});

it('rejects inactive accounts inactive employees and administrative roles', function (string $case) {
    $context = gps2cEmployee();

    if ($case === 'account') {
        $context['actor']->update(['is_active' => false]);
    } elseif ($case === 'employee') {
        $context['employee']->update(['is_active' => false]);
    } else {
        $context['actor']->update(['role' => User::ROLE_ADMIN]);
    }

    $response = $this->actingAs($context['actor']->fresh())->get(route('employee.home'));

    if ($case === 'admin') {
        $response->assertForbidden();
    } else {
        $response->assertRedirect(route('login'));
    }

    expect(EmployeeAttendance::query()->count())->toBe(0);
})->with(['account', 'employee', 'admin']);

it('rechecks authorization during Livewire actions and cannot be bypassed with stale component state', function () {
    $context = gps2cEmployee();
    gps2cRegularSchedule($context);
    $component = Livewire::actingAs($context['actor'])->test(EmployeeHome::class);
    User::query()->whereKey($context['actor']->id)->update(['role' => User::ROLE_ADMIN]);

    $component
        ->set('selfie', gps2cSelfie())
        ->call('submitAttendance', 'check_in', -6.2, 106.8166667, 10)
        ->assertHasErrors(['attendance'])
        ->assertNotDispatched('annur-toast');

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('contains native camera and fresh GPS integration without gallery or persistent browser storage', function () {
    $script = file_get_contents(resource_path('js/app.js'));
    $view = file_get_contents(resource_path('views/livewire/employee-home.blade.php'));

    expect($script)
        ->toContain('navigator.mediaDevices.getUserMedia')
        ->toContain("facingMode: { ideal: 'user' }")
        ->toContain('navigator.geolocation.getCurrentPosition')
        ->toContain('enableHighAccuracy: true')
        ->toContain('maximumAge: 0')
        ->toContain('position.timestamp')
        ->toContain('canvas.toBlob')
        ->toContain('track.stop()')
        ->toContain("window.addEventListener('pagehide'")
        ->toContain("document.addEventListener('visibilitychange'")
        ->not->toContain('localStorage.setItem("selfie')
        ->not->toContain('indexedDB')
        ->and($view)
        ->not->toContain('type="file"')
        ->not->toContain('accept="image/');
});
