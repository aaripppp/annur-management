<?php

use App\Enums\EmploymentType;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeScheduleResolver;
use App\Services\EmployeeUnitAssignmentService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function f1RegressionAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

it('keeps existing employee management creation behavior intact', function () {
    Livewire::actingAs(f1RegressionAdmin())
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'REG-EMP-1')
        ->set('name', 'Regresi Pegawai')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2025-01-01')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect(Employee::query()->where('employee_number', 'REG-EMP-1')->first())
        ->name->toBe('Regresi Pegawai');
});

it('keeps existing employee account creation intact', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);

    $user = app(EmployeeAccountService::class)->create(
        $employee->id,
        'regresi@example.test',
        'rahasia123',
    );

    expect($user->email)->toBe('regresi@example.test')
        ->and($employee->refresh()->user_id)->toBe($user->id);
});

it('keeps master unit and unit assignment behavior intact', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();

    $assignment = app(EmployeeUnitAssignmentService::class)->assign(
        $employee->id,
        $unit->id,
        '2026-11-19',
        null,
        true,
    );

    expect($assignment->school_unit_id)->toBe($unit->id)
        ->and(EmployeeUnit::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('keeps the existing schedule resolver working without attendance group data', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();

    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 4,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-11-01',
        'revision_key' => (string) Str::uuid(),
    ]);

    $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-19');

    expect($resolved['is_working_day'])->toBeTrue()
        ->and($resolved['source_type'])->toBe('weekly_schedule');
});
