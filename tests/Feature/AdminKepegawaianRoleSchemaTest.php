<?php

use App\Models\Employee;
use App\Models\JemputanDriver;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

it('exposes the admin kepegawaian role constant and label', function () {
    expect(User::ROLE_ADMIN_KEPEGAWAIAN)->toBe('admin_kepegawaian');

    $user = User::factory()->adminKepegawaian()->create();

    expect($user->role)->toBe(User::ROLE_ADMIN_KEPEGAWAIAN)
        ->and($user->roleLabel())->toBe('Admin Kepegawaian');
});

it('keeps admin kepegawaian out of the existing role helpers', function () {
    $user = User::factory()->adminKepegawaian()->create();

    expect($user->isAdminKepegawaian())->toBeTrue()
        ->and($user->isAdmin())->toBeFalse()
        ->and($user->isSuperAdmin())->toBeFalse()
        ->and($user->isTuUnit())->toBeFalse()
        ->and($user->isEmployee())->toBeFalse();
});

it('keeps the existing role helpers unchanged', function () {
    $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $tuUnit = User::factory()->create(['role' => User::ROLE_TU_UNIT]);
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

    expect($superAdmin->isSuperAdmin())->toBeTrue()
        ->and($superAdmin->isAdminKepegawaian())->toBeFalse()
        ->and($admin->isAdmin())->toBeTrue()
        ->and($admin->isAdminKepegawaian())->toBeFalse()
        ->and($tuUnit->isTuUnit())->toBeTrue()
        ->and($tuUnit->isAdminKepegawaian())->toBeFalse()
        ->and($employee->isEmployee())->toBeTrue()
        ->and($employee->isAdminKepegawaian())->toBeFalse();
});

it('limits the kepegawaian capability to active supported roles', function () {
    $cases = [
        User::ROLE_SUPER_ADMIN => true,
        User::ROLE_ADMIN => true,
        User::ROLE_ADMIN_KEPEGAWAIAN => true,
        User::ROLE_TU_UNIT => false,
        User::ROLE_EMPLOYEE => false,
    ];

    foreach ($cases as $role => $expected) {
        $user = User::factory()->create(['role' => $role]);

        expect($user->canManageKepegawaian())->toBe($expected);
    }

    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN] as $role) {
        $inactiveUser = User::factory()->create([
            'role' => $role,
            'is_active' => false,
        ]);

        expect($inactiveUser->canManageKepegawaian())->toBeFalse();
    }
});

it('keeps every role value and the default role after the migration', function () {
    foreach ([
        User::ROLE_SUPER_ADMIN,
        User::ROLE_ADMIN,
        User::ROLE_TU_UNIT,
        User::ROLE_EMPLOYEE,
        User::ROLE_ADMIN_KEPEGAWAIAN,
    ] as $role) {
        $user = User::factory()->create(['role' => $role]);

        expect($user->refresh()->role)->toBe($role);
    }

    $defaultUserId = DB::table('users')->insertGetId([
        'name' => 'Default Role User',
        'email' => 'default-kepegawaian-role@annur.test',
        'password' => Str::random(60),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(User::query()->findOrFail($defaultUserId)->role)->toBe(User::ROLE_ADMIN);
});

it('refuses to roll back the admin kepegawaian role while accounts exist', function () {
    $user = User::factory()->adminKepegawaian()->create();
    $migration = require database_path('migrations/2026_11_23_130633_add_admin_kepegawaian_role_to_users_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and($user->fresh()?->role)->toBe(User::ROLE_ADMIN_KEPEGAWAIAN);
});

it('does not grant non-kepegawaian authorizations to admin kepegawaian', function () {
    $adminKepegawaian = User::factory()->adminKepegawaian()->create();
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

    expect(Gate::forUser($adminKepegawaian)->denies('manage-accounts'))->toBeTrue()
        ->and(Gate::forUser($adminKepegawaian)->allows('viewAny', Employee::class))->toBeTrue()
        ->and(Gate::forUser($adminKepegawaian)->denies('viewAny', Student::class))->toBeTrue()
        ->and(Gate::forUser($adminKepegawaian)->denies('viewAny', JemputanDriver::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('viewAny', Employee::class))->toBeTrue()
        ->and(Gate::forUser($admin)->denies('manage-accounts'))->toBeTrue()
        ->and(Gate::forUser($superAdmin)->allows('manage-accounts'))->toBeTrue();
});
