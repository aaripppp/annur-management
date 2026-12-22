<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function authorizedEmployeeUser(array $userAttributes = [], array $employeeAttributes = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ], $userAttributes));

    Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'name' => 'Pegawai Aktif',
        'employee_number' => 'PEG-AUTH-001',
        'employment_type' => EmploymentType::Staff,
        'position' => 'Staf Administrasi',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return $user;
}

it('authenticates an eligible employee and ignores an intended admin URL', function () {
    $user = authorizedEmployeeUser();

    $response = $this
        ->withSession(['url.intended' => route('pembayaran.index')])
        ->post('/login', [
            'email' => $user->employee->employee_number,
            'password' => 'password',
        ]);

    $this->assertAuthenticatedAs($user);
    $response->assertRedirect(route('employee.home', absolute: false));
    expect($response->headers->get('Location'))->not->toBe(route('pembayaran.index'));
});

it('rejects an employee login when its authorization requirements are not met', function (string $case) {
    $user = match ($case) {
        'missing employee' => User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'is_active' => true,
        ]),
        'inactive employee' => authorizedEmployeeUser(employeeAttributes: ['is_active' => false]),
        'future join date' => authorizedEmployeeUser(employeeAttributes: ['joined_at' => '2026-11-19']),
        'ended employment' => authorizedEmployeeUser(employeeAttributes: ['ended_at' => '2026-11-17']),
        'inactive user' => authorizedEmployeeUser(userAttributes: ['is_active' => false]),
    };

    $this->post('/login', [
        'email' => $user->employee?->employee_number ?? $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors(['email']);

    $this->assertGuest();
})->with([
    'missing employee',
    'inactive employee',
    'future join date',
    'ended employment',
    'inactive user',
]);

it('allows the inclusive final employment day', function () {
    $user = authorizedEmployeeUser(employeeAttributes: ['ended_at' => '2026-11-18']);

    $this->post('/login', [
        'email' => $user->employee->employee_number,
        'password' => 'password',
    ])->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('shows only the authenticated employee identity and active half open unit assignments', function () {
    $user = authorizedEmployeeUser(employeeAttributes: [
        'name' => 'Nama Master Pegawai',
        'employee_number' => 'PEG-PRIVATE-001',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru Kelas',
    ]);
    $employee = $user->employee;
    $primaryUnit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD']);
    $secondaryUnit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP']);
    $expiredUnit = SchoolUnit::factory()->create(['code' => 'LAMA', 'name' => 'Unit Lama']);
    $futureUnit = SchoolUnit::factory()->create(['code' => 'NANTI', 'name' => 'Unit Masa Depan']);

    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primaryUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $secondaryUnit->id,
        'effective_from' => '2026-11-18',
        'effective_until' => '2026-12-01',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $expiredUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-11-18',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $futureUnit->id,
        'effective_from' => '2026-11-19',
        'effective_until' => null,
    ]);

    $other = Employee::factory()->create(['name' => 'Pegawai Rahasia Lain']);
    EmployeeUnit::factory()->create(['employee_id' => $other->id]);

    $this->actingAs($user)
        ->get(route('employee.home'))
        ->assertOk()
        ->assertSee('Nama Master Pegawai')
        ->assertSee('PEG-PRIVATE-001')
        ->assertSee('Guru Kelas')
        ->assertSee('Guru')
        ->assertSee('SD')
        ->assertSee('SMP')
        ->assertDontSee('Unit Lama')
        ->assertDontSee('Unit Masa Depan')
        ->assertDontSee('Pegawai Rahasia Lain')
        ->assertSee('Status Absensi');
});

it('keeps the employee home unavailable to administrative users', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $this->actingAs($admin)
        ->get(route('employee.home'))
        ->assertForbidden();
});

it('renders employee navigation without administrative links', function () {
    $user = authorizedEmployeeUser();
    $html = $this->actingAs($user)->get(route('employee.home'))->assertOk()->getContent();

    preg_match('/<aside[^>]*id="main-sidebar".*?<\/aside>/s', $html, $matches);
    $sidebar = $matches[0] ?? '';

    expect($sidebar)
        ->toContain('Beranda Pegawai')
        ->toContain('Profil Saya')
        ->toContain('Keluar')
        ->not->toContain('Dashboard')
        ->not->toContain('Siswa')
        ->not->toContain('Pembayaran')
        ->not->toContain('Laporan')
        ->not->toContain('Jemputan')
        ->not->toContain('Master Data')
        ->not->toContain('Manajemen Akun');
});

it('redirects employee GET requests for every administrative boundary to its safe home', function (string $routeName) {
    $user = authorizedEmployeeUser();

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertRedirect(route('employee.home'));
})->with([
    'dashboard',
    'siswa.index',
    'pembayaran.index',
    'jemputan.drivers.index',
    'laporan.index',
    'akun.index',
    'daycare.index',
    'kelas.index',
]);

it('rejects direct administrative Livewire updates and state changing URL manipulation', function () {
    $user = authorizedEmployeeUser();

    $this->actingAs($user)
        ->call('POST', '/livewire/update', [], [], [], ['HTTP_X_LIVEWIRE' => 'true'])
        ->assertForbidden();

    $this->delete(route('profile.destroy'))->assertForbidden();
});

it('allows employee profile email and password changes without changing master identity', function () {
    $user = authorizedEmployeeUser([
        'name' => 'Nama Akun Lama',
        'position' => 'Posisi Akun Lama',
    ], [
        'name' => 'Nama Master',
        'position' => 'Jabatan Master',
    ]);
    $employee = $user->employee;

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('Nama Master')
        ->assertSee('Jabatan Master')
        ->assertSee(route('employee.profile.biodata.update'), false)
        ->assertDontSee('name="name"', false)
        ->assertDontSee('name="position"', false);

    $this->patch(route('profile.update'), [
        'email' => 'pegawai.baru@example.com',
        'current_password' => 'password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('employee.profile.edit'));

    $this->put(route('password.update'), [
        'current_password' => 'password',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    expect($user->refresh())
        ->email->toBe('pegawai.baru@example.com')
        ->name->toBe('Nama Akun Lama')
        ->position->toBe('Posisi Akun Lama')
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->and(Hash::check('new-password', $user->password))->toBeTrue()
        ->and($employee->refresh())
        ->name->toBe('Nama Master')
        ->position->toBe('Jabatan Master');
});

it('rejects employee profile attempts to change protected identity and authorization fields', function () {
    $user = authorizedEmployeeUser();
    $employee = $user->employee;

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Nama Manipulasi',
            'email' => $user->email,
            'position' => 'Direktur Manipulasi',
            'role' => User::ROLE_SUPER_ADMIN,
            'employee_number' => 'HACKED',
            'employment_type' => EmploymentType::Teacher->value,
            'joined_at' => '2020-01-01',
            'ended_at' => null,
            'is_active' => false,
        ])
        ->assertSessionHasErrorsIn('updateProfile', ['name', 'position']);

    expect($user->refresh())
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->name->not->toBe('Nama Manipulasi')
        ->position->not->toBe('Direktur Manipulasi')
        ->is_active->toBeTrue()
        ->and($employee->refresh())
        ->employee_number->toBe('PEG-AUTH-001')
        ->employment_type->toBe(EmploymentType::Staff)
        ->joined_at->toDateString()->toBe('2025-01-01')
        ->ended_at->toBeNull()
        ->is_active->toBeTrue();
});

it('preserves login redirects for existing roles', function (string $role, ?SchoolLevel $schoolLevel, string $landingRoute) {
    $user = User::factory()->create([
        'role' => $role,
        'school_level' => $schoolLevel,
    ]);

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route($landingRoute, absolute: false));

    $this->assertAuthenticatedAs($user);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, null, 'dashboard'],
    'admin' => [User::ROLE_ADMIN, null, 'dashboard'],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD, 'siswa.index'],
]);

it('revokes an employee session when employment eligibility expires', function () {
    $user = authorizedEmployeeUser(employeeAttributes: ['ended_at' => '2026-11-17']);

    $this->actingAs($user)
        ->get(route('employee.home'))
        ->assertRedirect(route('employee.login'))
        ->assertSessionHasErrors(['employee_number']);

    $this->assertGuest();
});
