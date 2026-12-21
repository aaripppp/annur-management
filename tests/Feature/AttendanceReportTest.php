<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\AttendanceReport;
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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function attendanceReportUser(string $role, array $overrides = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    return $user;
}

function attendanceReportSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/** @return array{snapshot:string,updates:array<string,string>,calls:array<never>} */
function attendanceReportLivewirePayload(string $snapshot, array $updates = []): array
{
    return [
        'snapshot' => $snapshot,
        'updates' => $updates,
        'calls' => [],
    ];
}

function attendanceReportEmployee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $attributes));
}

function attendanceReportAssignUnit(Employee $employee, SchoolUnit $unit): EmployeeUnit
{
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
}

function attendanceReportAssignSecurity(Employee $employee, AttendanceGroup $group): void
{
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
}

function attendanceReportDecision(
    Employee $employee,
    string $date,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $date,
        'administrative_status' => $status,
        'reason' => 'Keputusan final untuk pengujian laporan.',
    ]);
}

function attendanceReportCorrection(
    Employee $employee,
    EmployeeAttendance $attendance,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $attendance->work_shift_id,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => 'Koreksi sesi untuk pengujian laporan website.',
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
    ]);
}

function attendanceReportVirtualCorrection(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
        'administrative_status' => $status,
        'reason' => 'Koreksi virtual untuk pengujian laporan website.',
        'scheduled_start_at' => "{$workDate} {$shift->start_time}",
        'scheduled_end_at' => "{$workDate} {$shift->end_time}",
    ]);
}

function attendanceReportElement(string $html, string $testId): string
{
    preg_match('/<(?<tag>[a-z0-9]+)[^>]*data-testid="'.preg_quote($testId, '/').'"[^>]*>.*?<\/\k<tag>>/is', $html, $matches);

    return $matches[0] ?? '';
}

/**
 * @return list<string>
 */
function attendanceReportCellTimes(string $html, string $testId): array
{
    preg_match_all(
        '/data-testid="'.preg_quote($testId, '/').'-time-(\d+)"[^>]*>\s*([^<]*)<\/span>/i',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    usort($matches, fn (array $left, array $right): int => (int) $left[1] <=> (int) $right[1]);

    return array_map(
        fn (array $match): string => trim(html_entity_decode($match[2], ENT_QUOTES)),
        $matches,
    );
}

it('registers the attendance report route with its exact name and URL', function () {
    $route = Route::getRoutes()->getByName('attendance-report.index');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('kepegawaian/laporan-absensi')
        ->and(route('attendance-report.index', absolute: false))->toBe('/kepegawaian/laporan-absensi')
        ->and($route->getActionName())->toBe(AttendanceReport::class);
});

it('redirects guests to login from the attendance report', function () {
    $this->get(route('attendance-report.index'))->assertRedirect(route('login'));
});

it('allows every authorized active role to open the private read only foundation', function (string $role, ?SchoolLevel $level) {
    if ($level !== null) {
        SchoolUnit::factory()->create(['code' => $level->value]);
    }

    $response = $this->actingAs(attendanceReportUser($role, ['school_level' => $level]))
        ->get(route('attendance-report.index'))
        ->assertOk()
        ->assertSee('Laporan Absensi Pegawai')
        ->assertSee('Guru &amp; Staff', false)
        ->assertSee('Satpam')
        ->assertSeeHtml('data-testid="general-attendance-report-table"')
        ->assertSeeHtml('data-testid="security-attendance-report-table"')
        ->assertSee('Export Excel')
        ->assertSee(route('attendance-report.export'), false)
        ->assertDontSee('Koreksi Absensi');

    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY');
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, null],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD],
]);

it('rejects unauthorized and inactive users from the attendance report', function (string $role, bool $isActive, string $outcome) {
    $response = $this->actingAs(attendanceReportUser($role, ['is_active' => $isActive]))
        ->get(route('attendance-report.index'));

    if ($outcome === 'employee-home') {
        $response->assertRedirect(route('employee.home'));

        return;
    }

    if ($outcome === 'login') {
        $response->assertRedirect(route('login'));

        return;
    }

    $response->assertForbidden();
})->with([
    'employee' => [User::ROLE_EMPLOYEE, true, 'employee-home'],
    'ordinary admin' => [User::ROLE_ADMIN, true, 'forbidden'],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false, 'login'],
]);

it('uses the verified attendance-report alias for real allowed Livewire update requests', function (string $role, ?SchoolLevel $level) {
    if ($level !== null) {
        SchoolUnit::factory()->create(['code' => $level->value]);
    }

    $user = attendanceReportUser($role, ['school_level' => $level]);
    $page = $this->actingAs($user)->get(route('attendance-report.index'))->assertOk();
    $snapshot = attendanceReportSnapshot($page->getContent());
    $decodedSnapshot = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);

    expect($decodedSnapshot['memo']['name'])->toBe('attendance-report');

    $this->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [attendanceReportLivewirePayload($snapshot, ['search' => 'Pegawai'])],
        ])->assertOk();
})->with([
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD],
]);

it('keeps TU unit filtering locked to the service authorized unit', function () {
    $sd = SchoolUnit::factory()->create(['code' => SchoolLevel::SD->value]);
    $smp = SchoolUnit::factory()->create(['code' => SchoolLevel::SMP->value]);
    $actor = attendanceReportUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    Livewire::actingAs($actor)
        ->test(AttendanceReport::class)
        ->assertSet('unitFilter', (string) $sd->id)
        ->assertSee($sd->name)
        ->assertDontSee($smp->name)
        ->set('unitFilter', (string) $smp->id)
        ->assertForbidden();
});

it('initializes and validates the shared report filter state', function () {
    $actor = attendanceReportUser(User::ROLE_SUPER_ADMIN);

    Livewire::actingAs($actor)
        ->test(AttendanceReport::class)
        ->assertSet('periodMonth', '2026-12')
        ->assertSet('unitFilter', '')
        ->assertSet('employmentTypeFilter', '')
        ->assertSet('search', '')
        ->assertSee('26 Nov 2026 – 25 Des 2026')
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->assertHasNoErrors()
        ->set('employmentTypeFilter', 'security')
        ->assertHasErrors(['employmentTypeFilter']);

    Livewire::actingAs($actor)
        ->test(AttendanceReport::class)
        ->set('periodMonth', '2026-13')
        ->assertHasErrors(['periodMonth']);
});

it('keeps both page states independent and resets both after every shared filter changes', function () {
    $unit = SchoolUnit::factory()->create();
    $component = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->set('generalPage', 3)
        ->assertSet('generalPage', 3)
        ->assertSet('securityPage', 1)
        ->set('securityPage', 4)
        ->assertSet('generalPage', 3)
        ->assertSet('securityPage', 4);

    foreach ([
        'search' => 'Nama Pegawai',
        'employmentTypeFilter' => EmploymentType::Staff->value,
        'unitFilter' => (string) $unit->id,
        'periodMonth' => '2027-01',
    ] as $filter => $value) {
        $component
            ->set('generalPage', 3)
            ->set('securityPage', 4)
            ->set($filter, $value)
            ->assertSet('generalPage', 1)
            ->assertSet('securityPage', 1);
    }
});

it('renders one active attendance report sidebar link for every authorized role', function (string $role, ?SchoolLevel $level) {
    if ($level !== null) {
        SchoolUnit::factory()->create(['code' => $level->value]);
    }

    $response = $this->actingAs(attendanceReportUser($role, ['school_level' => $level]))
        ->get(route('attendance-report.index'))
        ->assertOk()
        ->assertSee('href="'.route('attendance-report.index').'"', false)
        ->assertSee('Laporan Absensi');
    $activeAnchor = 'class="bg-secondary-container text-on-secondary-container font-bold flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="'.route('attendance-report.index').'"';

    expect(substr_count($response->getContent(), 'href="'.route('attendance-report.index').'"'))->toBe(1)
        ->and($response->getContent())->toContain($activeAnchor)
        ->and($response->getContent())->toContain('x-data="sidebarMenu(\'staffing\', true)"');
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, null],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD],
]);

it('does not expose the attendance report sidebar link to unauthorized roles', function (string $role) {
    $user = attendanceReportUser($role);
    $routeName = $role === User::ROLE_EMPLOYEE ? 'employee.home' : 'dashboard';

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertOk()
        ->assertDontSee('href="'.route('attendance-report.index').'"', false);
})->with([
    'ordinary admin' => [User::ROLE_ADMIN],
    'employee' => [User::ROLE_EMPLOYEE],
]);

it('does not write to the database while rendering the report foundation', function () {
    SchoolUnit::factory()->create();
    $actor = attendanceReportUser(User::ROLE_SUPER_ADMIN);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($actor)->get(route('attendance-report.index'))->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(collect($queries)->pluck('query')->filter(
        fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
    ))->toBeEmpty();
});

it('renders both category tables vertically with one column per date and independent scroll areas', function () {
    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect(substr_count($html, 'data-testid="general-attendance-report-table"'))->toBe(1)
        ->and(substr_count($html, 'data-testid="security-attendance-report-table"'))->toBe(1)
        ->and(strpos($html, 'data-testid="general-attendance-report-section"'))
        ->toBeLessThan(strpos($html, 'data-testid="security-attendance-report-section"'))
        ->and($html)->toContain('data-testid="general-attendance-report-scroll"')
        ->and($html)->toContain('data-testid="security-attendance-report-scroll"')
        ->and($html)->toContain('overflow-x-auto overscroll-x-contain')
        ->and($html)->toContain('class="min-w-max border-separate')
        ->and($html)->not->toContain('rowspan="2"')
        ->and($html)->not->toContain('-date-subheader-')
        ->and($html)->toContain('scope="col" data-testid="general-date-header-2026-11-26"')
        ->and($html)->toContain('scope="col" data-testid="general-date-header-2026-12-25"')
        ->and($html)->not->toContain('colspan="2" scope="colgroup"')
        ->and($html)->not->toContain('colspan="4" scope="colgroup"')
        ->and(substr_count($html, 'data-testid="general-date-header-'))->toBe(30)
        ->and(substr_count($html, 'data-testid="security-date-header-'))->toBe(30)
        ->and(substr_count($html, '<tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">'))->toBe(2)
        ->and($html)->toContain('data-testid="general-total-header-h"')
        ->and($html)->toContain('data-testid="general-total-header-i"')
        ->and($html)->toContain('data-testid="general-total-header-s"')
        ->and($html)->toContain('data-testid="general-total-header-a"')
        ->and($html)->not->toContain('>IN', '>OUT', 'category-tab', 'Pilih Kategori');
});

it('renders late cells session highlights total T and legends from the shared projection', function () {
    $general = attendanceReportEmployee(['name' => 'Guru Web Telat']);
    EmployeeAttendance::factory()->create([
        'employee_id' => $general->id,
        'work_date' => '2026-12-10',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-10'),
        'scheduled_start_at' => '2026-12-10 07:00:00',
        'scheduled_end_at' => '2026-12-10 16:00:00',
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-10 07:01:00',
        'check_out_at' => '2026-12-10 16:00:00',
    ]);

    $satpam = attendanceReportEmployee(['name' => 'Satpam Web Telat']);
    $group = AttendanceGroup::factory()->shift()->create([
        'code' => 'SATPAM',
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    attendanceReportAssignSecurity($satpam, $group);
    $onTimeShift = WorkShift::factory()->create(['code' => 'WEB-ONTIME', 'start_time' => '06:00:00', 'end_time' => '14:00:00']);
    $lateShift = WorkShift::factory()->create(['code' => 'WEB-LATE', 'start_time' => '16:00:00', 'end_time' => '22:00:00']);
    EmployeeAttendance::factory()->selectedShift($onTimeShift, '2026-12-10')->create([
        'employee_id' => $satpam->id,
        'check_in_at' => '2026-12-10 06:15:00',
        'check_out_at' => '2026-12-10 14:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($lateShift, '2026-12-10')->create([
        'employee_id' => $satpam->id,
        'check_in_at' => '2026-12-10 16:16:00',
        'check_out_at' => '2026-12-10 22:00:00',
    ]);

    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect(attendanceReportElement($html, "general-cell-{$general->id}-2026-12-10"))
        ->toContain('bg-[#FECDD3]', 'text-[#9F1239]', '07:01', '16:00')
        ->and(attendanceReportElement($html, "general-total-t-{$general->id}"))->toContain('>1</td>')
        ->and(attendanceReportElement($html, "security-cell-{$satpam->id}-2026-12-10-session-1"))->not->toContain('bg-[#FECDD3]')
        ->and(attendanceReportElement($html, "security-cell-{$satpam->id}-2026-12-10-session-2"))->toContain('bg-[#FECDD3]', 'text-[#9F1239]')
        ->and(attendanceReportElement($html, "security-total-t-{$satpam->id}"))->toContain('>1</td>')
        ->and($html)->toContain('general-total-header-t', 'security-total-header-t')
        ->and(substr_count($html, 'Merah: Hadir terlambat'))->toBe(2)
        ->and(substr_count($html, 'T:</strong> Total Telat'))->toBe(2);
});

it('renders every canonical session and final indicator without exposing times behind I S or A', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $general = attendanceReportEmployee([
        'name' => 'Guru Status Canonical',
        'employee_number' => 'NIP-STATUS-001',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendanceReportAssignUnit($general, $unit);
    $morning = WorkShift::factory()->create([
        'code' => 'REPORT-PAGI',
        'start_time' => '07:00:00',
        'end_time' => '12:00:00',
        'ends_next_day' => false,
    ]);
    $afternoon = WorkShift::factory()->create([
        'code' => 'REPORT-SORE',
        'start_time' => '13:00:00',
        'end_time' => '18:00:00',
        'ends_next_day' => false,
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-01')->create([
        'employee_id' => $general->id,
        'check_in_at' => '2026-12-01 06:55:00',
        'check_out_at' => '2026-12-01 12:05:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($afternoon, '2026-12-01')->create([
        'employee_id' => $general->id,
        'check_in_at' => null,
        'check_out_at' => '2026-12-01 18:03:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-02')->create([
        'employee_id' => $general->id,
        'check_in_at' => '2026-12-02 07:01:00',
        'check_out_at' => null,
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-04')->create([
        'employee_id' => $general->id,
        'check_in_at' => '2026-12-04 06:50:00',
        'check_out_at' => '2026-12-04 12:00:00',
    ]);
    attendanceReportDecision($general, '2026-12-01', AdministrativeAttendanceStatus::Present);
    attendanceReportDecision($general, '2026-12-03', AdministrativeAttendanceStatus::Present);
    attendanceReportDecision($general, '2026-12-04', AdministrativeAttendanceStatus::Permitted);
    attendanceReportDecision($general, '2026-12-05', AdministrativeAttendanceStatus::Sick);
    attendanceReportDecision($general, '2026-12-06', AdministrativeAttendanceStatus::Absent);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $general->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $morning->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-07')->create([
        'employee_id' => $general->id,
        'check_in_at' => null,
        'check_out_at' => null,
    ]);

    $component = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class);
    $html = $component->html();
    $presentCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-01");
    $administrativePresentCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-03");
    $permittedCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-04");
    $sickCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-05");
    $absentCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-06");
    $reviewCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-07");
    $unscheduledCell = attendanceReportElement($html, "general-cell-{$general->id}-2026-12-08");
    $employmentType = attendanceReportElement($html, "general-employment-type-{$general->id}");
    $unitCell = attendanceReportElement($html, "general-unit-{$general->id}");
    $rowNumber = attendanceReportElement($html, "general-row-number-{$general->id}");

    expect($html)->toContain('scope="col" data-testid="general-date-header-2026-12-01"')
        ->and($html)->not->toContain('general-date-subheader-')
        ->and($employmentType)->toContain('Guru')
        ->and($employmentType)->not->toContain('NIP-STATUS-001')
        ->and($unitCell)->toContain('SD', 'text-body-sm text-on-surface')
        ->and($unitCell)->not->toContain('rounded-full', 'bg-primary-container', '<span')
        ->and($rowNumber)->toContain('text-center align-middle')
        ->and($presentCell)->toContain('text-center align-middle', 'tabular-nums')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-01"))->toBe(['06:55', '12:05', '-', '18:03'])
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-02"))->toBe(['07:01', '-'])
        ->and($administrativePresentCell)->toContain('text-center align-middle', 'HADIR')
        ->and($administrativePresentCell)->not->toContain('colspan=')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-03"))->toBe([])
        ->and($permittedCell)->toContain('text-center align-middle', 'bg-blue-100', 'text-blue-900', 'IZIN')
        ->and($permittedCell)->not->toContain('06:50', '12:00', 'colspan=')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-04"))->toBe([])
        ->and($sickCell)->toContain('bg-amber-100', 'text-amber-950', 'SAKIT')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-05"))->toBe([])
        ->and($absentCell)->toContain('bg-rose-100', 'text-rose-900', 'ALFA')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-06"))->toBe([])
        ->and($reviewCell)->toContain('text-center align-middle', '>?</span>')
        ->and($unscheduledCell)->toContain('text-center align-middle', '>—</span>')
        ->and(attendanceReportElement($html, "general-cell-{$general->id}-2026-12-13"))->toContain('>B</span>')
        ->and(attendanceReportElement($html, "general-total-h-{$general->id}"))->toContain('text-center align-middle', '>3</td>')
        ->and(attendanceReportElement($html, "general-total-i-{$general->id}"))->toContain('text-center align-middle', '>1</td>')
        ->and(attendanceReportElement($html, "general-total-s-{$general->id}"))->toContain('text-center align-middle', '>1</td>')
        ->and(attendanceReportElement($html, "general-total-a-{$general->id}"))->toContain('text-center align-middle', '>1</td>');
});

it('shows correct Indonesian weekdays with a single header level per date', function () {
    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();
    $thursday = attendanceReportElement($html, 'general-date-header-2026-11-26');
    $friday = attendanceReportElement($html, 'general-date-header-2026-11-27');
    $saturday = attendanceReportElement($html, 'general-date-header-2026-11-28');

    expect($thursday)->toContain('data-day="KAMIS"', 'KAMIS', '26 NOV')
        ->and($friday)->toContain('data-day="JUMAT"', 'JUMAT', '27 NOV')
        ->and($saturday)->toContain('data-day="SABTU"', 'SABTU', '28 NOV')
        ->and($thursday)->toContain('whitespace-nowrap', 'sticky top-0 z-30')
        ->and($html)->not->toContain('-date-subheader-')
        ->and($html)->not->toContain('>IN</th>', '>OUT</th>', '>IN 2</th>', '>OUT 2</th>');
});

it('uses canonical employment labels beneath names while retaining employee numbers for search only', function () {
    $teacher = attendanceReportEmployee([
        'name' => 'Ahmad Label Guru',
        'employee_number' => 'NIP-UI-TEACHER',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $staff = attendanceReportEmployee([
        'name' => 'Siti Label Karyawan',
        'employee_number' => 'NIP-UI-STAFF',
        'employment_type' => EmploymentType::Staff,
    ]);

    $component = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class);
    $html = $component->html();

    expect(attendanceReportElement($html, "general-employment-type-{$teacher->id}"))
        ->toContain('Guru')
        ->not->toContain('NIP-UI-TEACHER')
        ->and(attendanceReportElement($html, "general-employment-type-{$staff->id}"))
        ->toContain('Karyawan')
        ->not->toContain('NIP-UI-STAFF');

    $component
        ->set('search', 'NIP-UI-TEACHER')
        ->assertSee('Ahmad Label Guru')
        ->assertDontSee('Siti Label Karyawan');
});

it('keeps recap colors across both sticky report headers with a single sticky header level', function () {
    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect($html)->toContain('sticky left-0 top-0 z-40')
        ->and($html)->toContain('sticky left-16 top-0 z-40')
        ->and($html)->toContain('sticky left-80 top-0 z-40')
        ->and(substr_count($html, '<thead class="bg-surface-container-low">'))->toBe(2)
        ->and(substr_count($html, 'text-label-sm uppercase tracking-wider text-on-surface-variant'))->toBeGreaterThanOrEqual(2)
        ->and($html)->toContain('border-outline-variant bg-surface-container-low px-3 py-3 text-center')
        ->and($html)->toContain('sticky top-0 z-30 h-16')
        ->and($html)->not->toContain('sticky top-16')
        ->and($html)->not->toContain('-date-subheader-')
        ->and(attendanceReportElement($html, 'general-date-header-2026-11-26'))->toContain('bg-surface-container-low', 'text-on-surface-variant')
        ->and(attendanceReportElement($html, 'security-date-header-2026-11-26'))->toContain('bg-surface-container-low', 'text-on-surface-variant')
        ->and($html)->not->toContain('border-primary-container bg-primary', 'bg-secondary-container')
        ->and($html)->not->toContain('backdrop-blur');
});

it('keeps three Satpam sessions including overnight checkout on their canonical work date', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $satpam = attendanceReportEmployee(['name' => 'Satpam Tiga Sesi']);
    attendanceReportAssignUnit($satpam, $unit);
    attendanceReportAssignSecurity($satpam, $satpamGroup);
    $shifts = collect([
        ['code' => 'SEC-PAGI', 'start_time' => '06:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'SEC-SORE', 'start_time' => '13:00:00', 'end_time' => '20:00:00', 'ends_next_day' => false],
        ['code' => 'SEC-MALAM', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create($attributes));

    foreach ($shifts as $index => $shift) {
        EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
            'employee_id' => $satpam->id,
            'check_in_at' => "2026-12-25 {$shift->start_time}",
            'check_out_at' => $index === 2 ? '2026-12-26 06:07:00' : "2026-12-25 {$shift->end_time}",
        ]);
    }

    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect($html)->toContain('scope="col" data-testid="security-date-header-2026-12-25"')
        ->and($html)->not->toContain('colspan="6"')
        ->and($html)->not->toContain('security-date-subheader-2026-12-25')
        ->and(attendanceReportCellTimes($html, "security-cell-{$satpam->id}-2026-12-25"))->toBe(['06:00', '12:00', '13:00', '20:00', '22:00', '06:07'])
        ->and(attendanceReportElement($html, "security-total-h-{$satpam->id}"))->toContain('>3</td>')
        ->and($html)->not->toContain("security-cell-{$satpam->id}-2026-12-26");
});

it('renders two Satpam sessions as four stacked times in one date cell', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $general = attendanceReportEmployee(['name' => 'Guru Dua Sesi Tetap Harian']);
    $satpam = attendanceReportEmployee(['name' => 'Satpam Dua Sesi']);
    attendanceReportAssignUnit($general, $unit);
    attendanceReportAssignUnit($satpam, $unit);
    attendanceReportAssignSecurity($satpam, $satpamGroup);
    $morning = WorkShift::factory()->create([
        'code' => 'TWO-PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'ends_next_day' => false,
    ]);
    $evening = WorkShift::factory()->create([
        'code' => 'TWO-SORE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'ends_next_day' => false,
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-20')->create([
        'employee_id' => $satpam->id,
        'check_in_at' => '2026-12-20 06:00:00',
        'check_out_at' => '2026-12-20 14:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($evening, '2026-12-20')->create([
        'employee_id' => $satpam->id,
        'check_in_at' => '2026-12-20 16:00:00',
        'check_out_at' => '2026-12-20 22:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($morning, '2026-12-20')->create([
        'employee_id' => $general->id,
        'check_in_at' => '2026-12-20 06:00:00',
        'check_out_at' => '2026-12-20 14:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($evening, '2026-12-20')->create([
        'employee_id' => $general->id,
        'check_in_at' => '2026-12-20 16:00:00',
        'check_out_at' => '2026-12-20 22:00:00',
    ]);

    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect(attendanceReportCellTimes($html, "security-cell-{$satpam->id}-2026-12-20"))
        ->toBe(['06:00', '14:00', '16:00', '22:00'])
        ->and(attendanceReportElement($html, "security-total-h-{$satpam->id}"))->toContain('>2</td>')
        ->and(attendanceReportCellTimes($html, "general-cell-{$general->id}-2026-12-20"))->toBe(['06:00', '14:00', '16:00', '22:00'])
        ->and(attendanceReportElement($html, "general-total-h-{$general->id}"))->toContain('>1</td>')
        ->and(substr_count($html, "data-testid=\"security-cell-{$satpam->id}-2026-12-20\""))->toBe(1)
        ->and($html)->not->toContain("security-cell-{$satpam->id}-2026-12-20-in-1");
});

it('renders mixed Satpam corrections per occurrence without exposing corrected session times', function () {
    $group = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $ali = attendanceReportEmployee(['name' => 'Satpam Ali Mixed']);
    $other = attendanceReportEmployee(['name' => 'Satpam Mixed Izin Alfa']);
    $virtual = attendanceReportEmployee(['name' => 'Satpam Virtual Status']);
    foreach ([$ali, $other, $virtual] as $employee) {
        attendanceReportAssignSecurity($employee, $group);
    }
    $morning = WorkShift::factory()->create([
        'code' => 'WEB-MIXED-PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'ends_next_day' => false,
    ]);
    $evening = WorkShift::factory()->create([
        'code' => 'WEB-MIXED-SORE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'ends_next_day' => false,
    ]);

    foreach (['2026-12-18' => AdministrativeAttendanceStatus::Sick] as $date => $status) {
        EmployeeAttendance::factory()->selectedShift($morning, $date)->create([
            'employee_id' => $ali->id,
            'check_in_at' => "{$date} 06:00:00",
            'check_out_at' => "{$date} 14:00:00",
        ]);
        $corrected = EmployeeAttendance::factory()->selectedShift($evening, $date)->create([
            'employee_id' => $ali->id,
            'check_in_at' => "{$date} 16:00:00",
            'check_out_at' => "{$date} 22:00:00",
        ]);
        attendanceReportCorrection($ali, $corrected, $status);
    }

    foreach ([
        '2026-12-19' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-20' => AdministrativeAttendanceStatus::Absent,
    ] as $date => $status) {
        EmployeeAttendance::factory()->selectedShift($morning, $date)->create([
            'employee_id' => $other->id,
            'check_in_at' => "{$date} 06:00:00",
            'check_out_at' => "{$date} 14:00:00",
        ]);
        $corrected = EmployeeAttendance::factory()->selectedShift($evening, $date)->create([
            'employee_id' => $other->id,
            'check_in_at' => "{$date} 16:00:00",
            'check_out_at' => "{$date} 22:00:00",
        ]);
        attendanceReportCorrection($other, $corrected, $status);
    }

    foreach (AdministrativeAttendanceStatus::cases() as $index => $status) {
        $shift = WorkShift::factory()->create([
            'code' => 'WEB-VIRTUAL-'.$index,
            'start_time' => str_pad((string) (6 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'end_time' => str_pad((string) (8 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'ends_next_day' => false,
        ]);
        attendanceReportVirtualCorrection($virtual, $shift, '2026-12-21', $status);
    }

    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();
    $aliCell = attendanceReportElement($html, "security-cell-{$ali->id}-2026-12-18");
    $izinCell = attendanceReportElement($html, "security-cell-{$other->id}-2026-12-19");
    $alfaCell = attendanceReportElement($html, "security-cell-{$other->id}-2026-12-20");
    $virtualCell = attendanceReportElement($html, "security-cell-{$virtual->id}-2026-12-21");

    expect(attendanceReportCellTimes($html, "security-cell-{$ali->id}-2026-12-18"))->toBe(['06:00', '14:00'])
        ->and($aliCell)->toContain('SAKIT')->not->toContain('16:00', '22:00')
        ->and(attendanceReportElement($html, "security-total-h-{$ali->id}"))->toContain('>1</td>')
        ->and(attendanceReportElement($html, "security-total-s-{$ali->id}"))->toContain('>1</td>')
        ->and($izinCell)->toContain('IZIN')->not->toContain('16:00', '22:00')
        ->and($alfaCell)->toContain('ALFA')->not->toContain('16:00', '22:00')
        ->and($virtualCell)->toContain('HADIR', 'IZIN', 'SAKIT', 'ALFA')
        ->and($virtualCell)->not->toContain('06:00', '08:00');
});

it('paginates both categories by fifteen with independent numbering', function () {
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $generalEmployees = collect(range(1, 16))->map(fn (int $index): Employee => attendanceReportEmployee([
        'name' => 'General Page '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
    ]));
    $securityEmployees = collect(range(1, 16))->map(function (int $index) use ($satpamGroup): Employee {
        $employee = attendanceReportEmployee([
            'name' => 'Security Page '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
        attendanceReportAssignSecurity($employee, $satpamGroup);

        return $employee;
    });
    $threeSessionEmployee = $securityEmployees->first();
    foreach (range(1, 3) as $slot) {
        $shift = WorkShift::factory()->create([
            'code' => "PAGE-SLOT-{$slot}",
            'start_time' => "0{$slot}:00:00",
            'end_time' => "0{$slot}:30:00",
            'ends_next_day' => false,
        ]);
        EmployeeAttendance::factory()->selectedShift($shift, '2026-12-20')->create([
            'employee_id' => $threeSessionEmployee->id,
            'check_in_at' => "2026-12-20 0{$slot}:00:00",
        ]);
    }

    $component = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->assertSeeHtml('data-testid="general-attendance-report-pagination"')
        ->assertSeeHtml('data-testid="security-attendance-report-pagination"')
        ->assertSeeHtml("data-testid=\"general-row-number-{$generalEmployees->last()->id}\"")
        ->assertSeeHtml("data-testid=\"security-row-number-{$securityEmployees->last()->id}\"")
        ->assertSeeHtml('data-testid="security-date-header-2026-12-20"')
        ->call('nextGeneralPage')
        ->assertSet('generalPage', 2)
        ->assertSet('securityPage', 1)
        ->assertSeeHtml("data-testid=\"general-row-number-{$generalEmployees->first()->id}\"")
        ->assertSeeHtml("data-testid=\"security-row-number-{$securityEmployees->last()->id}\"")
        ->assertSeeHtml('data-testid="security-date-header-2026-12-20"');
    $generalPageTwoHtml = $component->html();

    expect(attendanceReportElement($generalPageTwoHtml, "general-row-number-{$generalEmployees->first()->id}"))->toContain('>16</td>');

    $component
        ->call('nextSecurityPage')
        ->assertSet('generalPage', 2)
        ->assertSet('securityPage', 2)
        ->assertSeeHtml("data-testid=\"security-row-number-{$securityEmployees->first()->id}\"")
        ->assertSeeHtml('data-testid="security-date-header-2026-12-20"');
    $bothPageTwoHtml = $component->html();

    expect(attendanceReportElement($bothPageTwoHtml, "security-row-number-{$securityEmployees->first()->id}"))->toContain('>16</td>');
});

it('applies shared unit employment and search filters to both category reports', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $satpamGroup = AttendanceGroup::factory()->shift()->create(['code' => 'satpam']);
    $generalMatch = attendanceReportEmployee([
        'name' => 'Target Bersama Guru',
        'employee_number' => 'FILTER-GENERAL',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $securityMatch = attendanceReportEmployee([
        'name' => 'Target Bersama Satpam',
        'employee_number' => 'FILTER-SECURITY',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $wrongType = attendanceReportEmployee([
        'name' => 'Target Bersama Staff',
        'employment_type' => EmploymentType::Staff,
    ]);
    $wrongUnit = attendanceReportEmployee([
        'name' => 'Target Bersama SMP',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendanceReportAssignUnit($generalMatch, $sd);
    attendanceReportAssignUnit($securityMatch, $sd);
    attendanceReportAssignUnit($wrongType, $sd);
    attendanceReportAssignUnit($wrongUnit, $smp);
    attendanceReportAssignSecurity($securityMatch, $satpamGroup);

    Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->set('unitFilter', (string) $sd->id)
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('search', 'Target Bersama')
        ->assertSee('Target Bersama Guru')
        ->assertSee('Target Bersama Satpam')
        ->assertDontSee('Target Bersama Staff')
        ->assertDontSee('Target Bersama SMP');
});

it('keeps category empty states while omitting table loading banners', function () {
    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();

    expect($html)->toContain('data-testid="general-attendance-report-empty"')
        ->and($html)->toContain('Tidak ada Guru &amp; Staff yang sesuai filter.')
        ->and($html)->toContain('data-testid="security-attendance-report-empty"')
        ->and($html)->toContain('Tidak ada Satpam yang sesuai filter.')
        ->and(attendanceReportElement($html, 'general-attendance-report-empty'))->toContain('colspan="38"')
        ->and(attendanceReportElement($html, 'security-attendance-report-empty'))->toContain('colspan="38"')
        ->and($html)->not->toContain('data-testid="general-attendance-report-loading"')
        ->and($html)->not->toContain('data-testid="security-attendance-report-loading"')
        ->and($html)->not->toContain('Memperbarui tabel Guru &amp; Staff', 'Memperbarui tabel Satpam');
});

it('matches recap neutral body styling without unrelated blue row highlights', function () {
    $employee = attendanceReportEmployee(['name' => 'Pegawai Body Netral']);
    $unit = SchoolUnit::factory()->create(['code' => 'YAYASAN']);
    attendanceReportAssignUnit($employee, $unit);

    $html = Livewire::actingAs(attendanceReportUser(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceReport::class)
        ->html();
    $unitCell = attendanceReportElement($html, "general-unit-{$employee->id}");

    expect($html)->toContain('<tbody class="divide-y divide-outline-variant">')
        ->and($html)->toContain('class="align-top hover:bg-surface-container-low/40"')
        ->and($html)->not->toContain('hover:bg-primary-fixed', 'group-hover:bg-primary-fixed', 'hover:bg-primary-fixed/30')
        ->and($unitCell)->toContain('YAYASAN')
        ->and($unitCell)->not->toContain('rounded-full', 'rounded-lg', 'bg-primary-container', 'ring-');
});

it('keeps report rendering read only within a bounded query budget', function () {
    Employee::factory()->count(5)->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ]);
    $actor = attendanceReportUser(User::ROLE_SUPER_ADMIN);
    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::actingAs($actor)->test(AttendanceReport::class);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $writes = collect($queries)->pluck('query')->filter(
        fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
    );

    expect($writes)->toBeEmpty()
        ->and(count($queries))->toBeLessThanOrEqual(100);
});
