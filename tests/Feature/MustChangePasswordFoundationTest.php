<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

function h2MustChangeUser(array $attributes = []): User
{
    return User::factory()->create($attributes);
}

function h2LinkedEmployeeUser(): User
{
    $user = h2MustChangeUser([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);

    Employee::factory()->create([
        'user_id' => $user->id,
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return $user;
}

it('A adds the must_change_password column to users', function () {
    expect(Schema::hasColumn('users', 'must_change_password'))->toBeTrue();
});

it('B keeps must_change_password not nullable', function () {
    $user = h2MustChangeUser();

    expect(fn () => DB::table('users')->where('id', $user->id)->update(['must_change_password' => null]))
        ->toThrow(QueryException::class);

    expect($user->refresh()->must_change_password)->toBeFalse();
});

it('C defaults must_change_password to false for new users', function () {
    $user = h2MustChangeUser();
    $rawValue = DB::table('users')->where('id', $user->id)->value('must_change_password');

    expect($user->refresh()->must_change_password)->toBeFalse()
        ->and((int) $rawValue)->toBe(0);
});

it('D casts must_change_password to a strict boolean', function (int $rawValue, bool $expected) {
    $user = h2MustChangeUser();

    DB::table('users')->where('id', $user->id)->update(['must_change_password' => $rawValue]);

    expect($user->refresh()->must_change_password)->toBe($expected);
})->with([
    'false' => [0, false],
    'true' => [1, true],
]);

it('E reads the temporary password flag through the model helper', function (bool $flag) {
    $user = h2MustChangeUser();
    $user->must_change_password = $flag;
    $user->save();

    expect($user->mustChangePassword())->toBe($flag)
        ->and($user->refresh()->mustChangePassword())->toBe($flag);
})->with([
    'false' => [false],
    'true' => [true],
]);

it('F defaults the flag to false for every existing role', function (string $role) {
    $user = h2MustChangeUser([
        'role' => $role,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    expect($user->refresh()->must_change_password)->toBeFalse();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin' => [User::ROLE_ADMIN],
    'tu unit' => [User::ROLE_TU_UNIT],
    'employee' => [User::ROLE_EMPLOYEE],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('G lets trusted model writes change the flag without exposing mass assignment', function () {
    $user = h2MustChangeUser();

    expect(in_array('must_change_password', $user->getFillable(), true))->toBeFalse();

    $massAssigned = User::create([
        'name' => 'H2 Mass Assignment',
        'email' => 'h2-mass-assignment@example.test',
        'password' => 'password',
        'role' => User::ROLE_ADMIN,
        'must_change_password' => true,
    ]);

    expect($massAssigned->refresh()->must_change_password)->toBeFalse();

    $user->must_change_password = true;
    $user->save();

    expect($user->refresh()->must_change_password)->toBeTrue()
        ->and((int) DB::table('users')->where('id', $user->id)->value('must_change_password'))->toBe(1);
});

it('H keeps the existing password hash cast working', function () {
    $user = h2MustChangeUser();

    expect($user->password)->not->toBe('password')
        ->and(Hash::check('password', $user->password))->toBeTrue();
});

it('I leaves is_active untouched by the new flag', function (bool $isActive) {
    $user = h2MustChangeUser(['is_active' => $isActive]);
    $before = (int) DB::table('users')->where('id', $user->id)->value('is_active');

    $user->must_change_password = true;
    $user->save();

    expect($user->refresh()->is_active)->toBe($isActive)
        ->and((int) DB::table('users')->where('id', $user->id)->value('is_active'))->toBe($before);
})->with([
    'active' => [true],
    'inactive' => [false],
]);

it('J preserves role helpers and labels while the flag exists', function () {
    $admin = h2MustChangeUser(['role' => User::ROLE_ADMIN]);
    $kepegawaian = h2MustChangeUser(['role' => User::ROLE_ADMIN_KEPEGAWAIAN]);
    $tuUnit = h2MustChangeUser([
        'role' => User::ROLE_TU_UNIT,
        'school_level' => SchoolLevel::SD,
    ]);
    $employee = h2MustChangeUser(['role' => User::ROLE_EMPLOYEE]);

    expect($admin->isAdmin())->toBeTrue()
        ->and($admin->isAdminKepegawaian())->toBeFalse()
        ->and($admin->canManageKepegawaian())->toBeTrue()
        ->and($admin->roleLabel())->toBe('Admin')
        ->and($kepegawaian->isAdmin())->toBeFalse()
        ->and($kepegawaian->isAdminKepegawaian())->toBeTrue()
        ->and($kepegawaian->canManageKepegawaian())->toBeTrue()
        ->and($kepegawaian->roleLabel())->toBe('Admin Kepegawaian')
        ->and($tuUnit->canManageKepegawaian())->toBeFalse()
        ->and($tuUnit->roleLabel())->toBe('TU Unit')
        ->and($employee->canManageKepegawaian())->toBeFalse()
        ->and($employee->roleLabel())->toBe('Pegawai');
});

it('K lets existing users log in without setting the flag manually', function (string $role, string $landingRoute) {
    $user = match ($role) {
        User::ROLE_EMPLOYEE => h2LinkedEmployeeUser(),
        User::ROLE_TU_UNIT => h2MustChangeUser([
            'role' => $role,
            'school_level' => SchoolLevel::SD,
        ]),
        default => h2MustChangeUser(['role' => $role]),
    };

    expect($user->refresh()->must_change_password)->toBeFalse();

    $this->post(route('login'), [
        'email' => $user->isEmployee() ? $user->employee->employee_number : $user->email,
        'password' => 'password',
    ])->assertRedirect(route($landingRoute, absolute: false));

    $this->assertAuthenticatedAs($user);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'dashboard'],
    'admin' => [User::ROLE_ADMIN, 'dashboard'],
    'tu unit' => [User::ROLE_TU_UNIT, 'siswa.index'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, 'employees.index'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee.home'],
]);

it('L does not force a password change redirect in this batch', function () {
    $user = h2MustChangeUser(['role' => User::ROLE_ADMIN]);
    $user->must_change_password = true;
    $user->save();

    expect($user->refresh()->mustChangePassword())->toBeTrue();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('dashboard', absolute: false));
    expect($response->headers->get('Location'))->not->toContain('password');

    $this->assertAuthenticatedAs($user);
});

it('M keeps existing login rejection rules for admin, TU, and employee', function (string $role) {
    $user = h2MustChangeUser([
        'role' => $role,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
        'is_active' => false,
    ]);

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
})->with([
    'admin' => [User::ROLE_ADMIN],
    'tu unit' => [User::ROLE_TU_UNIT],
    'employee' => [User::ROLE_EMPLOYEE],
]);
