<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceRecapService;
use App\Services\PayrollGenerationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

function pg6Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);
}

function pg6Employee(?SchoolUnit $unit = null, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));

    if ($unit !== null) {
        pg6AssignUnit($employee, $unit);
    }

    return $employee;
}

function pg6AssignUnit(
    Employee $employee,
    SchoolUnit $unit,
    string $from = '2025-01-01',
    ?string $until = null,
    bool $primary = true,
): EmployeeUnit {
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => $from,
        'effective_until' => $until,
        'is_primary' => $primary,
    ]);
}

function pg6Component(
    PayrollCalculationMethod $method,
    PayrollComponentType $type = PayrollComponentType::Earning,
    array $overrides = [],
): PayrollComponent {
    return PayrollComponent::factory()->create(array_merge([
        'type' => $type,
        'calculation_method' => $method,
        'tu_can_input_quantity' => $method->usesQuantity(),
        'is_active' => true,
    ], $overrides));
}

function pg6Attendance(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    string $checkIn,
    string $checkOut,
): EmployeeAttendance {
    return EmployeeAttendance::factory()->selectedShift($shift, $workDate)->create([
        'employee_id' => $employee->id,
        'check_in_at' => $checkIn,
        'check_out_at' => $checkOut,
    ]);
}

function pg6MarkAsSatpam(Employee $employee): void
{
    $group = AttendanceGroup::factory()->shift()->create([
        'code' => AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
}

it('generates all units and reports employees without a primary unit or bank account', function () {
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $withBank = pg6Employee($firstUnit);
    $withoutBank = pg6Employee($secondUnit);
    $withoutPrimaryUnit = pg6Employee();
    EmployeeBankAccount::factory()->create([
        'employee_id' => $withBank->id,
        'is_active' => true,
    ]);

    $summary = app(PayrollGenerationService::class)->generate(pg6Actor(), 2026, 12);

    expect($summary['candidate_count'])->toBe(3)
        ->and($summary['created_count'])->toBe(2)
        ->and($summary['existing_count'])->toBe(0)
        ->and($summary['skipped_count'])->toBe(1)
        ->and($summary['skipped_employees'][0]['employee_id'])->toBe($withoutPrimaryUnit->id)
        ->and($summary['skipped_employees'][0]['reason'])->toContain('Unit Utama')
        ->and($summary['employees_without_bank_account'])->toHaveCount(1)
        ->and($summary['employees_without_bank_account'][0]['employee_id'])->toBe($withoutBank->id)
        ->and(Payroll::query()->where('employee_id', $withBank->id)->exists())->toBeTrue()
        ->and(Payroll::query()->where('employee_id', $withoutBank->id)->exists())->toBeTrue()
        ->and(Payroll::query()->where('employee_id', $withoutPrimaryUnit->id)->exists())->toBeFalse();
});

it('filters by the primary unit at period end when the unit changes mid-period', function () {
    $oldUnit = SchoolUnit::factory()->create();
    $newUnit = SchoolUnit::factory()->create();
    $employee = pg6Employee();
    pg6AssignUnit($employee, $oldUnit, '2025-01-01', '2026-12-10');
    pg6AssignUnit($employee, $newUnit, '2026-12-10');
    $service = app(PayrollGenerationService::class);
    $actor = pg6Actor(User::ROLE_ADMIN_PAYROLL);

    $oldUnitSummary = $service->generate($actor, 2026, 12, $oldUnit->id);
    $newUnitSummary = $service->generate($actor, 2026, 12, $newUnit->id);
    $payroll = Payroll::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($oldUnitSummary['candidate_count'])->toBe(0)
        ->and($oldUnitSummary['created_count'])->toBe(0)
        ->and($newUnitSummary['candidate_count'])->toBe(1)
        ->and($newUnitSummary['created_count'])->toBe(1)
        ->and($payroll->primary_unit_id)->toBe($newUnit->id)
        ->and($payroll->primary_unit_code)->toBe($newUnit->code)
        ->and($payroll->primary_unit_name)->toBe($newUnit->name);
});

it('generates only active employees whose employment has started and preserves inactive payroll history', function () {
    $unit = SchoolUnit::factory()->create();
    $activeEmployee = pg6Employee($unit, ['name' => 'Pegawai Aktif']);
    $inactiveEmployee = pg6Employee($unit, [
        'name' => 'Pegawai Nonaktif',
        'is_active' => false,
        'ended_at' => null,
    ]);
    $futureEmployee = pg6Employee($unit, [
        'name' => 'Pegawai Belum Mulai',
        'joined_at' => '2026-12-26',
    ]);
    $inactivePayroll = Payroll::factory()->create([
        'employee_id' => $inactiveEmployee->id,
        'primary_unit_id' => $unit->id,
        'period_year' => 2026,
        'period_month' => 11,
        'period_start_date' => '2026-10-26',
        'period_end_date' => '2026-11-25',
        'employee_name' => 'Snapshot Pegawai Nonaktif',
        'total_earnings' => '765432.10',
        'net_amount' => '765432.10',
    ]);

    $service = app(PayrollGenerationService::class);
    $actor = pg6Actor();
    $firstSummary = $service->generate($actor, 2026, 12);
    $secondSummary = $service->generate($actor, 2026, 12);

    expect($firstSummary['candidate_count'])->toBe(1)
        ->and($firstSummary['created_count'])->toBe(1)
        ->and($firstSummary['existing_count'])->toBe(0)
        ->and($secondSummary['candidate_count'])->toBe(1)
        ->and($secondSummary['created_count'])->toBe(0)
        ->and($secondSummary['existing_count'])->toBe(1)
        ->and(Payroll::query()->where('employee_id', $activeEmployee->id)->where('period_year', 2026)->where('period_month', 12)->count())->toBe(1)
        ->and(Payroll::query()->where('employee_id', $inactiveEmployee->id)->where('period_year', 2026)->where('period_month', 12)->exists())->toBeFalse()
        ->and(Payroll::query()->where('employee_id', $futureEmployee->id)->exists())->toBeFalse()
        ->and($inactivePayroll->fresh()->employee_name)->toBe('Snapshot Pegawai Nonaktif')
        ->and($inactivePayroll->fresh()->net_amount)->toBe('765432.10');
});

it('calculates all four component methods partial configuration and payroll totals', function () {
    $unit = SchoolUnit::factory()->create();
    $employee = pg6Employee($unit, [
        'employee_number' => 'PAY-FOUR-METHODS',
        'name' => 'Pegawai Empat Metode',
        'position' => 'Guru',
    ]);
    $fixed = pg6Component(PayrollCalculationMethod::FixedMonthly, overrides: ['sort_order' => 1]);
    $attendance = pg6Component(PayrollCalculationMethod::AttendanceQuantityXRate, overrides: ['sort_order' => 2]);
    $manualQuantity = pg6Component(PayrollCalculationMethod::ManualQuantityXRate, overrides: ['sort_order' => 3]);
    $manualAmount = pg6Component(
        PayrollCalculationMethod::ManualMonthlyAmount,
        PayrollComponentType::Deduction,
        ['sort_order' => 4],
    );
    $unconfiguredComponent = pg6Component(
        PayrollCalculationMethod::FixedMonthly,
        overrides: ['sort_order' => 5],
    );
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $fixed->id,
        'rate' => null,
        'fixed_amount' => '1000000.00',
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $attendance->id,
        'rate' => '100.25',
        'fixed_amount' => null,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $manualQuantity->id,
        'rate' => '500.25',
        'fixed_amount' => null,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $manualAmount->id,
        'rate' => null,
        'fixed_amount' => '1500.50',
    ]);
    $shift = WorkShift::factory()->create();
    foreach ([1, 2, 3] as $day) {
        $date = '2026-12-0'.$day;
        pg6Attendance($employee, $shift, $date, $date.' 07:00:00', $date.' 16:00:00');
    }

    app(PayrollGenerationService::class)->generate(pg6Actor(), 2026, 12);

    $payroll = Payroll::query()->with('items')->where('employee_id', $employee->id)->firstOrFail();
    $items = $payroll->items->keyBy('payroll_component_id');

    expect($payroll->employee_number)->toBe('PAY-FOUR-METHODS')
        ->and($payroll->employee_name)->toBe('Pegawai Empat Metode')
        ->and($payroll->position)->toBe('Guru')
        ->and($payroll->period_start_date->toDateString())->toBe('2026-11-26')
        ->and($payroll->period_end_date->toDateString())->toBe('2026-12-25')
        ->and($payroll->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payroll->bank_snapshot_at)->toBeNull()
        ->and($items)->toHaveCount(5)
        ->and($payroll->items()->orderBy('sort_order')->pluck('payroll_component_id')->all())
        ->toBe([$fixed->id, $attendance->id, $manualQuantity->id, $manualAmount->id, $unconfiguredComponent->id])
        ->and($items[$fixed->id]->quantity)->toBeNull()
        ->and($items[$fixed->id]->rate)->toBeNull()
        ->and($items[$fixed->id]->amount)->toBe('1000000.00')
        ->and($items[$attendance->id]->quantity)->toBe('3.00')
        ->and($items[$attendance->id]->rate)->toBe('100.25')
        ->and($items[$attendance->id]->amount)->toBe('300.75')
        ->and($items[$manualQuantity->id]->quantity)->toBe('0.00')
        ->and($items[$manualQuantity->id]->rate)->toBe('500.25')
        ->and($items[$manualQuantity->id]->amount)->toBe('0.00')
        ->and($items[$manualAmount->id]->quantity)->toBeNull()
        ->and($items[$manualAmount->id]->rate)->toBeNull()
        ->and($items[$manualAmount->id]->amount)->toBe('1500.50')
        ->and($items[$unconfiguredComponent->id]->amount)->toBe('0.00')
        ->and($payroll->total_earnings)->toBe('1000300.75')
        ->and($payroll->total_deductions)->toBe('1500.50')
        ->and($payroll->net_amount)->toBe('998800.25');
});

it('generates zero values when every configuration attendance and bank account are empty', function () {
    $employee = pg6Employee(SchoolUnit::factory()->create());
    $fixed = pg6Component(PayrollCalculationMethod::FixedMonthly);
    $attendance = pg6Component(PayrollCalculationMethod::AttendanceQuantityXRate);
    $manualQuantity = pg6Component(PayrollCalculationMethod::ManualQuantityXRate);
    $manualAmount = pg6Component(PayrollCalculationMethod::ManualMonthlyAmount, PayrollComponentType::Deduction);

    $summary = app(PayrollGenerationService::class)->generate(pg6Actor(), 2026, 12);
    $payroll = Payroll::query()->with('items')->where('employee_id', $employee->id)->firstOrFail();
    $items = $payroll->items->keyBy('payroll_component_id');

    expect($summary['created_count'])->toBe(1)
        ->and($summary['skipped_count'])->toBe(0)
        ->and($summary['employees_without_bank_account'][0]['employee_id'])->toBe($employee->id)
        ->and($items[$fixed->id]->amount)->toBe('0.00')
        ->and($items[$attendance->id]->quantity)->toBe('0.00')
        ->and($items[$attendance->id]->rate)->toBe('0.00')
        ->and($items[$attendance->id]->amount)->toBe('0.00')
        ->and($items[$manualQuantity->id]->quantity)->toBe('0.00')
        ->and($items[$manualQuantity->id]->rate)->toBe('0.00')
        ->and($items[$manualAmount->id]->amount)->toBe('0.00')
        ->and($payroll->total_earnings)->toBe('0.00')
        ->and($payroll->total_deductions)->toBe('0.00')
        ->and($payroll->net_amount)->toBe('0.00');
});

it('uses daily presence for general employees and session presence for Satpam across units', function () {
    $primaryUnit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $general = pg6Employee($primaryUnit);
    $satpam = pg6Employee($primaryUnit);
    pg6AssignUnit($satpam, $otherUnit, '2025-01-01', null, false);
    pg6MarkAsSatpam($satpam);
    $component = pg6Component(PayrollCalculationMethod::AttendanceQuantityXRate);
    foreach ([$general, $satpam] as $employee) {
        EmployeePayrollComponent::factory()->create([
            'employee_id' => $employee->id,
            'payroll_component_id' => $component->id,
            'rate' => '60000.00',
            'fixed_amount' => null,
        ]);
    }
    $morning = WorkShift::factory()->create(['school_unit_id' => $primaryUnit->id]);
    $afternoon = WorkShift::factory()->create(['school_unit_id' => $otherUnit->id]);
    pg6Attendance($general, $morning, '2026-12-01', '2026-12-01 06:00:00', '2026-12-01 12:00:00');
    pg6Attendance($general, $afternoon, '2026-12-01', '2026-12-01 13:00:00', '2026-12-01 18:00:00');
    pg6Attendance($satpam, $morning, '2026-12-01', '2026-12-01 06:00:00', '2026-12-01 12:00:00');
    pg6Attendance($satpam, $afternoon, '2026-12-01', '2026-12-01 13:00:00', '2026-12-01 18:00:00');

    $summary = app(PayrollGenerationService::class)->generate(pg6Actor(), 2026, 12);
    $generalItem = Payroll::query()->where('employee_id', $general->id)->firstOrFail()->items()->firstOrFail();
    $satpamPayroll = Payroll::query()->where('employee_id', $satpam->id)->firstOrFail();
    $satpamItem = $satpamPayroll->items()->firstOrFail();

    expect($summary['created_count'])->toBe(2)
        ->and(Payroll::query()->where('employee_id', $satpam->id)->count())->toBe(1)
        ->and($satpamPayroll->primary_unit_id)->toBe($primaryUnit->id)
        ->and($generalItem->quantity)->toBe('1.00')
        ->and($generalItem->amount)->toBe('60000.00')
        ->and($satpamItem->quantity)->toBe('2.00')
        ->and($satpamItem->amount)->toBe('120000.00');
});

it('never changes existing draft final or paid payrolls during repeated generation', function () {
    $unit = SchoolUnit::factory()->create();
    $draftEmployee = pg6Employee($unit);
    $paidEmployee = pg6Employee($unit);
    $component = pg6Component(PayrollCalculationMethod::FixedMonthly);
    foreach ([$draftEmployee, $paidEmployee] as $employee) {
        EmployeePayrollComponent::factory()->create([
            'employee_id' => $employee->id,
            'payroll_component_id' => $component->id,
            'rate' => null,
            'fixed_amount' => '100000.00',
        ]);
    }
    $service = app(PayrollGenerationService::class);
    $actor = pg6Actor();
    $service->generate($actor, 2026, 12);
    $draftPayroll = Payroll::query()->where('employee_id', $draftEmployee->id)->firstOrFail();
    $paidPayroll = Payroll::query()->where('employee_id', $paidEmployee->id)->firstOrFail();
    $draftPayroll->items()->firstOrFail()->update(['amount' => '777777.00']);
    $draftPayroll->update(['total_earnings' => '777777.00', 'net_amount' => '777777.00']);
    $paidPayroll->items()->firstOrFail()->update(['amount' => '888888.00']);
    $paidPayroll->update([
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'total_earnings' => '888888.00',
        'net_amount' => '888888.00',
    ]);
    EmployeePayrollComponent::query()->update(['fixed_amount' => '999999.00']);
    $newComponent = pg6Component(PayrollCalculationMethod::ManualMonthlyAmount);

    $summary = $service->generate($actor, 2026, 12);

    expect($summary['created_count'])->toBe(0)
        ->and($summary['existing_count'])->toBe(2)
        ->and(Payroll::query()->count())->toBe(2)
        ->and($draftPayroll->fresh()->total_earnings)->toBe('777777.00')
        ->and($draftPayroll->items()->firstOrFail()->amount)->toBe('777777.00')
        ->and($draftPayroll->items()->where('payroll_component_id', $newComponent->id)->exists())->toBeFalse()
        ->and($paidPayroll->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($paidPayroll->fresh()->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($paidPayroll->fresh()->total_earnings)->toBe('888888.00')
        ->and($paidPayroll->items()->firstOrFail()->amount)->toBe('888888.00');
});

it('enforces manage payroll authorization at the service boundary', function (string $role) {
    pg6Employee(SchoolUnit::factory()->create());

    expect(fn () => app(PayrollGenerationService::class)->generate(pg6Actor($role), 2026, 12))
        ->toThrow(AuthorizationException::class)
        ->and(Payroll::query()->count())->toBe(0);
})->with([
    'admin' => User::ROLE_ADMIN,
    'TU unit' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('rolls back the header when item creation fails', function () {
    pg6Employee(SchoolUnit::factory()->create());
    pg6Component(PayrollCalculationMethod::FixedMonthly);
    $eventName = 'eloquent.creating: '.PayrollItem::class;
    Event::listen($eventName, function (): never {
        throw new RuntimeException('Simulated payroll item failure');
    });

    try {
        expect(fn () => app(PayrollGenerationService::class)->generate(pg6Actor(), 2026, 12))
            ->toThrow(RuntimeException::class, 'Simulated payroll item failure');
    } finally {
        Event::forget($eventName);
    }

    expect(Payroll::query()->count())->toBe(0)
        ->and(PayrollItem::query()->count())->toBe(0);
});
