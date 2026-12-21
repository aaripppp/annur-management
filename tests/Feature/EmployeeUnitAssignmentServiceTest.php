<?php

use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Services\EmployeeUnitAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function employeeAssignmentService(): EmployeeUnitAssignmentService
{
    return app(EmployeeUnitAssignmentService::class);
}

it('supports multiple units and half-open adjacent periods', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();

    $first = $service->assign($employee->id, $firstUnit->id, '2026-01-01', '2026-02-01', true);
    $adjacent = $service->assign($employee->id, $firstUnit->id, '2026-02-01', '2026-03-01', true);
    $parallelUnit = $service->assign($employee->id, $secondUnit->id, '2026-01-15', null, false);

    expect($first->effective_from->toDateString())->toBe('2026-01-01')
        ->and($first->effective_until?->toDateString())->toBe('2026-02-01')
        ->and($adjacent->effective_from->toDateString())->toBe('2026-02-01')
        ->and($parallelUnit->school_unit_id)->toBe($secondUnit->id)
        ->and($employee->unitAssignments()->count())->toBe(3);
});

it('rejects overlap on the same unit without deleting existing history', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $existing = $service->assign($employee->id, $unit->id, '2026-01-01', '2026-03-01');

    expect(fn () => $service->assign($employee->id, $unit->id, '2026-02-01', '2026-04-01'))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1)
        ->and(EmployeeUnit::query()->firstOrFail()->is($existing))->toBeTrue();
});

it('rejects overlapping primary units even when the units differ', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $service->assign($employee->id, $firstUnit->id, '2026-01-01', null, true);

    expect(fn () => $service->assign($employee->id, $secondUnit->id, '2026-02-01', null, true))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);
});

it('validates assignments against the inclusive employment end date', function () {
    $employee = Employee::factory()->create([
        'joined_at' => '2026-01-01',
        'ended_at' => '2026-12-31',
    ]);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();

    $valid = $service->assign($employee->id, $unit->id, '2026-01-01', '2027-01-01');

    expect($valid->effective_until?->toDateString())->toBe('2027-01-01');

    expect(fn () => $service->assign(
        $employee->id,
        SchoolUnit::factory()->create()->id,
        '2025-12-31',
        '2026-02-01',
    ))->toThrow(ValidationException::class)
        ->and(fn () => $service->assign(
            $employee->id,
            SchoolUnit::factory()->create()->id,
            '2026-12-31',
            null,
        ))->toThrow(ValidationException::class)
        ->and(fn () => $service->assign(
            $employee->id,
            SchoolUnit::factory()->create()->id,
            '2027-01-01',
            '2027-02-01',
        ))->toThrow(ValidationException::class);
});

it('rejects an empty or reversed effective period', function (string $until) {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();

    expect(fn () => employeeAssignmentService()->assign(
        $employee->id,
        $unit->id,
        '2026-02-01',
        $until,
    ))->toThrow(ValidationException::class);
})->with([
    'empty half-open period' => '2026-02-01',
    'reversed period' => '2026-01-31',
]);

it('serializes repeated assignment attempts around the locked employee aggregate', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();

    $service->assign($employee->id, $unit->id, '2026-01-01', null, true);

    expect(fn () => $service->assign($employee->id, $unit->id, '2026-01-01', null, true))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);
});

it('retains assignment history when an employee is deactivated', function () {
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $assignment = employeeAssignmentService()->assign($employee->id, $unit->id, '2026-01-01');

    $employee->update(['is_active' => false]);

    expect($assignment->fresh())->not->toBeNull()
        ->and($employee->fresh()->is_active)->toBeFalse();
});

it('cancels a mistaken same-day assignment when no dependencies exist', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01');

    expect(EmployeeUnit::query()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

it('rejects same-day cancellation when attendance dependency exists', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    DB::table('employee_attendances')->insert([
        'employee_id' => $employee->id,
        'work_date' => '2026-03-01',
        'occurrence_key' => 'regular:2026-03-01',
        'attendance_source' => 'regular_schedule',
        'scheduled_start_at' => '2026-03-01 07:00:00',
        'scheduled_end_at' => '2026-03-01 15:00:00',
        'late_tolerance_minutes' => 10,
        'school_unit_id' => $unit->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01'))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);

    CarbonImmutable::setTestNow();
});

it('allows same-day cancellation when only draft payroll exists in the affected period', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    DB::table('payrolls')->insert([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 3,
        'period_start_date' => '2026-02-26',
        'period_end_date' => '2026-03-25',
        'employee_number' => $employee->employee_number ?? 'EMP-1',
        'employee_name' => $employee->name,
        'position' => null,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code ?? 'U1',
        'primary_unit_name' => $unit->name ?? 'Unit',
        'status' => 'draft',
        'payment_status' => 'unpaid',
        'total_earnings' => 0,
        'total_deductions' => 0,
        'net_amount' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01');

    expect(EmployeeUnit::query()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

it('rejects same-day cancellation when final unpaid payroll exists in the affected period', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    DB::table('payrolls')->insert([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 3,
        'period_start_date' => '2026-02-26',
        'period_end_date' => '2026-03-25',
        'employee_number' => $employee->employee_number ?? 'EMP-1',
        'employee_name' => $employee->name,
        'position' => null,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code ?? 'U1',
        'primary_unit_name' => $unit->name ?? 'Unit',
        'status' => 'final',
        'payment_status' => 'unpaid',
        'total_earnings' => 0,
        'total_deductions' => 0,
        'net_amount' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01'))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);

    CarbonImmutable::setTestNow();
});

it('rejects same-day cancellation when final paid payroll exists in the affected period', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    DB::table('payrolls')->insert([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 3,
        'period_start_date' => '2026-02-26',
        'period_end_date' => '2026-03-25',
        'employee_number' => $employee->employee_number ?? 'EMP-1',
        'employee_name' => $employee->name,
        'position' => null,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code ?? 'U1',
        'primary_unit_name' => $unit->name ?? 'Unit',
        'status' => 'final',
        'payment_status' => 'paid',
        'total_earnings' => 0,
        'total_deductions' => 0,
        'net_amount' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01'))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);

    CarbonImmutable::setTestNow();
});

it('does not cancel a historical placement that is not a same-day mistaken entry', function () {
    CarbonImmutable::setTestNow('2026-03-02 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', null, true);

    expect(fn () => $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01'))
        ->toThrow(ValidationException::class);

    expect(EmployeeUnit::query()->count())->toBe(1);

    CarbonImmutable::setTestNow();
});

it('cancels a same-day assignment that already has a scheduled end when no dependencies exist', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', '2026-04-01', true);

    $service->cancelMistakenSameDayAssignment($employee->id, $assignment->id, '2026-03-01');

    expect(EmployeeUnit::query()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

it('shortens a scheduled-end assignment to the reference date when no dependencies exist in the removed range', function () {
    CarbonImmutable::setTestNow('2026-03-05 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', '2026-04-01', true);

    $service->removeAssignmentFromDate($employee->id, $assignment->id, '2026-03-05');

    $updated = EmployeeUnit::query()->findOrFail($assignment->id);

    expect($updated->effective_from->toDateString())->toBe('2026-03-01')
        ->and($updated->effective_until?->toDateString())->toBe('2026-03-05');

    // effective_until is exclusive: active before reference date, not active on reference date.
    expect(EmployeeUnit::query()->whereKey($updated->id)->whereDate('effective_from', '<=', '2026-03-04')->where(function ($q) {
        $q->whereNull('effective_until')->orWhereDate('effective_until', '>', '2026-03-04');
    })->exists())->toBeTrue();
    expect(EmployeeUnit::query()->whereKey($updated->id)->whereDate('effective_from', '<=', '2026-03-05')->where(function ($q) {
        $q->whereNull('effective_until')->orWhereDate('effective_until', '>', '2026-03-05');
    })->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});

it('rejects shortening a scheduled-end assignment when dependency exists in the removed range', function () {
    CarbonImmutable::setTestNow('2026-03-05 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $unit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();
    $assignment = $service->assign($employee->id, $unit->id, '2026-03-01', '2026-04-01', true);

    DB::table('employee_attendance_daily_decisions')->insert([
        'employee_id' => $employee->id,
        'work_date' => '2026-03-06',
        'administrative_status' => 'present',
        'reason' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $service->removeAssignmentFromDate($employee->id, $assignment->id, '2026-03-05'))
        ->toThrow(ValidationException::class);

    $unchanged = EmployeeUnit::query()->findOrFail($assignment->id);
    expect($unchanged->effective_until?->toDateString())->toBe('2026-04-01');

    CarbonImmutable::setTestNow();
});

it('supports same-day correction in a multi-unit case by canceling only the mistaken assignment', function () {
    CarbonImmutable::setTestNow('2026-03-01 08:00:00');

    $employee = Employee::factory()->create(['joined_at' => '2026-01-01']);
    $correctUnit = SchoolUnit::factory()->create();
    $wrongUnit = SchoolUnit::factory()->create();
    $service = employeeAssignmentService();

    $correct = $service->assign($employee->id, $correctUnit->id, '2026-03-01', null, true);
    $wrong = $service->assign($employee->id, $wrongUnit->id, '2026-03-01', null, false);

    $service->cancelMistakenSameDayAssignment($employee->id, $wrong->id, '2026-03-01');

    expect(EmployeeUnit::query()->count())->toBe(1)
        ->and(EmployeeUnit::query()->firstOrFail()->is($correct))->toBeTrue()
        ->and(EmployeeUnit::query()->firstOrFail()->is_primary)->toBeTrue();

    CarbonImmutable::setTestNow();
});
