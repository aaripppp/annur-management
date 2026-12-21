<?php

use App\Enums\SchoolLevel;
use App\Livewire\AccountManagement;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccountService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function batchOneDSuperAdmin(): User
{
    return User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'is_active' => true,
    ]);
}

function batchOneDEmployee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'name' => 'Siti Rahma',
        'position' => 'Guru Kelas',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $attributes));
}

it('lets a super admin create an atomic employee login account with master identity', function () {
    $employee = batchOneDEmployee();

    Livewire::actingAs(batchOneDSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openCreateAccount')
        ->set('accountEmail', 'siti.rahma@example.com')
        ->set('accountPassword', 'secret123')
        ->set('accountPasswordConfirmation', 'secret123')
        ->call('createAccount')
        ->assertHasNoErrors();

    $user = User::query()->where('email', 'siti.rahma@example.com')->firstOrFail();

    expect($user)
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->name->toBe($employee->name)
        ->position->toBe($employee->position)
        ->school_level->toBeNull()
        ->is_active->toBeTrue()
        ->and($user->password)->not->toBe('secret123')
        ->and(Hash::check('secret123', $user->password))->toBeTrue()
        ->and($employee->refresh()->user_id)->toBe($user->id);
});

it('rejects duplicate email without partially linking or creating an account', function () {
    $employee = batchOneDEmployee();
    User::factory()->create(['email' => 'used@example.com']);
    $superAdmin = batchOneDSuperAdmin();
    $before = User::query()->count();

    Livewire::actingAs($superAdmin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openCreateAccount')
        ->set('accountEmail', 'used@example.com')
        ->set('accountPassword', 'secret123')
        ->set('accountPasswordConfirmation', 'secret123')
        ->call('createAccount')
        ->assertHasErrors(['accountEmail']);

    expect(User::query()->count())->toBe($before)
        ->and($employee->refresh()->user_id)->toBeNull();
});

it('keeps account creation atomic when the employee already has an account', function () {
    $linkedUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $employee = batchOneDEmployee(['user_id' => $linkedUser->id]);

    expect(fn () => app(EmployeeAccountService::class)->create(
        $employee->id,
        'second@example.com',
        'secret123',
    ))->toThrow(ValidationException::class);

    expect(User::query()->where('email', 'second@example.com')->exists())->toBeFalse()
        ->and($employee->refresh()->user_id)->toBe($linkedUser->id);
});

it('links only an unlinked employee account and synchronizes its identity', function () {
    $employee = batchOneDEmployee();
    $existing = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Nama Lama',
        'position' => 'Jabatan Lama',
        'school_level' => SchoolLevel::SD,
    ]);

    $linked = app(EmployeeAccountService::class)->link($employee->id, $existing->id);

    expect($employee->refresh()->user_id)->toBe($existing->id)
        ->and($linked->role)->toBe(User::ROLE_EMPLOYEE)
        ->and($linked->name)->toBe($employee->name)
        ->and($linked->position)->toBe($employee->position)
        ->and($linked->school_level)->toBeNull();
});

it('prevents cross employee linking and non employee account takeover', function () {
    $firstEmployee = batchOneDEmployee();
    $secondEmployee = batchOneDEmployee(['employee_number' => 'PEG-OTHER']);
    $employeeUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $adminUser = User::factory()->create(['role' => User::ROLE_ADMIN]);
    app(EmployeeAccountService::class)->link($firstEmployee->id, $employeeUser->id);

    expect(fn () => app(EmployeeAccountService::class)->link($secondEmployee->id, $employeeUser->id))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(EmployeeAccountService::class)->link($secondEmployee->id, $adminUser->id))
        ->toThrow(ValidationException::class);

    expect($secondEmployee->refresh()->user_id)->toBeNull()
        ->and($adminUser->refresh()->role)->toBe(User::ROLE_ADMIN);
});

it('allows only super admins to invoke credential actions', function (string $role) {
    $employee = batchOneDEmployee();
    $actor = User::factory()->create([
        'role' => $role,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($role === User::ROLE_ADMIN) {
        Livewire::actingAs($actor)
            ->test(EmployeeManagement::class)
            ->call('viewDetail', $employee->id)
            ->assertDontSee('Buat Akun')
            ->call('openCreateAccount')
            ->assertForbidden();
    } else {
        if ($role === User::ROLE_EMPLOYEE) {
            $employee->update(['user_id' => $actor->id]);
        }

        Livewire::actingAs($actor)->test(EmployeeManagement::class)->assertForbidden();
    }

    expect(User::query()->where('role', User::ROLE_EMPLOYEE)->count())
        ->toBe($role === User::ROLE_EMPLOYEE ? 1 : 0);
})->with([
    'admin' => User::ROLE_ADMIN,
    'TU unit' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
]);

it('updates email resets password and toggles account access', function () {
    config(['session.driver' => 'database']);

    $employee = batchOneDEmployee();
    $user = app(EmployeeAccountService::class)->create($employee->id, 'old@example.com', 'old-password');
    $component = Livewire::actingAs(batchOneDSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openManageAccount')
        ->set('accountEmail', 'new@example.com')
        ->call('updateAccountEmail')
        ->assertHasNoErrors()
        ->call('openResetPassword')
        ->call('resetAccountPassword')
        ->assertHasNoErrors();

    expect($user->refresh()->email)->toBe('new@example.com')
        ->and(Hash::check('password', $user->password))->toBeTrue();

    $component->call('toggleAccountStatus', $employee->id);
    expect($user->refresh()->is_active)->toBeFalse();

    $this->post('/logout');
    $this->post('/login', ['email' => 'new@example.com', 'password' => 'password'])
        ->assertSessionHasErrors(['email']);
    $this->assertGuest();
});

it('logs an eligible created employee into employee home', function () {
    $employee = batchOneDEmployee();
    $user = app(EmployeeAccountService::class)->create($employee->id, 'login@example.com', 'secret123');

    $this->post('/login', [
        'email' => $employee->employee_number,
        'password' => 'secret123',
    ])->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
    $this->get(route('employee.home'))->assertOk()->assertSee($employee->name);
});

it('synchronizes linked account name and position when master employee changes', function () {
    $employee = batchOneDEmployee();
    $user = app(EmployeeAccountService::class)->create($employee->id, 'sync@example.com', 'secret123');

    Livewire::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Master Baru')
        ->set('position', 'Kepala Laboratorium')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->refresh())
        ->name->toBe('Nama Master Baru')
        ->position->toBe('Kepala Laboratorium')
        ->and($user->refresh())
        ->name->toBe('Nama Master Baru')
        ->position->toBe('Kepala Laboratorium')
        ->role->toBe(User::ROLE_EMPLOYEE);
});

it('detaches safely by deactivating the employee account first', function () {
    $employee = batchOneDEmployee();
    $user = app(EmployeeAccountService::class)->create($employee->id, 'detach@example.com', 'secret123');

    Livewire::actingAs(batchOneDSuperAdmin())
        ->test(EmployeeManagement::class)
        ->call('detachAccount', $employee->id)
        ->assertHasNoErrors();

    expect($employee->refresh()->user_id)->toBeNull()
        ->and($user->refresh()->is_active)->toBeFalse()
        ->and($user->role)->toBe(User::ROLE_EMPLOYEE);

    $this->post('/logout');
    $this->post('/login', ['email' => 'detach@example.com', 'password' => 'secret123'])
        ->assertSessionHasErrors(['email']);
});

it('keeps employee accounts read only in general account management', function () {
    $superAdmin = batchOneDSuperAdmin();
    $employee = batchOneDEmployee();
    $user = app(EmployeeAccountService::class)->create($employee->id, 'readonly@example.com', 'secret123');

    Livewire::actingAs($superAdmin)
        ->test(AccountManagement::class)
        ->assertSee('Pegawai')
        ->assertSee('Kelola di Master Pegawai')
        ->call('edit', $user->id)
        ->assertForbidden();

    Livewire::actingAs($superAdmin)
        ->test(AccountManagement::class)
        ->call('toggleStatus', $user->id)
        ->assertForbidden();

    expect($user->refresh())
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->is_active->toBeTrue()
        ->and($employee->refresh()->user_id)->toBe($user->id);
});

it('does not allow general account management to create employee roles', function () {
    Livewire::actingAs(batchOneDSuperAdmin())
        ->test(AccountManagement::class)
        ->call('openModal')
        ->set('name', 'Akun Liar')
        ->set('email', 'wild@example.com')
        ->set('password', 'secret123')
        ->set('password_confirmation', 'secret123')
        ->set('role', User::ROLE_EMPLOYEE)
        ->call('save')
        ->assertHasErrors(['role']);

    expect(User::query()->where('email', 'wild@example.com')->exists())->toBeFalse();
});
