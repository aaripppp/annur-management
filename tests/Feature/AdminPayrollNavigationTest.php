<?php

use App\Enums\SchoolLevel;
use App\Livewire\AccountManagement;
use App\Models\Employee;
use App\Models\User;
use App\Services\AttendanceRecapService;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function payroll03NavigationUser(string $role = User::ROLE_ADMIN_PAYROLL, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

it('redirects an admin payroll to the attendance recap after login', function () {
    $user = User::factory()->adminPayroll()->create();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('attendance-recap.index', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('keeps inactive admin payroll accounts rejected at login', function () {
    $user = User::factory()->adminPayroll()->create(['is_active' => false]);

    $this->from(route('login'))->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors(['email']);

    $this->assertGuest();
});

it('shows only the allowed attendance navigation for admin payroll', function () {
    $response = $this->actingAs(User::factory()->adminPayroll()->create())
        ->get(route('attendance-recap.index'))
        ->assertOk();

    foreach ([
        'daily-attendance-monitoring.index',
        'attendance-recap.index',
        'attendance-report.index',
        'payroll-components.index',
        'payroll-employee-configuration.index',
    ] as $routeName) {
        $response->assertSee('href="'.route($routeName).'"', false);
    }

    $response->assertSee('Admin Payroll')
        ->assertSee('id="nav-staffing-toggle"', false)
        ->assertSee('id="nav-payroll-toggle"', false)
        ->assertSee('Master Komponen Gaji')
        ->assertSee('Konfigurasi Payroll Pegawai')
        ->assertDontSee('href="'.route('dashboard').'"', false)
        ->assertDontSee('id="nav-student-toggle"', false)
        ->assertDontSee('id="nav-jemputan-toggle"', false)
        ->assertDontSee('id="nav-daycare-toggle"', false)
        ->assertDontSee('id="nav-master-data-toggle"', false)
        ->assertDontSee('href="'.route('employees.index').'"', false)
        ->assertDontSee('href="'.route('akun.index').'"', false)
        ->assertDontSee('href="'.route('attendance-selfie-maintenance.index').'"', false)
        ->assertDontSee('Manajemen Akun')
        ->assertDontSee('Pembersihan Foto Absensi');

    expect(substr_count($response->getContent(), 'x-data="sidebarMenu('))->toBe(2)
        ->and(substr_count($response->getContent(), 'id="nav-staffing-toggle"'))->toBe(1)
        ->and(substr_count($response->getContent(), 'id="nav-payroll-toggle"'))->toBe(1);
});

it('lets an admin payroll open the payroll employee configuration page', function () {
    $this->actingAs(User::factory()->adminPayroll()->create())
        ->get(route('payroll-employee-configuration.index'))
        ->assertOk()
        ->assertSee('Konfigurasi Payroll Pegawai');
});

it('keeps existing role landings and navigation unchanged', function () {
    $this->actingAs(payroll03NavigationUser(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="'.route('siswa.index').'"', false)
        ->assertDontSee('Manajemen Akun');

    $this->actingAs(payroll03NavigationUser(User::ROLE_SUPER_ADMIN))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Manajemen Akun')
        ->assertSee('href="'.route('akun.index').'"', false);

    $this->actingAs(payroll03NavigationUser(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->get(route('employees.index'))
        ->assertOk()
        ->assertSee('Admin Kepegawaian')
        ->assertDontSee('Admin Payroll')
        ->assertSee('href="'.route('employees.index').'"', false);

    $this->actingAs(payroll03NavigationUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]))
        ->get(route('siswa.index'))
        ->assertOk()
        ->assertSee('href="'.route('siswa.index').'"', false);

    $employeeUser = payroll03NavigationUser(User::ROLE_EMPLOYEE);
    Employee::factory()->create([
        'user_id' => $employeeUser->id,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ]);

    $this->actingAs($employeeUser)
        ->get(route('employee.home'))
        ->assertOk()
        ->assertSee('Beranda Pegawai');
});

it('offers the admin payroll role option to a super admin', function () {
    $this->actingAs(payroll03NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->assertSeeHtml('value="'.User::ROLE_ADMIN_PAYROLL.'"')
        ->assertSee('Admin Payroll');
});

it('lets a super admin create an admin payroll account without a school level', function () {
    $this->actingAs(payroll03NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->set('name', 'Admin Payroll Baru')
        ->set('email', 'payroll03-admin@example.com')
        ->set('password', 'secret123')
        ->set('password_confirmation', 'secret123')
        ->set('role', User::ROLE_ADMIN_PAYROLL)
        ->call('save')
        ->assertHasNoErrors();

    $created = User::query()->where('email', 'payroll03-admin@example.com')->firstOrFail();

    expect($created->role)->toBe(User::ROLE_ADMIN_PAYROLL)
        ->and($created->roleLabel())->toBe('Admin Payroll')
        ->and($created->school_level)->toBeNull()
        ->and($created->is_active)->toBeTrue();
});

it('denies admin payroll access to account management and payroll gates to other roles', function () {
    $actor = User::factory()->adminPayroll()->create();

    $this->actingAs($actor)->get(route('akun.index'))->assertForbidden();

    Livewire::actingAs($actor)->test(AccountManagement::class)->assertForbidden();

    expect(Gate::forUser($actor)->denies('manage-accounts'))->toBeTrue()
        ->and(Gate::forUser(payroll03NavigationUser(User::ROLE_ADMIN_KEPEGAWAIAN))->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser(payroll03NavigationUser(User::ROLE_ADMIN))->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser(payroll03NavigationUser(User::ROLE_TU_UNIT))->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser(payroll03NavigationUser(User::ROLE_EMPLOYEE))->denies('manage-payroll'))->toBeTrue()
        ->and(Gate::forUser($actor)->allows(AttendanceRecapService::ABILITY))->toBeTrue();
});
