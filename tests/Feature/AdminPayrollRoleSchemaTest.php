<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('exposes the admin payroll role constant factory and label', function () {
    expect(User::ROLE_ADMIN_PAYROLL)->toBe('admin_payroll');

    $user = User::factory()->adminPayroll()->create();

    expect($user->role)->toBe(User::ROLE_ADMIN_PAYROLL)
        ->and($user->roleLabel())->toBe('Admin Payroll')
        ->and($user->isAdminPayroll())->toBeTrue()
        ->and($user->isAdmin())->toBeFalse()
        ->and($user->isAdminKepegawaian())->toBeFalse()
        ->and($user->isSuperAdmin())->toBeFalse()
        ->and($user->isTuUnit())->toBeFalse()
        ->and($user->isEmployee())->toBeFalse();
});

it('keeps every role value and the default role after the migration', function () {
    foreach ([
        User::ROLE_SUPER_ADMIN,
        User::ROLE_ADMIN,
        User::ROLE_TU_UNIT,
        User::ROLE_EMPLOYEE,
        User::ROLE_ADMIN_KEPEGAWAIAN,
        User::ROLE_ADMIN_PAYROLL,
    ] as $role) {
        $user = User::factory()->create(['role' => $role]);

        expect($user->refresh()->role)->toBe($role);
    }

    $defaultUserId = DB::table('users')->insertGetId([
        'name' => 'Default Role User',
        'email' => 'default-payroll-role@annur.test',
        'password' => Str::random(60),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(User::query()->findOrFail($defaultUserId)->role)->toBe(User::ROLE_ADMIN);
});

it('refuses to roll back the admin payroll role while accounts exist', function () {
    $user = User::factory()->adminPayroll()->create();
    $migration = require database_path('migrations/2026_12_12_150000_add_admin_payroll_role_to_users_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and($user->fresh()?->role)->toBe(User::ROLE_ADMIN_PAYROLL);
});
