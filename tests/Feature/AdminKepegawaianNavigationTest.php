<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\AccountManagement;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function h14NavigationUser(string $role = User::ROLE_ADMIN_KEPEGAWAIAN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function h14PwaUser(): User
{
    $user = h14NavigationUser(User::ROLE_EMPLOYEE);

    Employee::factory()->create([
        'user_id' => $user->id,
        'employee_number' => 'H14-PWA-001',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return $user;
}

function h14LivewireSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/*
|--------------------------------------------------------------------------
| A-E. Login landing
|--------------------------------------------------------------------------
*/

it('A redirects an admin kepegawaian to the employee master after login', function () {
    $user = h14NavigationUser();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('employees.index', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('B keeps the admin login landing on the dashboard', function () {
    $user = h14NavigationUser(User::ROLE_ADMIN);

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('C keeps the super admin login landing on the dashboard', function () {
    $user = h14NavigationUser(User::ROLE_SUPER_ADMIN);

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('D keeps the TU unit login landing on the student listing', function () {
    $user = h14NavigationUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('siswa.index', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('E keeps the employee login landing on the PWA home', function () {
    $user = h14PwaUser();

    $this->post(route('login'), [
        'email' => $user->employee->employee_number,
        'password' => 'password',
    ])->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
});

/*
|--------------------------------------------------------------------------
| F-H. Sidebar
|--------------------------------------------------------------------------
*/

it('F shows only kepegawaian navigation for the new role', function () {
    $response = $this->actingAs(h14NavigationUser())
        ->get(route('employees.index'))
        ->assertOk();

    foreach ([
        'employees.index',
        'school-units.index',
        'employee-schedules.index',
        'attendance-group-work-schedules.index',
        'attendance-group-calendar.index',
        'work-shifts.index',
        'schedule-templates.index',
        'bulk-schedule-assignments.index',
        'daily-attendance-monitoring.index',
    ] as $routeName) {
        $response->assertSee('href="'.route($routeName).'"', false);
    }

    $response->assertSee('id="nav-staffing-toggle"', false)
        ->assertSee('Admin Kepegawaian', false)
        ->assertDontSee('id="nav-student-toggle"', false)
        ->assertDontSee('id="nav-jemputan-toggle"', false)
        ->assertDontSee('id="nav-daycare-toggle"', false)
        ->assertDontSee('id="nav-master-data-toggle"', false)
        ->assertDontSee('data-icon="settings"', false)
        ->assertDontSee('Manajemen Akun', false);

    expect(substr_count($response->getContent(), 'x-data="sidebarMenu('))->toBe(1)
        ->and(substr_count($response->getContent(), 'id="nav-staffing-toggle"'))->toBe(1);
});

it('G hides finance ppdb jemputan daycare and account management links from the new role', function () {
    $response = $this->actingAs(h14NavigationUser())
        ->get(route('employees.index'))
        ->assertOk();

    foreach ([
        'dashboard',
        'siswa.index',
        'siswa.exam-eligibility',
        'pembayaran.index',
        'laporan.index',
        'laporan.bulanan.export',
        'calon-siswa.index',
        'ppdb.academic-year-settings.index',
        'daycare.index',
        'daycare.payment.entry',
        'jemputan.drivers.index',
        'jemputan.recap.index',
        'akun.index',
    ] as $routeName) {
        $response->assertDontSee('href="'.route($routeName).'"', false);
    }
});

it('H keeps the sidebar of every existing role unchanged', function () {
    $superAdminResponse = $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN))
        ->get(route('dashboard'))
        ->assertOk();

    $superAdminResponse->assertSee('href="'.route('dashboard').'"', false)
        ->assertSee('href="'.route('siswa.index').'"', false)
        ->assertSee('Manajemen Akun')
        ->assertSee('href="'.route('akun.index').'"', false);

    $adminResponse = $this->actingAs(h14NavigationUser(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk();

    $adminResponse->assertSee('href="'.route('dashboard').'"', false)
        ->assertSee('href="'.route('siswa.index').'"', false)
        ->assertDontSee('Manajemen Akun');

    $tuResponse = $this->actingAs(h14NavigationUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]))
        ->get(route('siswa.index'))
        ->assertOk();

    $tuResponse->assertSee('href="'.route('siswa.index').'"', false)
        ->assertDontSee('href="'.route('dashboard').'"', false)
        ->assertSee('id="nav-staffing-toggle"', false)
        ->assertSee('href="'.route('daily-attendance-monitoring.index').'"', false);

    $employeeResponse = $this->actingAs(h14PwaUser())
        ->get(route('employee.home'))
        ->assertOk();

    $employeeResponse->assertSee('Beranda Pegawai')
        ->assertSee('href="'.route('employee.home').'"', false)
        ->assertDontSee('id="nav-staffing-toggle"', false);
});

/*
|--------------------------------------------------------------------------
| I-L. Account Management role option and actor boundaries
|--------------------------------------------------------------------------
*/

it('I exposes the admin kepegawaian option to a super admin', function () {
    $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->assertSeeHtml('value="'.User::ROLE_ADMIN_KEPEGAWAIAN.'"')
        ->assertSee('Admin Kepegawaian');
});

it('J lets a super admin create an admin kepegawaian account', function () {
    $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->set('name', 'Admin Kepegawaian Baru')
        ->set('email', 'h14-kepegawaian@example.com')
        ->set('password', 'secret123')
        ->set('password_confirmation', 'secret123')
        ->set('role', User::ROLE_ADMIN_KEPEGAWAIAN)
        ->call('save')
        ->assertHasNoErrors();

    $created = User::query()->where('email', 'h14-kepegawaian@example.com')->firstOrFail();

    expect($created->role)->toBe(User::ROLE_ADMIN_KEPEGAWAIAN)
        ->and($created->roleLabel())->toBe('Admin Kepegawaian')
        ->and($created->school_level)->toBeNull()
        ->and($created->is_active)->toBeTrue();
});

it('K lets a super admin edit an admin kepegawaian account', function () {
    $target = h14NavigationUser(User::ROLE_ADMIN_KEPEGAWAIAN, ['name' => 'Kepegawaian Lama']);

    $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('edit', $target->id)
        ->assertSet('role', User::ROLE_ADMIN_KEPEGAWAIAN)
        ->set('name', 'Kepegawaian Baru')
        ->set('position', 'Staf Kepegawaian')
        ->call('save')
        ->assertHasNoErrors();

    expect($target->refresh()->name)->toBe('Kepegawaian Baru')
        ->and($target->position)->toBe('Staf Kepegawaian')
        ->and($target->role)->toBe(User::ROLE_ADMIN_KEPEGAWAIAN);
});

it('keeps the new role free of TU and employee specific fields', function () {
    $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN));

    $component = Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->set('role', User::ROLE_ADMIN_KEPEGAWAIAN)
        ->assertSet('school_level', '');

    expect($component->html())
        ->not->toContain('wire:model="school_level"')
        ->not->toContain('school_unit_id');
});

it('L denies an Admin access to Account Management', function () {
    $admin = h14NavigationUser(User::ROLE_ADMIN);

    $this->actingAs($admin)->get(route('akun.index'))->assertForbidden();

    Livewire::actingAs($admin)->test(AccountManagement::class)->assertForbidden();

    expect(User::count())->toBe(1);
});

it('M denies an Admin Kepegawaian access to Account Management', function () {
    $actor = h14NavigationUser();

    $this->actingAs($actor)->get(route('akun.index'))->assertForbidden();

    Livewire::actingAs($actor)->test(AccountManagement::class)->assertForbidden();

    expect(Gate::forUser($actor)->denies('manage-accounts'))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| N-Q. Boundaries and validation
|--------------------------------------------------------------------------
*/

it('N still denies the financial dashboard directly', function () {
    $this->actingAs(h14NavigationUser())
        ->get(route('dashboard'))
        ->assertForbidden();
});

it('O still denies unauthorized Livewire snapshots', function () {
    $actor = h14NavigationUser();

    $adminPage = $this->actingAs(h14NavigationUser(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk();
    $forbiddenSnapshot = h14LivewireSnapshot($adminPage->getContent());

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

it('P keeps inactive users rejected at login', function () {
    $user = h14NavigationUser(User::ROLE_ADMIN_KEPEGAWAIAN, ['is_active' => false]);

    $this->from(route('login'))->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors(['email']);

    $this->assertGuest();
});

it('Q keeps existing role validation intact', function () {
    $this->actingAs(h14NavigationUser(User::ROLE_SUPER_ADMIN));

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->set('name', 'Role Liar')
        ->set('email', 'h14-invalid-role@example.com')
        ->set('password', 'secret123')
        ->set('password_confirmation', 'secret123')
        ->set('role', 'owner')
        ->call('save')
        ->assertHasErrors(['role']);

    Livewire::test(AccountManagement::class)
        ->call('openModal')
        ->set('name', 'TU Tanpa Unit')
        ->set('email', 'h14-tu-no-unit@example.com')
        ->set('password', 'secret123')
        ->set('password_confirmation', 'secret123')
        ->set('role', User::ROLE_TU_UNIT)
        ->call('save')
        ->assertHasErrors(['school_level']);

    expect(User::query()->whereIn('email', [
        'h14-invalid-role@example.com',
        'h14-tu-no-unit@example.com',
    ])->exists())->toBeFalse();
});
