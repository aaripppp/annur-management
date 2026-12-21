<?php

use App\Enums\PayrollCalculationMethod;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Services\EmployeePayrollConfigurationService;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

function payrollConfigurationComponent(
    PayrollCalculationMethod $method = PayrollCalculationMethod::ManualQuantityXRate,
    array $attributes = [],
): PayrollComponent {
    return PayrollComponent::factory()->create([
        'calculation_method' => $method,
        'tu_can_input_quantity' => $method->usesQuantity(),
        ...$attributes,
    ]);
}

it('creates and updates one payroll configuration without duplicate records', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $component = payrollConfigurationComponent();

    $created = $service->saveComponent($employee, $component, [
        'rate' => '75000.50',
    ]);
    $updated = $service->saveComponent($employee, $component, [
        'rate' => '80000',
    ]);

    expect($created->is($updated))->toBeTrue()
        ->and($updated->rate)->toBe('80000.00')
        ->and(EmployeePayrollComponent::query()
            ->where('employee_id', $employee->id)
            ->where('payroll_component_id', $component->id)
            ->count())->toBe(1);
});

it('validates values for the four payroll calculation methods', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();

    $fixedMonthly = payrollConfigurationComponent(PayrollCalculationMethod::FixedMonthly);
    $fixed = $service->saveComponent($employee, $fixedMonthly, ['fixed_amount' => '500000']);
    $attendance = payrollConfigurationComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $attendanceConfiguration = $service->saveComponent($employee, $attendance, ['rate' => '25000']);
    $manualQuantity = payrollConfigurationComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $manualQuantityConfiguration = $service->saveComponent($employee, $manualQuantity, [
        'rate' => '30000',
    ]);
    $manualMonthly = payrollConfigurationComponent(PayrollCalculationMethod::ManualMonthlyAmount);
    $manualMonthlyConfiguration = $service->saveComponent($employee, $manualMonthly, ['fixed_amount' => '250000']);

    expect($fixed->fixed_amount)->toBe('500000.00')
        ->and($fixed->rate)->toBeNull()
        ->and($attendanceConfiguration->rate)->toBe('25000.00')
        ->and($attendanceConfiguration->fixed_amount)->toBeNull()
        ->and($manualQuantityConfiguration->rate)->toBe('30000.00')
        ->and($manualQuantityConfiguration->fixed_amount)->toBeNull()
        ->and($manualMonthlyConfiguration->rate)->toBeNull()
        ->and($manualMonthlyConfiguration->fixed_amount)->toBe('250000.00');

    expect(fn () => $service->saveComponent($employee, $fixedMonthly, [
        'fixed_amount' => '500000',
        'rate' => '1000',
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $attendance, [
            'rate' => '25000',
            'fixed_amount' => '1000',
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $manualQuantity, [
            'rate' => '30000',
            'fixed_amount' => '1000',
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $manualMonthly, [
            'rate' => '1000',
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $fixedMonthly, []))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $attendance, []))
        ->toThrow(ValidationException::class);
});

it('stores, updates, zeroes and clears a manual monthly amount', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $component = payrollConfigurationComponent(PayrollCalculationMethod::ManualMonthlyAmount);

    $created = $service->saveComponent($employee, $component, ['fixed_amount' => '1500000.50']);
    $updated = $service->saveComponent($employee, $component, ['fixed_amount' => '0']);

    expect($created->fixed_amount)->toBe('1500000.50')
        ->and($created->rate)->toBeNull()
        ->and($updated->fixed_amount)->toBe('0.00')
        ->and($updated->rate)->toBeNull();

    $cleared = $service->saveComponent($employee, $component, ['fixed_amount' => ' ']);

    expect($cleared->fixed_amount)->toBeNull()
        ->and($cleared->rate)->toBeNull()
        ->and(fn () => $service->saveComponent($employee, $component, ['fixed_amount' => '-0.01']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $component, ['rate' => '1000']))
        ->toThrow(ValidationException::class);
});

it('rejects negative values, excessive precision and float money values', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $component = payrollConfigurationComponent();

    expect(fn () => $service->saveComponent($employee, $component, ['rate' => '-0.01']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $component, ['rate' => '1000.123']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveComponent($employee, $component, ['rate' => 1000.5]))
        ->toThrow(ValidationException::class)
        ->and(EmployeePayrollComponent::query()->count())->toBe(0);
});

it('syncs multiple components while preserving missing configurations by default', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $quantityComponent = payrollConfigurationComponent();
    $fixedComponent = payrollConfigurationComponent(PayrollCalculationMethod::FixedMonthly);
    $preservedComponent = payrollConfigurationComponent(PayrollCalculationMethod::ManualMonthlyAmount);
    $service->saveComponent($employee, $preservedComponent, []);

    $synced = $service->syncComponents($employee, [
        ['payroll_component_id' => $quantityComponent->id, 'rate' => '15000'],
        ['payroll_component_id' => $fixedComponent->id, 'fixed_amount' => '250000'],
    ]);

    expect($synced->pluck('payroll_component_id')->sort()->values()->all())
        ->toBe(collect([$quantityComponent->id, $fixedComponent->id, $preservedComponent->id])->sort()->values()->all())
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(3);

    $replaced = $service->syncComponents($employee, [
        ['payroll_component_id' => $quantityComponent->id, 'rate' => '20000'],
    ], removeMissing: true);

    expect($replaced->pluck('payroll_component_id')->all())->toBe([$quantityComponent->id])
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and(EmployeePayrollComponent::query()
            ->where('employee_id', $employee->id)
            ->where('payroll_component_id', $quantityComponent->id)
            ->first()?->rate)->toBe('20000.00');
});

it('rejects duplicate component ids in a sync payload', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $component = payrollConfigurationComponent();

    expect(fn () => $service->syncComponents($employee, [
        ['payroll_component_id' => $component->id, 'rate' => '1000'],
        ['payroll_component_id' => $component->id, 'rate' => '2000'],
    ]))->toThrow(ValidationException::class)
        ->and(EmployeePayrollComponent::query()->count())->toBe(0);
});

it('rolls back every synced component when one write fails', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $firstComponent = payrollConfigurationComponent();
    $secondComponent = payrollConfigurationComponent(PayrollCalculationMethod::FixedMonthly);
    $eventName = 'eloquent.creating: '.EmployeePayrollComponent::class;
    Event::listen($eventName, function (EmployeePayrollComponent $configuration) use ($secondComponent): void {
        if ($configuration->payroll_component_id === $secondComponent->id) {
            throw new RuntimeException('Simulasi kegagalan penyimpanan komponen kedua.');
        }
    });

    try {
        expect(fn () => $service->syncComponents($employee, [
            ['payroll_component_id' => $firstComponent->id, 'rate' => '1000'],
            ['payroll_component_id' => $secondComponent->id, 'fixed_amount' => '500000'],
        ]))->toThrow(RuntimeException::class, 'Simulasi kegagalan penyimpanan komponen kedua.');
    } finally {
        Event::forget($eventName);
    }

    expect(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('removes only an explicit employee configuration and blocks new inactive additions', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $otherEmployee = Employee::factory()->create();
    $component = payrollConfigurationComponent();
    $service->saveComponent($employee, $component, ['rate' => '10000']);
    $service->saveComponent($otherEmployee, $component, ['rate' => '20000']);

    expect($service->removeComponent($employee, $component))->toBeTrue()
        ->and(EmployeePayrollComponent::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeePayrollComponent::query()->where('employee_id', $otherEmployee->id)->exists())->toBeTrue()
        ->and($component->fresh())->not->toBeNull();

    $inactiveComponent = payrollConfigurationComponent(attributes: ['is_active' => false]);

    expect(fn () => $service->saveComponent($employee, $inactiveComponent, ['rate' => '10000']))
        ->toThrow(ValidationException::class);
});

it('allows reading, updating and removing an existing configuration for an inactive component', function () {
    $service = app(EmployeePayrollConfigurationService::class);
    $employee = Employee::factory()->create();
    $component = payrollConfigurationComponent();
    $service->saveComponent($employee, $component, ['rate' => '10000']);
    $component->update(['is_active' => false]);

    $updated = $service->saveComponent($employee, $component, ['rate' => '12500']);

    expect($updated->rate)->toBe('12500.00')
        ->and($service->removeComponent($employee, $component))->toBeTrue()
        ->and($component->fresh())->not->toBeNull();
});
