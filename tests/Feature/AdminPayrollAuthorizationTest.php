<?php

use App\Enums\SchoolLevel;
use App\Livewire\AttendanceSelfieMaintenance;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\User;
use App\Services\AttendanceCorrectionService;
use App\Services\AttendanceRecapService;
use App\Services\DailyAttendanceMonitoringService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payroll03User(string $role = User::ROLE_ADMIN_PAYROLL, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payroll03Snapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

it('limits the manage payroll gate to active super admins and admin payroll', function (string $role, bool $expected) {
    $actor = payroll03User($role);

    expect(Gate::forUser($actor)->allows('manage-payroll'))->toBe($expected);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, true],
    'admin' => [User::ROLE_ADMIN, false],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
    'tu unit' => [User::ROLE_TU_UNIT, false],
    'employee' => [User::ROLE_EMPLOYEE, false],
]);

it('denies manage payroll to inactive super admins and inactive admin payroll', function (string $role) {
    $actor = payroll03User($role, ['is_active' => false]);

    expect(Gate::forUser($actor)->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser($actor)->denies(DailyAttendanceMonitoringService::ABILITY))->toBeTrue()
        ->and(Gate::forUser($actor)->denies(AttendanceCorrectionService::ABILITY))->toBeTrue();
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin payroll' => User::ROLE_ADMIN_PAYROLL,
]);

it('limits the payroll quantity gate to payroll administrators and active TU units with a valid school level', function () {
    $allowed = payroll03User(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $withoutLevel = payroll03User(User::ROLE_TU_UNIT, ['school_level' => null]);
    $inactive = payroll03User(User::ROLE_TU_UNIT, [
        'school_level' => SchoolLevel::SD,
        'is_active' => false,
    ]);

    expect(Gate::forUser($allowed)->allows('input-payroll-quantity'))->toBeTrue()
        ->and(Gate::forUser($withoutLevel)->denies('input-payroll-quantity'))->toBeTrue()
        ->and(Gate::forUser($inactive)->denies('input-payroll-quantity'))->toBeTrue();

    expect(Gate::forUser(payroll03User(User::ROLE_SUPER_ADMIN))->allows('input-payroll-quantity'))->toBeTrue()
        ->and(Gate::forUser(payroll03User(User::ROLE_ADMIN_PAYROLL))->allows('input-payroll-quantity'))->toBeTrue();

    foreach ([User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        expect(Gate::forUser(payroll03User($role))->denies('input-payroll-quantity'))->toBeTrue();
    }
});

it('keeps payroll quantity access from granting financial management', function () {
    $tu = payroll03User(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    expect(Gate::forUser($tu)->allows('input-payroll-quantity'))->toBeTrue()
        ->and(Gate::forUser($tu)->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser($tu)->denies('manage-accounts'))->toBeTrue();

    $this->actingAs($tu)
        ->get(route('bank.index'))
        ->assertRedirect(route('tu.pending'));
});

it('allows admin payroll to use attendance monitoring recap report and correction gates', function () {
    $actor = User::factory()->adminPayroll()->create();

    expect(Gate::forUser($actor)->allows(DailyAttendanceMonitoringService::ABILITY))->toBeTrue()
        ->and(Gate::forUser($actor)->allows(AttendanceRecapService::ABILITY))->toBeTrue()
        ->and(Gate::forUser($actor)->allows(AttendanceCorrectionService::ABILITY))->toBeTrue();
});

it('does not grant admin payroll selfie maintenance or account management', function () {
    $actor = User::factory()->adminPayroll()->create();

    expect(Gate::forUser($actor)->denies(AttendanceSelfieMaintenance::ABILITY))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('manage-accounts'))->toBeTrue();
});

it('does not grant admin payroll access to mutation of employee master data', function () {
    $actor = User::factory()->adminPayroll()->create();
    $employee = Employee::factory()->create();

    expect(Gate::forUser($actor)->denies('viewAny', Employee::class))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('view', $employee))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('create', Employee::class))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('update', $employee))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('import', Employee::class))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('bulkUpdate', Employee::class))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('manageAccount', $employee))->toBeTrue()
        ->and(Gate::forUser($actor)->denies('forceDelete', $employee))->toBeTrue();

    $this->actingAs($actor)->get(route('employees.index'))->assertForbidden();

    Livewire::actingAs($actor)->test(EmployeeManagement::class)->assertForbidden();
});

it('allows admin payroll to open attendance pages and private attendance downloads', function () {
    $actor = User::factory()->adminPayroll()->create();
    Employee::factory()->create(['name' => 'Pegawai Payroll']);

    $this->actingAs($actor)->get(route('daily-attendance-monitoring.index'))->assertOk();
    $this->actingAs($actor)->get(route('attendance-recap.index'))->assertOk();
    $this->actingAs($actor)->get(route('attendance-report.index'))->assertOk();
    $this->actingAs($actor)->get(route('attendance-report.export', ['period' => '2026-12']))->assertOk();
    $this->actingAs($actor)->get(route('attendance-report.pdf', ['period' => '2026-12']))->assertOk();
    $this->actingAs($actor)->get(route('profile.edit'))->assertOk();
});

it('denies admin payroll from financial and unrelated modules', function (string $routeName) {
    $actor = User::factory()->adminPayroll()->create();

    $this->actingAs($actor)->get(route($routeName))->assertForbidden();
})->with([
    'dashboard' => 'dashboard',
    'billing' => 'pembayaran.index',
    'ppdb' => 'calon-siswa.index',
    'ppdb settings' => 'ppdb.academic-year-settings.index',
    'jemputan' => 'jemputan.drivers.index',
    'daycare' => 'daycare.index',
    'bank' => 'bank.index',
    'bank recap export' => 'laporan.bank.export',
    'bank recap pdf' => 'laporan.bank.pdf',
    'account management' => 'akun.index',
    'selfie maintenance' => 'attendance-selfie-maintenance.index',
    'employee import' => 'employees.import',
    'employee bulk update' => 'employees.bulk-update',
]);

it('allows only allowlisted livewire components for admin payroll', function () {
    $actor = User::factory()->adminPayroll()->create();

    $recapPage = $this->actingAs($actor)
        ->get(route('attendance-recap.index'))
        ->assertOk();

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => payroll03Snapshot($recapPage->getContent()),
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertOk();
});

it('denies livewire updates for components outside the admin payroll allowlist', function () {
    $actor = User::factory()->adminPayroll()->create();

    $adminPage = $this->actingAs(payroll03User(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk();

    $forbiddenSnapshot = payroll03Snapshot($adminPage->getContent());

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $forbiddenSnapshot,
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertForbidden();
});
