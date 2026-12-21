<?php

use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeUnitAssignmentService;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

it('rejects new assignments to inactive units', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create(['is_active' => false]);

    expect(fn () => app(EmployeeUnitAssignmentService::class)->assign(
        $employee->id,
        $unit->id,
        '2026-01-01',
    ))->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(0);
});

it('adds multi unit assignments through the management component service boundary', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $firstUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $secondUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id);

    foreach ([$firstUnit, $secondUnit] as $index => $unit) {
        $component
            ->call('openAssignmentForm')
            ->set('assignmentUnitId', (string) $unit->id)
            ->set('assignmentEffectiveFrom', '2026-01-01')
            ->set('assignmentEffectiveUntil', '')
            ->set('assignmentIsPrimary', $index === 0)
            ->call('saveAssignment')
            ->assertHasNoErrors();
    }

    expect($employee->unitAssignments()->count())->toBe(2)
        ->and($employee->unitAssignments()->where('is_primary', true)->value('school_unit_id'))->toBe($firstUnit->id);
});

it('ends an open assignment without deleting its history', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $assignment = app(EmployeeUnitAssignmentService::class)->assign(
        $employee->id,
        SchoolUnit::factory()->create()->id,
        '2026-01-01',
        null,
        true,
    );

    $ended = app(EmployeeUnitAssignmentService::class)->endAssignment(
        $employee->id,
        $assignment->id,
        '2026-06-01',
    );

    expect($ended->effective_until?->toDateString())->toBe('2026-06-01')
        ->and(EmployeeUnit::query()->whereKey($assignment->id)->exists())->toBeTrue()
        ->and(EmployeeUnit::query()->count())->toBe(1);
});

it('changes the primary unit by splitting periods and preserving prior history', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $service = app(EmployeeUnitAssignmentService::class);
    $service->assign($employee->id, $firstUnit->id, '2026-01-01', null, true);
    $target = $service->assign($employee->id, $secondUnit->id, '2026-01-01', null, false);

    $newPrimary = $service->changePrimary($employee->id, $target->id, '2026-06-01');

    expect($newPrimary->school_unit_id)->toBe($secondUnit->id)
        ->and($newPrimary->effective_from->toDateString())->toBe('2026-06-01')
        ->and($newPrimary->is_primary)->toBeTrue()
        ->and(EmployeeUnit::query()->count())->toBe(4);

    expect(EmployeeUnit::query()->where([
        'employee_id' => $employee->id,
        'school_unit_id' => $firstUnit->id,
        'is_primary' => true,
    ])->firstOrFail()->effective_until?->toDateString())->toBe('2026-06-01');

    expect(EmployeeUnit::query()->where([
        'employee_id' => $employee->id,
        'school_unit_id' => $firstUnit->id,
        'is_primary' => false,
    ])->firstOrFail()->effective_from->toDateString())->toBe('2026-06-01');

    expect(EmployeeUnit::query()->where([
        'employee_id' => $employee->id,
        'school_unit_id' => $secondUnit->id,
        'is_primary' => false,
    ])->firstOrFail()->effective_until?->toDateString())->toBe('2026-06-01');
});

it('rejects primary changes outside the target assignment period', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $target = app(EmployeeUnitAssignmentService::class)->assign(
        $employee->id,
        SchoolUnit::factory()->create()->id,
        '2026-03-01',
        '2026-05-01',
    );

    expect(fn () => app(EmployeeUnitAssignmentService::class)->changePrimary(
        $employee->id,
        $target->id,
        '2026-05-01',
    ))->toThrow(ValidationException::class);
});

it('rejects assignment IDs belonging to another employee', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $firstEmployee = Employee::factory()->create();
    $foreignAssignment = EmployeeUnit::factory()->create();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $firstEmployee->id)
        ->call('openEndAssignment', $foreignAssignment->id)
        ->assertNotFound();

    expect($foreignAssignment->fresh()->effective_until)->toBeNull();
});

it('rejects employee attempts to invoke assignment management actions directly', function () {
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ]);

    Livewire::actingAs($user)
        ->test(EmployeeManagement::class)
        ->assertForbidden();

    expect($employee->unitAssignments()->count())->toBe(0);
});
