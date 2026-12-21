<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\AccountManagement;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use App\Services\AttendanceGroupWorkScheduleService;
use App\Services\EmployeeAttendanceGroupService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-23 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function kepegawaianAuthorizationUser(string $role = User::ROLE_ADMIN_KEPEGAWAIAN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function kepegawaianAuthorizationEmployeeUser(): User
{
    $user = kepegawaianAuthorizationUser(User::ROLE_EMPLOYEE);

    Employee::factory()->create([
        'user_id' => $user->id,
        'employee_number' => 'PWA-AUTH-001',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return $user;
}

function kepegawaianAuthorizationSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/** @return list<array{weekday:int,is_working_day:bool,work_shift_id:?int,late_tolerance_minutes:int}> */
function kepegawaianAuthorizationWeek(WorkShift $shift): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 5,
        'work_shift_id' => $weekday <= 5 ? $shift->id : null,
        'late_tolerance_minutes' => $weekday <= 5 ? 10 : 0,
    ])->all();
}

it('allows an active admin kepegawaian to open employee master', function () {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->get(route('employees.index'))
        ->assertOk()
        ->assertSee('Master Data Pegawai');
});

it('allows an admin kepegawaian to create and edit employees across school units', function () {
    $actor = kepegawaianAuthorizationUser();
    $tk = SchoolUnit::factory()->create(['name' => 'Unit TK']);
    $sd = SchoolUnit::factory()->create(['name' => 'Unit SD']);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'KEP-EMP-001')
        ->set('name', 'Pegawai Lintas Unit')
        ->set('employmentType', EmploymentType::Teacher->value)
        ->set('position', 'Guru')
        ->set('joinedAt', '2026-01-01')
        ->set('placementUnitIds', [$tk->id, $sd->id])
        ->set('placementPrimaryUnitId', (string) $sd->id)
        ->set('placementEffectiveFrom', '2026-11-23')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'KEP-EMP-001')->firstOrFail();

    expect($employee->unitAssignments()->pluck('school_unit_id')->all())->toContain($tk->id, $sd->id);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Pegawai Lintas Unit Diubah')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->refresh()->name)->toBe('Pegawai Lintas Unit Diubah');
});

it('allows an admin kepegawaian to open every kepegawaian master and schedule page', function (string $routeName) {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->get(route($routeName))
        ->assertOk();
})->with([
    'pegawai' => 'employees.index',
    'unit sekolah' => 'school-units.index',
    'jadwal kerja' => 'employee-schedules.index',
    'jadwal kelompok' => 'attendance-group-work-schedules.index',
    'kalender bersama' => 'attendance-group-calendar.index',
    'master shift' => 'work-shifts.index',
    'template jadwal' => 'schedule-templates.index',
    'terapkan jadwal' => 'bulk-schedule-assignments.index',
]);

it('allows an admin kepegawaian to save a group work schedule revision', function () {
    $actor = kepegawaianAuthorizationUser();
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    $shift = WorkShift::factory()->create(['school_unit_id' => null, 'is_active' => true]);
    $days = kepegawaianAuthorizationWeek($shift);
    $service = app(AttendanceGroupWorkScheduleService::class);
    $preview = $service->preview($group->id, $days, '2026-11-23', 'Penetapan jadwal kelompok.', $actor->id);
    $created = $service->saveRevision(
        $group->id,
        $days,
        '2026-11-23',
        'Penetapan jadwal kelompok.',
        $actor->id,
        $preview['state_version'],
    );

    expect($created)->toHaveCount(7)
        ->and($created->first()->created_by)->toBe($actor->id)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(7);
});

it('allows an admin kepegawaian to set a shared calendar rule', function () {
    $actor = kepegawaianAuthorizationUser();
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    $shift = WorkShift::factory()->create(['school_unit_id' => null, 'is_active' => true]);
    $service = app(AttendanceGroupDateRuleService::class);
    $preview = $service->preview(
        $group->id,
        ['2026-11-23'],
        AttendanceGroupDateRuleType::Working,
        $shift->id,
        'Aturan kalender bersama.',
        $actor->id,
    );
    $created = $service->apply(
        $group->id,
        ['2026-11-23'],
        AttendanceGroupDateRuleType::Working,
        $shift->id,
        'Aturan kalender bersama.',
        $actor->id,
        $preview['state_version'],
    );

    expect($created)->toHaveCount(1)
        ->and($created->first()->created_by)->toBe($actor->id)
        ->and(AttendanceGroupDateRule::query()->where('attendance_group_id', $group->id)->exists())->toBeTrue();
});

it('allows an admin kepegawaian to assign an employee attendance group', function () {
    $actor = kepegawaianAuthorizationUser();
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => true,
        'is_attendance_required' => true,
    ]);

    $assignment = app(EmployeeAttendanceGroupService::class)->assign(
        $employee->id,
        $group->id,
        '2026-11-23',
        $actor->id,
        'Penetapan kelompok absensi.',
    );

    expect($assignment->created_by)->toBe($actor->id)
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->exists())->toBeTrue();
});

it('rejects non-kepegawaian and inactive service actors without mutating schedules', function (string $role, bool $isActive) {
    $actor = kepegawaianAuthorizationUser($role, ['is_active' => $isActive]);
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => true,
        'is_attendance_required' => true,
    ]);

    expect(fn () => app(EmployeeAttendanceGroupService::class)->assign(
        $employee->id,
        $group->id,
        '2026-11-23',
        $actor->id,
        'Penetapan kelompok absensi.',
    ))->toThrow(ValidationException::class);

    expect(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
})->with([
    'TU unit' => [User::ROLE_TU_UNIT, true],
    'employee' => [User::ROLE_EMPLOYEE, true],
    'inactive admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
]);

it('allows an admin kepegawaian to create and reset employee login accounts', function () {
    config(['session.driver' => 'database']);

    $actor = kepegawaianAuthorizationUser();
    $employee = Employee::factory()->create([
        'name' => 'Akun Pegawai',
        'position' => 'Staf',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openCreateAccount')
        ->set('accountEmail', 'kep.pegawai@example.com')
        ->set('accountPassword', 'secret123')
        ->set('accountPasswordConfirmation', 'secret123')
        ->call('createAccount')
        ->assertHasNoErrors();

    $account = User::query()->where('email', 'kep.pegawai@example.com')->firstOrFail();

    expect($account)
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->name->toBe('Akun Pegawai')
        ->and($employee->refresh()->user_id)->toBe($account->id)
        ->and(Hash::check('secret123', $account->password))->toBeTrue();

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openResetPassword')
        ->call('resetAccountPassword')
        ->assertHasNoErrors();

    expect(Hash::check('password', $account->refresh()->password))->toBeTrue()
        ->and($account->role)->toBe(User::ROLE_EMPLOYEE);
});

it('denies admin and super admin account management through employee tooling', function (string $role) {
    $actor = kepegawaianAuthorizationUser();
    $privilegedAccount = kepegawaianAuthorizationUser($role);
    $employee = Employee::factory()->create([
        'user_id' => $privilegedAccount->id,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    $originalPassword = $privilegedAccount->password;

    expect(Gate::forUser($actor)->denies('manageAccount', $employee))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('manage-accounts'))->toBeTrue();

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openResetPassword')
        ->assertForbidden();

    expect($privilegedAccount->refresh()->password)->toBe($originalPassword)
        ->and($privilegedAccount->role)->toBe($role);
})->with([
    'admin' => User::ROLE_ADMIN,
    'super admin' => User::ROLE_SUPER_ADMIN,
]);

it('denies general account management to an admin kepegawaian', function () {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->get(route('akun.index'))
        ->assertForbidden();

    Livewire::actingAs(kepegawaianAuthorizationUser())
        ->test(AccountManagement::class)
        ->assertForbidden();
});

it('denies every non-kepegawaian route to an admin kepegawaian', function (string $routeName) {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->get(route($routeName))
        ->assertForbidden();
})->with([
    'dashboard' => 'dashboard',
    'siswa' => 'siswa.index',
    'siswa import' => 'siswa.import',
    'pembayaran' => 'pembayaran.index',
    'laporan keuangan' => 'laporan.index',
    'ekspor keuangan' => 'laporan.bulanan.export',
    'ppdb' => 'calon-siswa.index',
    'pengaturan ppdb' => 'ppdb.academic-year-settings.index',
    'daycare' => 'daycare.index',
    'daycare laporan' => 'daycare.report.daily',
    'jemputan' => 'jemputan.drivers.index',
    'pwa employee' => 'employee.home',
    'pwa manifest' => 'employee.pwa.manifest',
    'akun umum' => 'akun.index',
]);

it('denies state changing requests outside the kepegawaian allowlist', function () {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->delete(route('profile.destroy'))
        ->assertForbidden();
});

it('allows only verified Livewire components through the shared update endpoint', function () {
    $actor = kepegawaianAuthorizationUser();
    $allowedPage = $this->actingAs($actor)->get(route('employees.index'))->assertOk();
    $allowedSnapshot = kepegawaianAuthorizationSnapshot($allowedPage->getContent());

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $allowedSnapshot,
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertOk();

    $forbiddenPage = $this->actingAs(kepegawaianAuthorizationUser(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk();
    $forbiddenSnapshot = kepegawaianAuthorizationSnapshot($forbiddenPage->getContent());

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $forbiddenSnapshot,
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertForbidden();

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', ['components' => []])
        ->assertForbidden();
});

it('keeps existing role boundaries intact', function () {
    $admin = kepegawaianAuthorizationUser(User::ROLE_ADMIN);
    $this->actingAs($admin)->get(route('employees.index'))->assertOk();
    $this->actingAs($admin)->get(route('dashboard'))->assertOk();
    $this->actingAs($admin)->get(route('akun.index'))->assertForbidden();

    $superAdmin = kepegawaianAuthorizationUser(User::ROLE_SUPER_ADMIN);
    $this->actingAs($superAdmin)->get(route('employees.index'))->assertOk();
    $this->actingAs($superAdmin)->get(route('dashboard'))->assertOk();
    $this->actingAs($superAdmin)->get(route('akun.index'))->assertOk();

    $tuUnit = kepegawaianAuthorizationUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $this->actingAs($tuUnit)->get(route('siswa.index'))->assertOk();
    $this->actingAs($tuUnit)->get(route('employees.index'))->assertRedirect(route('tu.pending'));

    $employee = kepegawaianAuthorizationEmployeeUser();
    $this->actingAs($employee)->get(route('employee.home'))->assertOk();
    $this->actingAs($employee)->get(route('employees.index'))->assertRedirect(route('employee.home'));
});

it('denies inactive users before any kepegawaian authorization', function (string $role) {
    $inactive = kepegawaianAuthorizationUser($role, ['is_active' => false]);

    $this->actingAs($inactive)
        ->get(route('employees.index'))
        ->assertRedirect(route('login'));

    expect(Gate::forUser($inactive)->denies('viewAny', Employee::class))->toBeTrue()
        ->and(Gate::forUser($inactive)->denies('manageAccount', Employee::factory()->make()))->toBeTrue();
})->with([
    User::ROLE_SUPER_ADMIN,
    User::ROLE_ADMIN,
    User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('does not auto allow unknown routes for an admin kepegawaian', function () {
    $this->actingAs(kepegawaianAuthorizationUser())
        ->get('/tidak-dikenal-kepegawaian')
        ->assertNotFound();
});
