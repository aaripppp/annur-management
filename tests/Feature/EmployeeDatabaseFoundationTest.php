<?php

use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps existing user roles and default while accepting employee', function () {
    foreach ([
        User::ROLE_SUPER_ADMIN,
        User::ROLE_ADMIN,
        User::ROLE_TU_UNIT,
        User::ROLE_EMPLOYEE,
    ] as $role) {
        $user = User::factory()->create(['role' => $role]);

        expect($user->refresh()->role)->toBe($role);
    }

    $defaultUserId = DB::table('users')->insertGetId([
        'name' => 'Default Role User',
        'email' => 'default-role@annur.test',
        'password' => 'hashed-password',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(User::query()->findOrFail($defaultUserId)->role)->toBe(User::ROLE_ADMIN);
});

it('exposes employee role helpers and relationship', function () {
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    expect($user->isEmployee())->toBeTrue()
        ->and($user->roleLabel())->toBe('Pegawai')
        ->and($user->employee->is($employee))->toBeTrue()
        ->and($employee->user->is($user))->toBeTrue();
});

it('refuses to roll back the employee role while employee accounts exist', function () {
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $migration = require database_path('migrations/2026_11_18_082502_add_employee_role_to_users_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and($user->fresh()?->role)->toBe(User::ROLE_EMPLOYEE);
});

it('allows a nullable user link and enforces unique employee identity fields', function () {
    $first = Employee::factory()->create([
        'user_id' => null,
        'employee_number' => 'PEG-001',
    ]);
    $second = Employee::factory()->create([
        'user_id' => null,
        'employee_number' => 'PEG-002',
    ]);

    expect($first->user_id)->toBeNull()
        ->and($second->user_id)->toBeNull();

    expect(fn () => Employee::factory()->create(['employee_number' => 'PEG-001']))
        ->toThrow(QueryException::class);

    $user = User::factory()->create();
    Employee::factory()->create(['user_id' => $user->id]);

    expect(fn () => Employee::factory()->create(['user_id' => $user->id]))
        ->toThrow(QueryException::class);
});

it('keeps the employee and nulls its account link when the user is deleted', function () {
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $user->delete();

    expect($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()?->user_id)->toBeNull();
});

it('casts employment fields and rejects an invalid employment period', function () {
    $employee = Employee::factory()->create([
        'employment_type' => EmploymentType::Teacher,
        'joined_at' => '2026-01-01',
        'ended_at' => '2026-12-31',
        'is_active' => true,
    ]);

    expect($employee->employment_type)->toBe(EmploymentType::Teacher)
        ->and($employee->joined_at->toDateString())->toBe('2026-01-01')
        ->and($employee->ended_at?->toDateString())->toBe('2026-12-31')
        ->and($employee->is_active)->toBeTrue();

    expect(fn () => Employee::factory()->create([
        'joined_at' => '2026-02-01',
        'ended_at' => '2026-01-31',
    ]))->toThrow(InvalidArgumentException::class);
});

it('normalizes school unit codes and enforces uniqueness', function () {
    $unit = SchoolUnit::factory()->create(['code' => '  smp  ']);

    expect($unit->code)->toBe('SMP');

    expect(fn () => SchoolUnit::factory()->create(['code' => 'smp']))
        ->toThrow(QueryException::class);
});

it('exposes employee assignment relationships for multiple units', function () {
    $employee = Employee::factory()->create();
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $firstAssignment = EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $firstUnit->id,
    ]);
    $secondAssignment = EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $secondUnit->id,
    ]);

    expect($employee->unitAssignments)->toHaveCount(2)
        ->and($firstAssignment->employee->is($employee))->toBeTrue()
        ->and($firstAssignment->schoolUnit->is($firstUnit))->toBeTrue()
        ->and($firstUnit->employeeAssignments->first()->is($firstAssignment))->toBeTrue()
        ->and($secondAssignment->schoolUnit->is($secondUnit))->toBeTrue();
});

it('enforces unique employee unit start dates at the database level', function () {
    $assignment = EmployeeUnit::factory()->create([
        'effective_from' => '2026-01-01',
    ]);

    expect(fn () => EmployeeUnit::factory()->create([
        'employee_id' => $assignment->employee_id,
        'school_unit_id' => $assignment->school_unit_id,
        'effective_from' => '2026-01-01',
    ]))->toThrow(QueryException::class);
});

it('restricts deleting employee and school unit records with assignment history', function () {
    $assignment = EmployeeUnit::factory()->create();

    expect(fn () => $assignment->employee()->firstOrFail()->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => $assignment->schoolUnit()->firstOrFail()->delete())
        ->toThrow(QueryException::class);

    expect(EmployeeUnit::query()->whereKey($assignment->id)->exists())->toBeTrue();
});

it('adds only employee foundation tables without changing financial or jemputan foundations', function () {
    expect(Schema::hasColumns('employees', [
        'user_id',
        'employee_number',
        'employment_type',
        'joined_at',
        'ended_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('school_units', ['code', 'name', 'is_active']))->toBeTrue()
        ->and(Schema::hasColumns('employee_units', [
            'employee_id',
            'school_unit_id',
            'effective_from',
            'effective_until',
            'is_primary',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('payments', ['student_id', 'bank_id', 'total_amount', 'created_by']))->toBeTrue()
        ->and(Schema::hasColumns('student_bills', ['student_id', 'payment_type_id', 'amount']))->toBeTrue()
        ->and(Schema::hasColumns('jemputan_drivers', ['name', 'phone', 'is_active']))->toBeTrue()
        ->and(Schema::hasColumns('jemputan_driver_salary_allocations', [
            'student_id',
            'jemputan_driver_id',
            'allocated_amount',
        ]))->toBeTrue();
});
