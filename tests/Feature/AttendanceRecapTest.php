<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\AttendanceRecap;
use App\Models\AttendanceGroup;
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
use App\Services\AttendanceCorrectionService;
use App\Services\AttendanceRecapService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function recap2dActor(string $role = User::ROLE_SUPER_ADMIN, ?SchoolLevel $level = null): User
{
    $actor = User::factory()->create([
        'role' => $role,
        'school_level' => $level,
        'is_active' => true,
    ]);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $actor->id,
            'joined_at' => '2025-01-01',
        ]);
    }

    return $actor;
}

function recap2dEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

function recap2dAssignUnit(
    Employee $employee,
    SchoolUnit $unit,
    string $from = '2025-01-01',
    ?string $until = null,
    bool $primary = true,
): EmployeeUnit {
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => $from,
        'effective_until' => $until,
        'is_primary' => $primary,
    ]);
}

function recap2dSchedule(Employee $employee, WorkShift $shift, int $weekday = 7, bool $working = true): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'is_working_day' => $working,
        'work_shift_id' => $working ? $shift->id : null,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

function recap2dShiftEmployee(Employee $employee): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);

    return $group;
}

function recap2dSatpam(Employee $employee, string $from = '2026-01-01', ?string $until = null): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'code' => AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $from,
        'effective_until' => $until,
    ]);

    return $group;
}

function recap2dSession(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    ?string $checkIn,
    ?string $checkOut = null,
): EmployeeAttendance {
    return EmployeeAttendance::factory()->selectedShift($shift, $workDate)->create([
        'employee_id' => $employee->id,
        'check_in_at' => $checkIn,
        'check_out_at' => $checkOut,
    ]);
}

function recap2dSessionCorrection(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    AdministrativeAttendanceStatus $status,
    ?EmployeeAttendance $attendance = null,
): EmployeeAttendanceSessionCorrection {
    return EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
        'employee_attendance_id' => $attendance?->id,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'target_origin' => $attendance === null
            ? AttendanceSessionTargetOrigin::AssignedRoster
            : AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => 'Fixture total hadir sesi laporan.',
        'work_shift_code' => $shift->code,
        'work_shift_name' => $shift->name,
        'scheduled_start_at' => "{$workDate} {$shift->start_time}",
        'scheduled_end_at' => CarbonImmutable::parse("{$workDate} {$shift->end_time}")
            ->addDay($shift->ends_next_day),
    ]);
}

/** @param array{chunks:Traversable<int,list<array<string,mixed>>>} $projection */
function recap2dExportRows(array $projection): Collection
{
    return collect(iterator_to_array($projection['chunks']))
        ->flatten(1)
        ->values();
}

it('allows authorized users to open the read only recap page with private headers', function (string $role) {
    $response = $this->actingAs(recap2dActor($role))
        ->get(route('attendance-recap.index'))
        ->assertOk()
        ->assertSee('Rekap Absensi')
        ->assertSee('belum merupakan keputusan payroll final')
        ->assertDontSee('Simpan Koreksi');

    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('denies guests and employees from the recap administration page', function () {
    $this->get(route('attendance-recap.index'))->assertRedirect(route('login'));

    $this->actingAs(recap2dActor(User::ROLE_EMPLOYEE))
        ->get(route('attendance-recap.index'))
        ->assertRedirect(route('employee.home'));
});

it('scopes TU unit recap access to its historical primary unit', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $sdEmployee = recap2dEmployee(['name' => 'Pegawai SD']);
    $smpEmployee = recap2dEmployee(['name' => 'Pegawai SMP']);
    recap2dAssignUnit($sdEmployee, $sd);
    recap2dAssignUnit($smpEmployee, $smp);
    $actor = recap2dActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    $this->actingAs($actor)
        ->get(route('attendance-recap.index'))
        ->assertOk()
        ->assertSee('Pegawai SD')
        ->assertDontSee('Pegawai SMP');

    expect(fn () => app(AttendanceRecapService::class)->report($actor, 2026, 12, $smp->id))
        ->toThrow(AuthorizationException::class);
});

it('renders inclusive dynamic period columns across month and year boundaries', function () {
    $component = Livewire::actingAs(recap2dActor())
        ->test(AttendanceRecap::class)
        ->assertSet('periodMonth', '2026-12')
        ->assertSeeHtml('data-testid="recap-date-header-2026-11-26"')
        ->assertSeeHtml('data-testid="recap-date-header-2026-12-25"')
        ->assertSee('30 hari');

    $component->call('nextPeriod')
        ->assertSet('periodMonth', '2027-01')
        ->assertSeeHtml('data-testid="recap-date-header-2026-12-26"')
        ->assertSeeHtml('data-testid="recap-date-header-2027-01-25"')
        ->assertSee('31 hari');

    $component->set('periodMonth', '2024-03')
        ->assertSeeHtml('data-testid="recap-date-header-2024-02-26"')
        ->assertSeeHtml('data-testid="recap-date-header-2024-03-25"')
        ->assertSee('29 hari');
});

it('sorts newest employees first and keeps row numbers across pagination', function () {
    $employees = collect(range(1, 16))->map(function (int $index): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 08:00:00 Asia/Jakarta");

        return recap2dEmployee(['name' => 'Pegawai '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)]);
    });
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
    $actor = recap2dActor();

    $firstPage = app(AttendanceRecapService::class)->report($actor, 2026, 12);

    expect($firstPage['employees']->items()[0]['employee']['id'])->toBe($employees->last()->id);

    Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('gotoPage', 2)
        ->assertSeeHtml('data-testid="recap-row-number-'.$employees->first()->id.'"')
        ->assertSee('16');
});

it('filters by search unit and existing employment type', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $teacher = recap2dEmployee([
        'employee_number' => 'NIP-TEACHER',
        'name' => 'Ali Guru',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $staff = recap2dEmployee([
        'employee_number' => 'NIP-STAFF',
        'name' => 'Ahmad Staff',
        'employment_type' => EmploymentType::Staff,
    ]);
    recap2dAssignUnit($teacher, $sd);
    recap2dAssignUnit($staff, $smp);
    $actor = recap2dActor();

    $report = app(AttendanceRecapService::class)->report(
        $actor,
        2026,
        12,
        $sd->id,
        'NIP-TEACHER',
        EmploymentType::Teacher,
    );

    expect($report['employees']->total())->toBe(1)
        ->and($report['employees']->items()[0]['employee']['id'])->toBe($teacher->id);
});

it('renders the compact employee column localized date headers and the responsive legend below the grid', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = recap2dEmployee([
        'employee_number' => 'NIP-UI-REKAP-001',
        'name' => 'Arif Guru',
        'employment_type' => EmploymentType::Teacher,
    ]);
    recap2dAssignUnit($employee, $unit);
    $shift = WorkShift::factory()->create();
    recap2dSchedule($employee, $shift, 7, true);
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
    ]);

    $component = Livewire::actingAs(recap2dActor())
        ->test(AttendanceRecap::class)
        ->set('search', 'NIP-UI-REKAP-001')
        ->assertSee('Arif Guru')
        ->assertSee('Guru')
        ->assertDontSee('NIP-UI-REKAP-001')
        ->assertSeeHtml('data-testid="recap-employee-'.$employee->id.'"')
        ->assertSeeHtml('aria-label="Belum check-out"')
        ->assertSee('Keterangan:')
        ->assertSee('Hadir / ada bukti absensi')
        ->assertSee('Belum absen (sementara)')
        ->assertSee('Perlu review')
        ->assertSee('Tidak dijadwalkan')
        ->assertSee('Keputusan administratif harian')
        ->assertSee('Check-out belum tercatat');

    $html = $component->html();
    $novemberHeader = Str::before(Str::after($html, 'data-testid="recap-date-header-2026-11-26"'), '</th>');
    $decemberHeader = Str::before(Str::after($html, 'data-testid="recap-date-header-2026-12-25"'), '</th>');

    expect($novemberHeader)
        ->toContain('Kam', '26', 'Nov')
        ->and($decemberHeader)->toContain('Jum', '25', 'Des')
        ->and(strpos($html, 'data-testid="recap-legend"'))
        ->toBeGreaterThan(strpos($html, 'data-testid="recap-horizontal-scroll"'));

    $component->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSet('isCorrectionOpen', true)
        ->assertSee('Koreksi Absensi')
        ->assertSee('NIP-UI-REKAP-001');
});

it('keeps recap status badges sticky columns and page overflow boundaries explicit in the Blade', function () {
    $blade = file_get_contents(resource_path('views/livewire/attendance-recap.blade.php'));

    expect($blade)
        ->toContain('inline-flex h-9 min-w-11 shrink-0 items-center justify-center whitespace-nowrap')
        ->toContain('sticky left-0', 'sticky left-16', 'sticky left-80')
        ->toContain('max-w-full overflow-hidden', 'max-w-full overflow-x-auto')
        ->toContain("'administrative_present' => 'border-emerald-500")
        ->toContain("'administrative_permitted' => 'border-blue-500")
        ->toContain("'administrative_sick' => 'border-violet-500")
        ->toContain("'administrative_absent' => 'border-red-500")
        ->toContain('aria-label="Keputusan admin"')
        ->toContain('aria-label="Belum check-out"')
        ->not->toContain('Legenda:');
});

it('keeps a multi unit employee on one row and shows the primary unit at period end', function () {
    $oldUnit = SchoolUnit::factory()->create(['code' => 'SD']);
    $newUnit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $secondaryUnit = SchoolUnit::factory()->create(['code' => 'SMA']);
    $employee = recap2dEmployee();
    recap2dAssignUnit($employee, $oldUnit, '2025-01-01', '2026-12-10');
    recap2dAssignUnit($employee, $newUnit, '2026-12-10');
    recap2dAssignUnit($employee, $secondaryUnit, primary: false);
    $actor = recap2dActor();

    $report = app(AttendanceRecapService::class)->report($actor, 2026, 12);
    $row = $report['employees']->items()[0];

    expect($report['employees']->total())->toBe(1)
        ->and($row['primary_unit']['code'])->toBe('SMP')
        ->and($row['unit_changed_in_period'])->toBeTrue();
});

it('projects regular evidence missing checkout temporary absence and nonworking days distinctly', function () {
    $employee = recap2dEmployee();
    $shift = WorkShift::factory()->create();
    recap2dSchedule($employee, $shift, 7, true);
    recap2dSchedule($employee, $shift, 1, false);
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
    ]);

    $row = app(AttendanceRecapService::class)
        ->report(recap2dActor(), 2026, 12)['employees']->items()[0];

    expect($row['cells']['2026-12-06']['status'])->toBe('present_evidence')
        ->and($row['cells']['2026-12-06']['indicator'])->toBe('H')
        ->and($row['cells']['2026-12-06']['has_missing_checkout'])->toBeTrue()
        ->and($row['cells']['2026-12-13']['status'])->toBe('not_checked_in')
        ->and($row['cells']['2026-12-13']['indicator'])->toBe('B')
        ->and($row['cells']['2026-12-07']['status'])->toBe('not_scheduled')
        ->and($row['cells']['2026-12-07']['indicator'])->toBe('—');
});

it('shows multiple selected shift sessions once in the daily cell', function () {
    $employee = recap2dEmployee();
    recap2dShiftEmployee($employee);
    $firstShift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $secondShift = WorkShift::factory()->create(['start_time' => '15:00:00', 'end_time' => '23:00:00']);
    EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 06:55:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 14:55:00',
    ]);

    $row = app(AttendanceRecapService::class)
        ->report(recap2dActor(), 2026, 12)['employees']->items()[0];
    $cell = $row['cells']['2026-12-06'];

    expect($cell['status'])->toBe('present_evidence')
        ->and($cell['indicator'])->toBe('H')
        ->and($cell['session_count'])->toBe(2)
        ->and($cell['sessions'])->toHaveCount(2);
});

it('does not treat allowed shifts as absence when a shift employee has no attendance', function () {
    $employee = recap2dEmployee();
    $group = recap2dShiftEmployee($employee);
    $shift = WorkShift::factory()->create();
    $group->allowedShifts()->attach($shift->id, ['sort_order' => 1]);

    $row = app(AttendanceRecapService::class)
        ->report(recap2dActor(), 2026, 12)['employees']->items()[0];

    expect($row['cells']['2026-12-06']['status'])->toBe('shift_unresolved')
        ->and($row['cells']['2026-12-06']['indicator'])->toBe('?')
        ->and($row['cells']['2026-12-06']['sessions'])->toBe([]);
});

it('places an overnight session on its starting work date', function () {
    $employee = recap2dEmployee();
    $shift = WorkShift::factory()->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-25 22:55:00',
        'check_out_at' => '2026-12-26 07:02:00',
    ]);

    $row = collect(app(AttendanceRecapService::class)
        ->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $employee->id);

    expect($row)->not->toBeNull();
    expect($row['cells']['2026-12-25']['status'])->toBe('present_evidence')
        ->and($row['cells']['2026-12-25']['session_count'])->toBe(1)
        ->and($row['cells']['2026-12-24']['session_count'])->toBe(0);
});

it('keeps general attendance daily while counting valid Satpam session presence', function () {
    $general = recap2dEmployee(['name' => 'Guru Dua Sesi']);
    $satpam = recap2dEmployee(['name' => 'Satpam Sesi Canonical']);
    recap2dSatpam($satpam);
    $shifts = collect([
        ['code' => 'REPORT-H-1', 'start_time' => '06:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'REPORT-H-2', 'start_time' => '13:00:00', 'end_time' => '20:00:00', 'ends_next_day' => false],
        ['code' => 'REPORT-H-3', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create($attributes));
    recap2dSchedule($satpam, $shifts[1], 2, true);

    recap2dSession($general, $shifts[0], '2026-12-01', '2026-12-01 06:00:00', '2026-12-01 12:00:00');
    recap2dSession($general, $shifts[1], '2026-12-01', '2026-12-01 13:00:00', '2026-12-01 20:00:00');

    recap2dSession($satpam, $shifts[0], '2026-12-01', '2026-12-01 06:00:00', '2026-12-01 12:00:00');
    recap2dSession($satpam, $shifts[0], '2026-12-02', '2026-12-02 06:00:00', '2026-12-02 12:00:00');
    recap2dSession($satpam, $shifts[1], '2026-12-02', '2026-12-02 13:00:00', '2026-12-02 20:00:00');
    recap2dSession($satpam, $shifts[0], '2026-12-03', '2026-12-03 06:00:00', '2026-12-03 12:00:00');
    recap2dSession($satpam, $shifts[1], '2026-12-03', '2026-12-03 13:00:00', '2026-12-03 20:00:00');
    recap2dSession($satpam, $shifts[2], '2026-12-03', '2026-12-03 22:00:00', '2026-12-04 06:00:00');
    recap2dSession($satpam, $shifts[0], '2026-12-04', '2026-12-04 06:00:00');
    recap2dSession($satpam, $shifts[1], '2026-12-04', null, '2026-12-04 20:00:00');
    recap2dSession($satpam, $shifts[0], '2026-12-05', null, null);

    $rows = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items());
    $generalRow = $rows->firstWhere('employee.id', $general->id);
    $satpamRow = $rows->firstWhere('employee.id', $satpam->id);

    expect($generalRow['total_hadir'])->toBe(1)
        ->and($generalRow['report_total_hadir'])->toBe(1)
        ->and($satpamRow['total_hadir'])->toBe(4)
        ->and($satpamRow['report_total_hadir'])->toBe(7)
        ->and($satpamRow['cells']['2026-12-01']['report_hadir_session_count'])->toBe(1)
        ->and($satpamRow['cells']['2026-12-02']['report_hadir_session_count'])->toBe(2)
        ->and($satpamRow['cells']['2026-12-03']['report_hadir_session_count'])->toBe(3)
        ->and($satpamRow['cells']['2026-12-04']['report_hadir_session_count'])->toBe(1)
        ->and($satpamRow['cells']['2026-12-04']['has_missing_checkout'])->toBeTrue()
        ->and($satpamRow['cells']['2026-12-05']['report_hadir_session_count'])->toBe(0);
});

it('applies session corrections by occurrence including one virtual present without double counting', function () {
    $satpam = recap2dEmployee();
    recap2dSatpam($satpam);
    $shifts = collect(range(1, 5))->map(fn (int $slot): WorkShift => WorkShift::factory()->create([
        'code' => "REPORT-CORRECTION-{$slot}",
        'start_time' => str_pad((string) ($slot + 5), 2, '0', STR_PAD_LEFT).':00:00',
        'end_time' => str_pad((string) ($slot + 6), 2, '0', STR_PAD_LEFT).':00:00',
        'ends_next_day' => false,
    ]));
    $presentByCorrection = recap2dSession($satpam, $shifts[0], '2026-12-06', null, '2026-12-06 07:00:00');
    $permitted = recap2dSession($satpam, $shifts[1], '2026-12-06', '2026-12-06 07:00:00', '2026-12-06 08:00:00');
    $sick = recap2dSession($satpam, $shifts[2], '2026-12-06', '2026-12-06 08:00:00', '2026-12-06 09:00:00');
    $absent = recap2dSession($satpam, $shifts[3], '2026-12-06', '2026-12-06 09:00:00', '2026-12-06 10:00:00');
    $actualWithCorrection = recap2dSession($satpam, $shifts[4], '2026-12-06', '2026-12-06 10:00:00', '2026-12-06 11:00:00');
    recap2dSessionCorrection($satpam, $shifts[0], '2026-12-06', AdministrativeAttendanceStatus::Present, $presentByCorrection);
    recap2dSessionCorrection($satpam, $shifts[1], '2026-12-06', AdministrativeAttendanceStatus::Permitted, $permitted);
    recap2dSessionCorrection($satpam, $shifts[2], '2026-12-06', AdministrativeAttendanceStatus::Sick, $sick);
    recap2dSessionCorrection($satpam, $shifts[3], '2026-12-06', AdministrativeAttendanceStatus::Absent, $absent);
    recap2dSessionCorrection($satpam, $shifts[4], '2026-12-06', AdministrativeAttendanceStatus::Present, $actualWithCorrection);
    $virtualShift = WorkShift::factory()->create([
        'code' => 'REPORT-VIRTUAL-H',
        'start_time' => '18:00:00',
        'end_time' => '20:00:00',
        'ends_next_day' => false,
    ]);
    recap2dSessionCorrection($satpam, $virtualShift, '2026-12-06', AdministrativeAttendanceStatus::Present);

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $satpam->id);
    $cell = $row['cells']['2026-12-06'];

    expect($cell['report_hadir_session_count'])->toBe(3)
        ->and($row['report_total_hadir'])->toBe(3)
        ->and($row['report_total_izin'])->toBe(1)
        ->and($row['report_total_sakit'])->toBe(1)
        ->and($row['report_total_alfa'])->toBe(1)
        ->and($cell['session_corrections'])->toHaveCount(6)
        ->and(collect($cell['session_corrections'])->where('has_actual_attendance', false))->toHaveCount(1)
        ->and(collect($cell['sessions'])->pluck('correction_indicator')->all())->toBe(['H', 'I', 'S', 'A', 'H'])
        ->and(collect($cell['sessions'])->pluck('report_is_present')->all())->toBe([true, false, false, false, true]);
});

it('calculates each known Satpam occurrence independently for mixed session statuses', function (
    array $statuses,
    array $expectedTotals,
    array $expectedLines,
) {
    $satpam = recap2dEmployee();
    recap2dSatpam($satpam);
    $startHours = [6, 10, 14];

    foreach ($statuses as $index => $status) {
        $startHour = $startHours[$index];
        $endHour = $startHour + 2;
        $shift = WorkShift::factory()->create([
            'code' => 'REPORT-MIXED-'.$index.'-'.$status,
            'start_time' => str_pad((string) $startHour, 2, '0', STR_PAD_LEFT).':00:00',
            'end_time' => str_pad((string) $endHour, 2, '0', STR_PAD_LEFT).':00:00',
            'ends_next_day' => false,
        ]);
        $attendance = recap2dSession(
            $satpam,
            $shift,
            '2026-12-15',
            '2026-12-15 '.str_pad((string) $startHour, 2, '0', STR_PAD_LEFT).':00:00',
            '2026-12-15 '.str_pad((string) $endHour, 2, '0', STR_PAD_LEFT).':00:00',
        );

        if ($status !== 'H') {
            recap2dSessionCorrection(
                $satpam,
                $shift,
                '2026-12-15',
                AdministrativeAttendanceStatus::from($status),
                $attendance,
            );
        }
    }

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $satpam->id);
    $cell = $row['cells']['2026-12-15'];

    expect([
        $row['report_total_hadir'],
        $row['report_total_izin'],
        $row['report_total_sakit'],
        $row['report_total_alfa'],
    ])->toBe($expectedTotals)
        ->and($cell['report_display_lines'])->toBe($expectedLines)
        ->and(collect($cell['report_session_entries'])->pluck('indicator')->all())
        ->toBe(array_map(
            fn (string $status): string => match ($status) {
                'present' => 'H',
                'permitted' => 'I',
                'sick' => 'S',
                'absent' => 'A',
                default => $status,
            },
            $statuses,
        ));
})->with([
    'H + H' => [['H', 'H'], [2, 0, 0, 0], ['06:00', '08:00', '10:00', '12:00']],
    'H + I' => [['H', 'permitted'], [1, 1, 0, 0], ['06:00', '08:00', 'IZIN']],
    'H + S' => [['H', 'sick'], [1, 0, 1, 0], ['06:00', '08:00', 'SAKIT']],
    'H + A' => [['H', 'absent'], [1, 0, 0, 1], ['06:00', '08:00', 'ALFA']],
    'I + S' => [['permitted', 'sick'], [0, 1, 1, 0], ['IZIN', 'SAKIT']],
    'S + S' => [['sick', 'sick'], [0, 0, 2, 0], ['SAKIT', 'SAKIT']],
    'A + S' => [['absent', 'sick'], [0, 0, 1, 1], ['ALFA', 'SAKIT']],
    'H + I + S' => [['H', 'permitted', 'sick'], [1, 1, 1, 0], ['06:00', '08:00', 'IZIN', 'SAKIT']],
]);

it('counts and displays each virtual session correction once without fake times', function () {
    $satpam = recap2dEmployee();
    recap2dSatpam($satpam);

    foreach (AdministrativeAttendanceStatus::cases() as $index => $status) {
        $shift = WorkShift::factory()->create([
            'code' => 'REPORT-VIRTUAL-'.$status->value,
            'start_time' => str_pad((string) (6 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'end_time' => str_pad((string) (8 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'ends_next_day' => false,
        ]);
        recap2dSessionCorrection($satpam, $shift, '2026-12-16', $status);
    }

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $satpam->id);
    $cell = $row['cells']['2026-12-16'];

    expect([
        $row['report_total_hadir'],
        $row['report_total_izin'],
        $row['report_total_sakit'],
        $row['report_total_alfa'],
    ])->toBe([1, 1, 1, 1])
        ->and($cell['report_display_lines'])->toBe(['HADIR', 'IZIN', 'SAKIT', 'ALFA'])
        ->and(collect($cell['report_session_entries'])->where('is_virtual_correction', true))->toHaveCount(4);
});

it('makes daily decisions final for report session presence with administrative present as fallback only', function () {
    $satpam = recap2dEmployee();
    recap2dSatpam($satpam);
    $first = WorkShift::factory()->create(['code' => 'REPORT-DAILY-1']);
    $second = WorkShift::factory()->create(['code' => 'REPORT-DAILY-2']);

    foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        recap2dSession($satpam, $first, $date, "{$date} 07:00:00", "{$date} 15:00:00");
        recap2dSession($satpam, $second, $date, "{$date} 16:00:00", "{$date} 20:00:00");
    }
    foreach ([
        '2026-12-07' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-08' => AdministrativeAttendanceStatus::Sick,
        '2026-12-09' => AdministrativeAttendanceStatus::Absent,
        '2026-12-10' => AdministrativeAttendanceStatus::Present,
        '2026-12-11' => AdministrativeAttendanceStatus::Present,
        '2026-12-12' => AdministrativeAttendanceStatus::Present,
    ] as $date => $status) {
        EmployeeAttendanceDailyDecision::query()->create([
            'employee_id' => $satpam->id,
            'work_date' => $date,
            'administrative_status' => $status,
            'reason' => 'Fixture keputusan harian final.',
        ]);
    }
    $correctedFirst = recap2dSession($satpam, $first, '2026-12-12', '2026-12-12 07:00:00', '2026-12-12 15:00:00');
    $correctedSecond = recap2dSession($satpam, $second, '2026-12-12', '2026-12-12 16:00:00', '2026-12-12 20:00:00');
    $third = WorkShift::factory()->create(['code' => 'REPORT-DAILY-3']);
    $correctedThird = recap2dSession($satpam, $third, '2026-12-12', '2026-12-12 21:00:00', '2026-12-12 22:00:00');
    recap2dSessionCorrection($satpam, $first, '2026-12-12', AdministrativeAttendanceStatus::Permitted, $correctedFirst);
    recap2dSessionCorrection($satpam, $second, '2026-12-12', AdministrativeAttendanceStatus::Sick, $correctedSecond);
    recap2dSessionCorrection($satpam, $third, '2026-12-12', AdministrativeAttendanceStatus::Absent, $correctedThird);

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $satpam->id);

    expect($row['cells']['2026-12-07']['report_hadir_session_count'])->toBe(0)
        ->and($row['cells']['2026-12-08']['report_hadir_session_count'])->toBe(0)
        ->and($row['cells']['2026-12-09']['report_hadir_session_count'])->toBe(0)
        ->and($row['cells']['2026-12-10']['report_hadir_session_count'])->toBe(2)
        ->and($row['cells']['2026-12-11']['report_hadir_session_count'])->toBe(1)
        ->and($row['cells']['2026-12-12']['report_hadir_session_count'])->toBe(1)
        ->and($row['cells']['2026-12-13']['report_hadir_session_count'])->toBe(0)
        ->and($row['total_hadir'])->toBe(3)
        ->and($row['total_izin'])->toBe(1)
        ->and($row['total_sakit'])->toBe(1)
        ->and($row['total_alfa'])->toBe(1)
        ->and($row['report_total_hadir'])->toBe(4);
    expect($row['cells']['2026-12-07']['report_session_totals'])->toBe(['H' => 0, 'I' => 2, 'S' => 0, 'A' => 0])
        ->and($row['cells']['2026-12-07']['report_display_lines'])->toBe(['IZIN', 'IZIN'])
        ->and($row['cells']['2026-12-08']['report_session_totals'])->toBe(['H' => 0, 'I' => 0, 'S' => 2, 'A' => 0])
        ->and($row['cells']['2026-12-08']['report_display_lines'])->toBe(['SAKIT', 'SAKIT'])
        ->and($row['cells']['2026-12-09']['report_session_totals'])->toBe(['H' => 0, 'I' => 0, 'S' => 0, 'A' => 2])
        ->and($row['cells']['2026-12-09']['report_display_lines'])->toBe(['ALFA', 'ALFA'])
        ->and($row['report_total_izin'])->toBe(3)
        ->and($row['report_total_sakit'])->toBe(3)
        ->and($row['report_total_alfa'])->toBe(3);
});

it('uses one administrative occurrence when daily I S or A has no known occurrence', function (
    AdministrativeAttendanceStatus $status,
    string $totalKey,
    string $indicator,
) {
    $satpam = recap2dEmployee();
    recap2dSatpam($satpam);
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $satpam->id,
        'work_date' => '2026-12-17',
        'administrative_status' => $status,
        'reason' => 'Fallback keputusan harian tanpa occurrence.',
    ]);

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $satpam->id);

    expect($row[$totalKey])->toBe(1)
        ->and($row['cells']['2026-12-17']['report_session_totals'][$indicator])->toBe(1)
        ->and($row['cells']['2026-12-17']['report_session_entries'])->toHaveCount(1)
        ->and($row['cells']['2026-12-17']['report_session_entries'][0]['is_administrative'])->toBeTrue();
})->with([
    'daily I' => [AdministrativeAttendanceStatus::Permitted, 'report_total_izin', 'I'],
    'daily S' => [AdministrativeAttendanceStatus::Sick, 'report_total_sakit', 'S'],
    'daily A' => [AdministrativeAttendanceStatus::Absent, 'report_total_alfa', 'A'],
]);

it('classifies Satpam at period end and applies session totals across the full report period', function () {
    $employee = recap2dEmployee();
    recap2dSatpam($employee, '2026-12-20');
    $shift = WorkShift::factory()->create(['code' => 'REPORT-TRANSITION']);
    recap2dSession($employee, $shift, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 15:00:00');
    recap2dSession($employee, WorkShift::factory()->create(['code' => 'REPORT-TRANSITION-2']), '2026-12-01', '2026-12-01 16:00:00', '2026-12-01 20:00:00');

    $row = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $employee->id);

    expect($row['export_category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_SECURITY)
        ->and($row['total_hadir'])->toBe(1)
        ->and($row['report_total_hadir'])->toBe(2);
});

it('batch loads daily decisions and session corrections once without querying each grid cell', function () {
    Employee::factory()->count(5)->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ]);
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $service->report($actor, 2026, 12);
    $decemberQueries = DB::getQueryLog();
    DB::flushQueryLog();
    $service->report($actor, 2026, 3);
    $marchQueries = DB::getQueryLog();
    DB::disableQueryLog();
    $allQueries = collect([...$decemberQueries, ...$marchQueries]);
    $allSql = $allQueries->pluck('query')->implode(' ');
    $correctionQueries = $allQueries->filter(
        fn (array $query): bool => str_contains($query['query'], 'employee_attendance_session_corrections'),
    );

    expect(count($decemberQueries))->toBeLessThanOrEqual(42)
        ->and(count($marchQueries))->toBe(count($decemberQueries))
        ->and($allSql)->toContain('employee_attendance_daily_decisions')
        ->and($correctionQueries)->toHaveCount(2);
});

it('reuses employee group and unit sources within an employee projection', function (bool $isSatpam) {
    $employee = recap2dEmployee();
    recap2dAssignUnit($employee, SchoolUnit::factory()->create());

    if ($isSatpam) {
        recap2dSatpam($employee);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(AttendanceRecapService::class)->employeeProjection(recap2dActor(), $employee->id, 2026, 12);
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $queryCountFor = fn (string $table): int => $queries
        ->filter(fn (array $query): bool => str_contains($query['query'], 'from "'.$table.'"'))
        ->count();

    expect($queryCountFor('employees'))->toBe(1)
        ->and($queryCountFor('employee_attendance_group_assignments'))->toBe(1)
        ->and($queryCountFor('employee_units'))->toBe(1)
        ->and($queryCountFor('attendance_groups'))->toBe($isSatpam ? 1 : 0);
})->with([
    'guru atau pegawai' => false,
    'satpam' => true,
]);

it('keeps the Blade grid projection free from database calls', function () {
    $blade = file_get_contents(resource_path('views/livewire/attendance-recap.blade.php'));

    expect($blade)->not->toContain('::query(', 'DB::', 'app(')
        ->and($blade)->toContain('overflow-x-auto', 'recap-horizontal-scroll');
});

it('exports every filtered employee in stable chunks beyond the UI page size', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employees = collect(range(1, 18))->map(function (int $index) use ($unit): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 08:00:00 Asia/Jakarta");
        $employee = recap2dEmployee([
            'name' => 'Export Pegawai '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'employment_type' => EmploymentType::Teacher,
        ]);
        recap2dAssignUnit($employee, $unit);

        return $employee;
    });
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    $report = $service->report($actor, 2026, 12, $unit->id);
    $projection = $service->exportProjection(
        $actor,
        2026,
        12,
        $unit->id,
        'Export Pegawai',
        EmploymentType::Teacher,
        7,
    );
    $chunks = iterator_to_array($projection['chunks']);
    $rows = collect($chunks)->flatten(1)->values();

    expect($report['employees']->count())->toBe(15)
        ->and($report['employees']->total())->toBe(18)
        ->and($projection['employee_count'])->toBe(18)
        ->and($projection['all_units'])->toBeFalse()
        ->and($projection['filter_unit']['id'])->toBe($unit->id)
        ->and(array_map('count', $chunks))->toBe([7, 7, 4])
        ->and($rows->pluck('employee.id')->all())->toBe($employees->reverse()->pluck('id')->all())
        ->and($rows->pluck('employee.id')->unique()->count())->toBe(18);
});

it('uses canonical periods and identifies an all unit export', function (int $year, int $month, string $start, string $end, int $days) {
    $projection = app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        $year,
        $month,
    );

    expect($projection['period']['start_date'])->toBe($start)
        ->and($projection['period']['end_date'])->toBe($end)
        ->and($projection['period']['dates'])->toHaveCount($days)
        ->and($projection['all_units'])->toBeTrue()
        ->and($projection['filter_unit'])->toBeNull()
        ->and($projection['employee_count'])->toBe(0)
        ->and(iterator_to_array($projection['chunks']))->toBe([]);
})->with([
    'leap February boundary' => [2024, 3, '2024-02-26', '2024-03-25', 29],
    'year boundary' => [2027, 1, '2026-12-26', '2027-01-25', 31],
]);

it('applies search employment type and historical unit filters to export projection', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $match = recap2dEmployee([
        'employee_number' => 'NIP-EXPORT-MATCH',
        'name' => 'Nama Export Cocok',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $wrongType = recap2dEmployee([
        'employee_number' => 'NIP-EXPORT-STAFF',
        'name' => 'Nama Export Cocok Staff',
        'employment_type' => EmploymentType::Staff,
    ]);
    $wrongUnit = recap2dEmployee([
        'employee_number' => 'NIP-EXPORT-SMP',
        'name' => 'Nama Export Cocok SMP',
        'employment_type' => EmploymentType::Teacher,
    ]);
    recap2dAssignUnit($match, $sd, '2026-11-26', '2026-12-10');
    recap2dAssignUnit($match, $smp, '2026-12-10');
    recap2dAssignUnit($wrongType, $sd);
    recap2dAssignUnit($wrongUnit, $smp);

    $projection = app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        2026,
        12,
        $sd->id,
        'NIP-EXPORT-MATCH',
        EmploymentType::Teacher,
    );
    $rows = recap2dExportRows($projection);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['employee']['id'])->toBe($match->id)
        ->and($rows->first()['primary_unit']['id'])->toBe($smp->id)
        ->and($rows->first()['unit_changed_in_period'])->toBeTrue();
});

it('classifies Satpam only from the assignment effective on the period end', function () {
    $generalGroup = AttendanceGroup::factory()->create(['code' => 'guru']);
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $movedToSatpam = recap2dEmployee(['name' => 'Pindah ke Satpam']);
    $movedFromSatpam = recap2dEmployee(['name' => 'Pindah dari Satpam', 'position' => 'Satpam']);
    $withoutAssignment = recap2dEmployee(['name' => 'Satpam Tanpa Assignment', 'position' => 'Satpam']);

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedToSatpam->id,
        'attendance_group_id' => $generalGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-25',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedToSatpam->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-12-25',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedFromSatpam->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-25',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedFromSatpam->id,
        'attendance_group_id' => $generalGroup->id,
        'effective_from' => '2026-12-25',
    ]);

    $rows = recap2dExportRows(app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        2026,
        12,
    ))->keyBy('employee.id');

    expect($rows[$movedToSatpam->id]['is_satpam'])->toBeTrue()
        ->and($rows[$movedToSatpam->id]['export_category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_SECURITY)
        ->and($rows[$movedFromSatpam->id]['is_satpam'])->toBeFalse()
        ->and($rows[$movedFromSatpam->id]['cells']['2026-12-01']['indicator'])->toBe('?')
        ->and($rows[$movedFromSatpam->id]['total_alfa'])->toBe(0)
        ->and($rows[$withoutAssignment->id]['is_satpam'])->toBeFalse()
        ->and($rows[$withoutAssignment->id]['export_category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_GENERAL);
});

it('keeps every ordered session including extra sessions overnight and missing checkout', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = recap2dEmployee();
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-01-01',
    ]);
    $shifts = collect([
        ['code' => 'PAGI', 'start_time' => '07:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'SORE', 'start_time' => '13:00:00', 'end_time' => '18:00:00', 'ends_next_day' => false],
        ['code' => 'MALAM', 'start_time' => '23:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create([
        ...$attributes,
        'school_unit_id' => $unit->id,
    ]));
    $attendances = collect([
        ['shift' => $shifts[2], 'in' => '2026-12-25 22:55:00', 'out' => '2026-12-26 07:02:00'],
        ['shift' => $shifts[0], 'in' => '2026-12-25 06:55:00', 'out' => '2026-12-25 12:02:00'],
        ['shift' => $shifts[1], 'in' => '2026-12-25 12:55:00', 'out' => null],
    ])->map(fn (array $session): EmployeeAttendance => EmployeeAttendance::factory()
        ->selectedShift($session['shift'], '2026-12-25')
        ->create([
            'employee_id' => $employee->id,
            'check_in_at' => $session['in'],
            'check_out_at' => $session['out'],
        ]));
    $nonSatpam = recap2dEmployee(['name' => 'Non Satpam Multi Sesi']);
    collect([$shifts[0], $shifts[1]])->each(fn (WorkShift $sessionShift): EmployeeAttendance => EmployeeAttendance::factory()
        ->selectedShift($sessionShift, '2026-12-25')
        ->create([
            'employee_id' => $nonSatpam->id,
            'check_in_at' => '2026-12-25 '.$sessionShift->start_time,
            'check_out_at' => '2026-12-25 '.$sessionShift->end_time,
        ]));

    $rows = recap2dExportRows(app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        2026,
        12,
    ))->keyBy('employee.id');
    $row = $rows[$employee->id];
    $cell = $row['cells']['2026-12-25'];

    expect($cell['sessions'])->toHaveCount(3)
        ->and($cell['session_count'])->toBe(3)
        ->and($cell['has_missing_checkout'])->toBeTrue()
        ->and(collect($cell['sessions'])->pluck('id')->all())->toBe([
            $attendances[1]->id,
            $attendances[2]->id,
            $attendances[0]->id,
        ])
        ->and($cell['sessions'][1]['check_out_at'])->toBeNull()
        ->and($cell['sessions'][2]['work_date'])->toBe('2026-12-25')
        ->and($cell['sessions'][2]['check_out_at'])->toContain('2026-12-26T07:02:00')
        ->and($cell['sessions'][2]['shift']['code'])->toBe('MALAM')
        ->and($cell['sessions'][2]['unit']['code'])->toBe('SD')
        ->and($rows[$nonSatpam->id]['export_category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_GENERAL)
        ->and($rows[$nonSatpam->id]['cells']['2026-12-25']['sessions'])->toHaveCount(2);
});

it('calculates canonical daily totals without counting sessions or provisional statuses', function () {
    $employee = recap2dEmployee();
    $shift = WorkShift::factory()->create();
    recap2dSchedule($employee, $shift, 7, true);
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
    ]);
    foreach ([
        '2026-12-07' => AdministrativeAttendanceStatus::Present,
        '2026-12-08' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-09' => AdministrativeAttendanceStatus::Sick,
        '2026-12-10' => AdministrativeAttendanceStatus::Absent,
    ] as $date => $status) {
        EmployeeAttendanceDailyDecision::query()->create([
            'employee_id' => $employee->id,
            'work_date' => $date,
            'administrative_status' => $status,
            'reason' => 'Keputusan final export.',
        ]);
    }
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-08',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-08'),
        'scheduled_start_at' => '2026-12-08 07:00:00',
        'scheduled_end_at' => '2026-12-08 15:00:00',
        'check_in_at' => '2026-12-08 06:55:00',
        'check_out_at' => '2026-12-08 15:05:00',
    ]);
    app(AttendanceCorrectionService::class)->saveSessionCorrection(
        recap2dActor(),
        $employee,
        '2026-12-06',
        $attendance->occurrence_key,
        AdministrativeAttendanceStatus::Absent,
        'Koreksi sesi tidak mengubah status harian.',
        null,
    );

    $row = recap2dExportRows(app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        2026,
        12,
    ))->firstWhere('employee.id', $employee->id);

    expect($row['total_hadir'])->toBe(2)
        ->and($row['total_izin'])->toBe(1)
        ->and($row['total_sakit'])->toBe(1)
        ->and($row['total_alfa'])->toBe(1)
        ->and($row['cells']['2026-12-06']['indicator'])->toBe('H')
        ->and($row['cells']['2026-12-06']['has_missing_checkout'])->toBeTrue()
        ->and($row['cells']['2026-12-08']['indicator'])->toBe('I')
        ->and($row['cells']['2026-12-08']['sessions'])->toHaveCount(1)
        ->and($row['cells']['2026-12-09']['indicator'])->toBe('S')
        ->and($row['cells']['2026-12-10']['indicator'])->toBe('A')
        ->and($row['cells']['2026-12-13']['indicator'])->toBe('B')
        ->and($row['cells']['2026-12-14']['indicator'])->toBe('—');
});

it('authorizes export projection before capturing employee data and preserves TU scope', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $sdEmployee = recap2dEmployee(['name' => 'Export SD']);
    $smpEmployee = recap2dEmployee(['name' => 'Export SMP']);
    recap2dAssignUnit($sdEmployee, $sd);
    recap2dAssignUnit($smpEmployee, $smp);
    $service = app(AttendanceRecapService::class);
    $tuActor = recap2dActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    $tuProjection = $service->exportProjection($tuActor, 2026, 12);

    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN] as $role) {
        expect($service->exportProjection(recap2dActor($role), 2026, 12)['employee_count'])->toBe(2);
    }

    expect(recap2dExportRows($tuProjection)->pluck('employee.id')->all())->toBe([$sdEmployee->id])
        ->and($tuProjection['filter_unit']['id'])->toBe($sd->id)
        ->and($tuProjection['all_units'])->toBeFalse()
        ->and(fn () => $service->exportProjection($tuActor, 2026, 12, $smp->id))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->exportProjection(recap2dActor(User::ROLE_EMPLOYEE), 2026, 12))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->exportProjection(recap2dActor(User::ROLE_ADMIN), 2026, 12))
        ->toThrow(AuthorizationException::class);
});

it('projects historical inactive employees without writing or mutating source data', function () {
    $employee = recap2dEmployee([
        'is_active' => false,
        'ended_at' => '2026-12-05',
    ]);
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
        'check_in_at' => '2026-12-01 06:55:00',
        'check_out_at' => '2026-12-01 15:05:00',
    ]);
    $actor = recap2dActor();
    $original = collect($attendance->getRawOriginal())->sortKeys()->all();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $rows = recap2dExportRows(app(AttendanceRecapService::class)->exportProjection(
        $actor,
        2026,
        12,
        chunkSize: 1,
    ));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($rows->pluck('employee.id'))->toContain($employee->id)
        ->and(collect($attendance->fresh()->getRawOriginal())->sortKeys()->all())->toBe($original)
        ->and(collect($queries)->pluck('query')->filter(
            fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
        ))->toBeEmpty();
});

it('captures ordered IDs once while each export chunk reads the latest projection data', function () {
    CarbonImmutable::setTestNow('2026-11-01 08:00:00 Asia/Jakarta');
    $olderEmployee = recap2dEmployee(['name' => 'Pegawai Lama']);
    CarbonImmutable::setTestNow('2026-11-02 08:00:00 Asia/Jakarta');
    $newerEmployee = recap2dEmployee(['name' => 'Pegawai Baru']);
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
    $projection = app(AttendanceRecapService::class)->exportProjection(
        recap2dActor(),
        2026,
        12,
        chunkSize: 1,
    );
    $chunks = $projection['chunks'];
    $firstChunk = $chunks->current();

    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $olderEmployee->id,
        'work_date' => '2026-12-08',
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Diubah setelah ID export ditangkap.',
    ]);
    $notCaptured = recap2dEmployee(['name' => 'Pegawai Setelah Capture']);
    $chunks->next();
    $secondChunk = $chunks->current();

    expect($projection['employee_count'])->toBe(2)
        ->and($firstChunk[0]['employee']['id'])->toBe($newerEmployee->id)
        ->and($secondChunk[0]['employee']['id'])->toBe($olderEmployee->id)
        ->and($secondChunk[0]['cells']['2026-12-08']['indicator'])->toBe('I')
        ->and(collect([$firstChunk, $secondChunk])->flatten(1)->pluck('employee.id'))
        ->not->toContain($notCaptured->id);
});

it('keeps chunked export queries bounded independently of period day count', function () {
    Employee::factory()->count(10)->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ]);
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    DB::flushQueryLog();
    DB::enableQueryLog();
    recap2dExportRows($service->exportProjection($actor, 2026, 12, chunkSize: 5));
    $decemberQueries = DB::getQueryLog();
    DB::flushQueryLog();
    recap2dExportRows($service->exportProjection($actor, 2026, 3, chunkSize: 5));
    $marchQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($decemberQueries))->toBeLessThanOrEqual(85)
        ->and(count($marchQueries))->toBe(count($decemberQueries));
});

it('paginates general and security categories independently before projection', function () {
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $generalEmployees = collect(range(1, 17))->map(function (int $index): Employee {
        CarbonImmutable::setTestNow("2026-10-{$index} 08:00:00 Asia/Jakarta");

        return recap2dEmployee(['name' => 'General '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)]);
    });
    $securityEmployees = collect(range(1, 16))->map(function (int $index) use ($satpamGroup): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 08:00:00 Asia/Jakarta");
        $employee = recap2dEmployee(['name' => 'Security '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)]);
        EmployeeAttendanceGroupAssignment::factory()->create([
            'employee_id' => $employee->id,
            'attendance_group_id' => $satpamGroup->id,
            'effective_from' => '2026-01-01',
        ]);

        return $employee;
    });
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    $general = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        perPage: 15,
        page: 2,
    );
    $security = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        perPage: 15,
        page: 2,
    );

    expect($general['category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_GENERAL)
        ->and($general['employee_count'])->toBe(17)
        ->and($general['employees']->total())->toBe(17)
        ->and($general['employees']->firstItem())->toBe(16)
        ->and($general['employees']->items())->toHaveCount(2)
        ->and($general['employees']->items()[0]['employee']['id'])->toBe($generalEmployees[1]->id)
        ->and($security['category'])->toBe(AttendanceRecapService::EXPORT_CATEGORY_SECURITY)
        ->and($security['employee_count'])->toBe(16)
        ->and($security['employees']->total())->toBe(16)
        ->and($security['employees']->firstItem())->toBe(16)
        ->and($security['employees']->items())->toHaveCount(1)
        ->and($security['employees']->items()[0]['employee']['id'])->toBe($securityEmployees->first()->id);
});

it('classifies report categories from the Satpam assignment active exactly at period end', function () {
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $generalGroup = AttendanceGroup::factory()->create(['code' => 'guru']);
    $startsAtEnd = recap2dEmployee(['name' => 'Mulai Satpam Tepat Akhir']);
    $endsAtEnd = recap2dEmployee(['name' => 'Selesai Satpam Tepat Akhir']);
    $movedMidPeriod = recap2dEmployee(['name' => 'Pindah Tengah Periode']);
    $withoutAssignment = recap2dEmployee(['name' => 'Tanpa Kelompok']);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $startsAtEnd->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-12-25',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $endsAtEnd->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-25',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedMidPeriod->id,
        'attendance_group_id' => $satpamGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-10',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $movedMidPeriod->id,
        'attendance_group_id' => $generalGroup->id,
        'effective_from' => '2026-12-10',
    ]);
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    $generalIds = collect($service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    )['employees']->items())->pluck('employee.id');
    $securityIds = collect($service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
    )['employees']->items())->pluck('employee.id');

    expect($securityIds)->toContain($startsAtEnd->id)
        ->and($securityIds)->not->toContain($endsAtEnd->id, $movedMidPeriod->id, $withoutAssignment->id)
        ->and($generalIds)->toContain($endsAtEnd->id, $movedMidPeriod->id, $withoutAssignment->id)
        ->and($generalIds)->not->toContain($startsAtEnd->id);
});

it('applies shared historical unit search employment and employment-period filters to category reports', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $matchByNumber = recap2dEmployee([
        'employee_number' => 'NIP-CATEGORY-MATCH',
        'name' => 'Guru Historis',
        'employment_type' => EmploymentType::Teacher,
        'ended_at' => '2026-11-30',
    ]);
    $wrongType = recap2dEmployee([
        'employee_number' => 'NIP-CATEGORY-MATCH-STAFF',
        'employment_type' => EmploymentType::Staff,
    ]);
    $wrongUnit = recap2dEmployee([
        'employee_number' => 'NIP-CATEGORY-MATCH-SMP',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $outsideEmployment = recap2dEmployee([
        'employee_number' => 'NIP-CATEGORY-MATCH-OLD',
        'employment_type' => EmploymentType::Teacher,
        'ended_at' => '2026-11-25',
    ]);
    recap2dAssignUnit($matchByNumber, $sd, '2025-01-01', '2026-12-01');
    recap2dAssignUnit($wrongType, $sd);
    recap2dAssignUnit($wrongUnit, $smp);
    recap2dAssignUnit($outsideEmployment, $sd);

    $report = app(AttendanceRecapService::class)->reportForCategory(
        recap2dActor(),
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        $sd->id,
        'NIP-CATEGORY-MATCH',
        EmploymentType::Teacher,
    );

    expect($report['employee_count'])->toBe(1)
        ->and($report['employees']->items()[0]['employee']['id'])->toBe($matchByNumber->id)
        ->and($report['filter_unit']['id'])->toBe($sd->id)
        ->and($report['all_units'])->toBeFalse();
});

it('enforces authorization and TU unit scope for category reports', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $sdEmployee = recap2dEmployee(['name' => 'Category SD']);
    $smpEmployee = recap2dEmployee(['name' => 'Category SMP']);
    recap2dAssignUnit($sdEmployee, $sd);
    recap2dAssignUnit($smpEmployee, $smp);
    $service = app(AttendanceRecapService::class);
    $tuActor = recap2dActor(User::ROLE_TU_UNIT, SchoolLevel::SD);
    $staffingAdmin = recap2dActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $inactiveSuperAdmin = User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'is_active' => false,
    ]);
    $tuReport = $service->reportForCategory(
        $tuActor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    );

    expect(collect($tuReport['employees']->items())->pluck('employee.id')->all())->toBe([$sdEmployee->id])
        ->and($tuReport['filter_unit']['id'])->toBe($sd->id)
        ->and($service->reportForCategory(
            $staffingAdmin,
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        )['employee_count'])->toBe(2)
        ->and(fn () => $service->reportForCategory(
            $tuActor,
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
            $smp->id,
        ))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->reportForCategory(
            recap2dActor(User::ROLE_EMPLOYEE),
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        ))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->reportForCategory(
            recap2dActor(User::ROLE_ADMIN),
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        ))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->reportForCategory(
            $inactiveSuperAdmin,
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
        ))->toThrow(AuthorizationException::class);
});

it('rejects invalid category and non-positive explicit pagination', function () {
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();

    expect(fn () => $service->reportForCategory($actor, 2026, 12, 'security'))
        ->toThrow(InvalidArgumentException::class, 'Kategori laporan absensi tidak valid.')
        ->and(fn () => $service->reportForCategory(
            $actor,
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
            perPage: 0,
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->reportForCategory(
            $actor,
            2026,
            12,
            AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
            page: 0,
        ))->toThrow(InvalidArgumentException::class);
});

it('calculates stable category session slots from every filtered work date without truncating sessions', function () {
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $shifts = collect([
        ['code' => 'PAGI-SLOT', 'start_time' => '07:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'SORE-SLOT', 'start_time' => '13:00:00', 'end_time' => '18:00:00', 'ends_next_day' => false],
        ['code' => 'MALAM-SLOT', 'start_time' => '23:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create($attributes));
    $general = recap2dEmployee(['name' => 'General Dua Sesi']);
    foreach ($shifts->take(2) as $shift) {
        EmployeeAttendance::factory()->selectedShift($shift, '2026-12-05')->create([
            'employee_id' => $general->id,
            'check_in_at' => null,
            'check_out_at' => null,
        ]);
    }
    $securityEmployees = collect(range(1, 16))->map(function (int $index) use ($satpamGroup): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 08:00:00 Asia/Jakarta");
        $employee = recap2dEmployee(['name' => 'Satpam Slot '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)]);
        EmployeeAttendanceGroupAssignment::factory()->create([
            'employee_id' => $employee->id,
            'attendance_group_id' => $satpamGroup->id,
            'effective_from' => '2026-01-01',
        ]);

        return $employee;
    });
    $oldestSecurity = $securityEmployees->first();
    foreach ($shifts as $index => $shift) {
        EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
            'employee_id' => $oldestSecurity->id,
            'check_in_at' => $index === 1 ? null : "2026-12-25 {$shift->start_time}",
            'check_out_at' => $index === 0 ? null : ($shift->ends_next_day
                ? '2026-12-26 07:00:00'
                : "2026-12-25 {$shift->end_time}"),
        ]);
    }
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();
    $generalReport = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    );
    $securityPageOne = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        page: 1,
    );
    $securityPageTwo = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        page: 2,
    );
    $securityCell = $securityPageTwo['employees']->items()[0]['cells']['2026-12-25'];

    expect($generalReport['session_slot_count'])->toBe(2)
        ->and($generalReport['employees']->items()[0]['cells']['2026-12-05']['sessions'])->toHaveCount(2)
        ->and($securityPageOne['session_slot_count'])->toBe(3)
        ->and($securityPageTwo['session_slot_count'])->toBe(3)
        ->and($securityCell['sessions'])->toHaveCount(3)
        ->and($securityCell['has_missing_checkout'])->toBeTrue()
        ->and($securityCell['sessions'][2]['work_date'])->toBe('2026-12-25')
        ->and($securityCell['sessions'][2]['check_out_at'])->toContain('2026-12-26T07:00:00');
});

it('returns minimum session slots for empty and single-session categories', function () {
    $general = recap2dEmployee();
    EmployeeAttendance::factory()->create([
        'employee_id' => $general->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
    ]);
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();
    $generalReport = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    );
    $emptySecurityReport = $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
    );

    expect($generalReport['session_slot_count'])->toBe(1)
        ->and($emptySecurityReport['session_slot_count'])->toBe(2)
        ->and($emptySecurityReport['employee_count'])->toBe(0)
        ->and($emptySecurityReport['employees']->items())->toBe([]);
});

it('reuses canonical final indicators totals and raw sessions in category reports', function () {
    $employee = recap2dEmployee();
    $shift = WorkShift::factory()->create();
    recap2dSchedule($employee, $shift, 7, true);
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
    ]);
    foreach ([
        '2026-12-07' => AdministrativeAttendanceStatus::Present,
        '2026-12-08' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-09' => AdministrativeAttendanceStatus::Sick,
        '2026-12-10' => AdministrativeAttendanceStatus::Absent,
    ] as $date => $status) {
        EmployeeAttendanceDailyDecision::query()->create([
            'employee_id' => $employee->id,
            'work_date' => $date,
            'administrative_status' => $status,
            'reason' => 'Keputusan final laporan kategori.',
        ]);
    }

    $row = app(AttendanceRecapService::class)->reportForCategory(
        recap2dActor(),
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    )['employees']->items()[0];

    expect($row['total_hadir'])->toBe(2)
        ->and($row['total_izin'])->toBe(1)
        ->and($row['total_sakit'])->toBe(1)
        ->and($row['total_alfa'])->toBe(1)
        ->and($row['cells']['2026-12-06']['indicator'])->toBe('H')
        ->and($row['cells']['2026-12-06']['has_missing_checkout'])->toBeTrue()
        ->and($row['cells']['2026-12-07']['indicator'])->toBe('H')
        ->and($row['cells']['2026-12-07']['sessions'])->toBe([])
        ->and($row['cells']['2026-12-08']['indicator'])->toBe('I')
        ->and($row['cells']['2026-12-09']['indicator'])->toBe('S')
        ->and($row['cells']['2026-12-10']['indicator'])->toBe('A')
        ->and($row['cells']['2026-12-13']['indicator'])->toBe('B')
        ->and($row['cells']['2026-12-14']['indicator'])->toBe('—');
});

it('keeps category report queries bounded and performs no database writes', function () {
    Employee::factory()->count(5)->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ]);
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $service->reportForCategory(
        $actor,
        2026,
        12,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    );
    $decemberQueries = DB::getQueryLog();
    DB::flushQueryLog();
    $service->reportForCategory(
        $actor,
        2026,
        3,
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
    );
    $marchQueries = DB::getQueryLog();
    DB::disableQueryLog();
    $writeQueries = collect([...$decemberQueries, ...$marchQueries])->pluck('query')->filter(
        fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
    );

    expect(count($decemberQueries))->toBe(13)
        ->and(count($marchQueries))->toBe(count($decemberQueries))
        ->and($writeQueries)->toBeEmpty();
});

it('keeps recap projection queries constant as the active page grows', function () {
    $queryCounts = collect([1, 5, 15, 30])->mapWithKeys(function (int $count): array {
        $prefix = 'RECAP-BATCH-'.$count.'-';
        Employee::factory()->count($count)->sequence(
            fn ($sequence): array => [
                'employee_number' => $prefix.str_pad((string) ($sequence->index + 1), 2, '0', STR_PAD_LEFT),
                'name' => $prefix.str_pad((string) ($sequence->index + 1), 2, '0', STR_PAD_LEFT),
                'joined_at' => '2025-01-01',
                'ended_at' => null,
            ],
        )->create();
        $service = app(AttendanceRecapService::class);
        $actor = recap2dActor();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $report = $service->report($actor, 2026, 12, search: $prefix);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$count => [
            'queries' => count($queries),
            'projected' => $report['employees']->count(),
            'writes' => collect($queries)->pluck('query')->filter(
                fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
            )->count(),
        ]];
    });

    expect($queryCounts->pluck('queries')->all())->toBe([12, 12, 12, 12])
        ->and($queryCounts->pluck('projected')->all())->toBe([1, 5, 15, 15])
        ->and($queryCounts->pluck('writes')->all())->toBe([0, 0, 0, 0]);
});

it('keeps existing report and export projection contracts backward compatible', function () {
    $employee = recap2dEmployee();
    $service = app(AttendanceRecapService::class);
    $actor = recap2dActor();
    $report = $service->report($actor, 2026, 12);
    $projection = $service->exportProjection($actor, 2026, 12, chunkSize: 1);

    expect($report)->toHaveKeys(['period', 'filter_unit', 'all_units', 'employees'])
        ->and($report['employees']->items()[0]['employee']['id'])->toBe($employee->id)
        ->and($report['employees']->items()[0])->toHaveKeys([
            'report_total_hadir',
            'report_total_izin',
            'report_total_sakit',
            'report_total_alfa',
        ])
        ->and($projection)->toHaveKeys(['period', 'filter_unit', 'all_units', 'employee_count', 'chunks'])
        ->and(recap2dExportRows($projection)->first()['employee']['id'])->toBe($employee->id)
        ->and(recap2dExportRows($service->exportProjection($actor, 2026, 12, chunkSize: 1))->first())
        ->toHaveKeys([
            'report_total_hadir',
            'report_total_izin',
            'report_total_sakit',
            'report_total_alfa',
        ]);
});

it('projects late attendance from immutable snapshots after corrections and aggregates by day or Satpam session', function () {
    $general = recap2dEmployee(['name' => 'Guru Late Projection']);

    foreach ([
        ['2026-12-01', '07:09:00', 10],
        ['2026-12-02', '07:10:00', 10],
        ['2026-12-03', '07:11:00', 10],
        ['2026-12-04', '07:01:00', 0],
    ] as [$date, $checkIn, $tolerance]) {
        EmployeeAttendance::factory()->create([
            'employee_id' => $general->id,
            'work_date' => $date,
            'occurrence_key' => EmployeeAttendance::regularOccurrenceKey($date),
            'scheduled_start_at' => "{$date} 07:00:00",
            'scheduled_end_at' => "{$date} 16:00:00",
            'late_tolerance_minutes' => $tolerance,
            'check_in_at' => "{$date} {$checkIn}",
            'check_out_at' => $date === '2026-12-03' ? null : "{$date} 16:00:00",
        ]);
    }

    $firstGeneralShift = WorkShift::factory()->create([
        'code' => 'GENERAL-LATE-1',
        'start_time' => '08:00:00',
        'end_time' => '10:00:00',
        'late_tolerance_minutes' => 0,
    ]);
    $secondGeneralShift = WorkShift::factory()->create([
        'code' => 'GENERAL-LATE-2',
        'start_time' => '11:00:00',
        'end_time' => '13:00:00',
        'late_tolerance_minutes' => 0,
    ]);
    EmployeeAttendance::factory()->selectedShift($firstGeneralShift, '2026-12-05')->create([
        'employee_id' => $general->id,
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-05 08:01:00',
        'check_out_at' => '2026-12-05 10:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($secondGeneralShift, '2026-12-05')->create([
        'employee_id' => $general->id,
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-05 11:01:00',
        'check_out_at' => '2026-12-05 13:00:00',
    ]);

    $correctedAttendance = EmployeeAttendance::factory()->create([
        'employee_id' => $general->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 16:00:00',
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-06 07:01:00',
    ]);
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $general->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => $correctedAttendance->occurrence_key,
        'employee_attendance_id' => $correctedAttendance->id,
        'attendance_source' => AttendanceSource::RegularSchedule,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => AdministrativeAttendanceStatus::Sick,
        'reason' => 'Koreksi final tidak telat.',
        'scheduled_start_at' => $correctedAttendance->scheduled_start_at,
        'scheduled_end_at' => $correctedAttendance->scheduled_end_at,
    ]);
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $general->id,
        'work_date' => '2026-12-07',
        'administrative_status' => AdministrativeAttendanceStatus::Present,
        'reason' => 'Hadir virtual tanpa check-in.',
    ]);

    $satpam = recap2dEmployee(['name' => 'Satpam Late Projection']);
    recap2dSatpam($satpam);
    $morning = WorkShift::factory()->create([
        'code' => 'SATPAM-LATE-PAGI',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    $overnight = WorkShift::factory()->overnight()->create([
        'code' => 'SATPAM-LATE-MALAM',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    recap2dSession($satpam, $morning, '2026-12-08', '2026-12-08 07:16:00', '2026-12-08 15:00:00');
    $correctedSatpam = recap2dSession($satpam, $overnight, '2026-12-08', '2026-12-08 23:16:00', '2026-12-09 07:00:00');
    recap2dSessionCorrection($satpam, $overnight, '2026-12-08', AdministrativeAttendanceStatus::Permitted, $correctedSatpam);
    recap2dSession($satpam, $morning, '2026-12-09', '2026-12-09 07:16:00');
    recap2dSession($satpam, $overnight, '2026-12-09', '2026-12-09 23:16:00', '2026-12-10 07:00:00');
    $morning->update(['late_tolerance_minutes' => 60]);
    $overnight->update(['late_tolerance_minutes' => 60]);

    $rows = collect(app(AttendanceRecapService::class)->report(recap2dActor(), 2026, 12)['employees']->items());
    $generalRow = $rows->firstWhere('employee.id', $general->id);
    $satpamRow = $rows->firstWhere('employee.id', $satpam->id);

    expect(collect(['2026-12-01', '2026-12-02'])->map(fn (string $date): bool => $generalRow['cells'][$date]['is_late'])->all())
        ->toBe([false, false])
        ->and($generalRow['cells']['2026-12-03']['is_late'])->toBeTrue()
        ->and($generalRow['cells']['2026-12-03']['has_missing_checkout'])->toBeTrue()
        ->and($generalRow['cells']['2026-12-04']['is_late'])->toBeTrue()
        ->and(collect($generalRow['cells']['2026-12-05']['report_session_entries'])->where('is_late', true))->toHaveCount(2)
        ->and($generalRow['cells']['2026-12-06']['is_late'])->toBeFalse()
        ->and($generalRow['cells']['2026-12-07']['is_late'])->toBeFalse()
        ->and($generalRow['report_total_late'])->toBe(3)
        ->and($satpamRow['cells']['2026-12-08']['is_late'])->toBeTrue()
        ->and(collect($satpamRow['cells']['2026-12-08']['report_session_entries'])->pluck('is_late')->all())->toBe([true, false])
        ->and(collect($satpamRow['cells']['2026-12-09']['report_session_entries'])->where('is_late', true))->toHaveCount(2)
        ->and($satpamRow['report_total_late'])->toBe(3)
        ->and($satpamRow['report_total_hadir'])->toBe(3)
        ->and($satpamRow['report_total_izin'])->toBe(1);
});
