<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Livewire\PayrollFix;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceRecapService;
use App\Services\PayrollFixService;
use App\Services\PayrollQuantityInputService;
use App\Services\PayrollSynchronizationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-14 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payrollSyncUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payrollSyncUnit(string $code = 'SD'): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code]);
}

function payrollSyncEmployee(SchoolUnit $unit, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $overrides));
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    return $employee;
}

function payrollSyncPayroll(Employee $employee, SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'net_amount' => '0.00',
    ], $overrides));
}

function payrollSyncComponent(
    PayrollCalculationMethod $method,
    PayrollComponentType $type = PayrollComponentType::Earning,
): PayrollComponent {
    return PayrollComponent::factory()->create([
        'calculation_method' => $method,
        'type' => $type,
        'tu_can_input_quantity' => $method->usesQuantity(),
        'is_active' => true,
    ]);
}

function payrollSyncItem(Payroll $payroll, PayrollComponent $component, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => $component->id,
        'component_code' => $component->code,
        'component_name' => $component->name,
        'component_type' => $component->type,
        'calculation_method' => $component->calculation_method,
        'sort_order' => $component->sort_order,
        'tu_can_input_quantity' => $component->tu_can_input_quantity,
        'quantity' => $component->calculation_method->usesQuantity() ? '0.00' : null,
        'rate' => $component->calculation_method->usesQuantity() ? '0.00' : null,
        'amount' => '0.00',
    ], $overrides));
}

function payrollSyncConfiguration(
    Employee $employee,
    PayrollComponent $component,
    ?string $rate = null,
    ?string $fixedAmount = null,
): EmployeePayrollComponent {
    return EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => $rate,
        'fixed_amount' => $fixedAmount,
    ]);
}

/** @return array<int,string> */
function payrollSyncVersions(Payroll $payroll): array
{
    $service = app(PayrollFixService::class);

    return $payroll->items()
        ->orderBy('id')
        ->get()
        ->mapWithKeys(fn (PayrollItem $item): array => [$item->id => $service->versionToken($item)])
        ->all();
}

function payrollSyncAttendance(
    Employee $employee,
    WorkShift $shift,
    string $date,
    string $checkIn,
    string $checkOut,
): EmployeeAttendance {
    return EmployeeAttendance::factory()->selectedShift($shift, $date)->create([
        'employee_id' => $employee->id,
        'check_in_at' => $date.' '.$checkIn,
        'check_out_at' => $date.' '.$checkOut,
    ]);
}

function payrollSyncMarkAsSatpam(Employee $employee): void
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

it('keeps the manually corrected payroll quantity as the source for Fix Gaji', function () {
    $unit = payrollSyncUnit('SD');
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $component->update(['code' => 'TRANSPORT_01']);
    payrollSyncConfiguration($employee, $component, rate: '60000.00');
    $item = payrollSyncItem($payroll, $component->fresh(), [
        'quantity' => '0.00',
        'rate' => '60000.00',
        'amount' => '0.00',
    ]);
    $attendanceProjection = [
        'employee' => ['id' => $employee->id],
        'report_total_hadir' => 22,
        'report_total_izin' => 1,
        'report_total_sakit' => 2,
        'report_total_alfa' => 3,
        'is_satpam' => false,
    ];
    $recapService = Mockery::mock(AttendanceRecapService::class);
    $recapService->shouldReceive('exportProjection')
        ->once()
        ->andReturn(['chunks' => [[$attendanceProjection]]]);
    $recapService->shouldReceive('employeeProjection')
        ->once()
        ->andReturn($attendanceProjection);
    app()->instance(AttendanceRecapService::class, $recapService);
    $admin = payrollSyncUser(User::ROLE_ADMIN_PAYROLL);

    $attendanceResult = app(PayrollQuantityInputService::class)->synchronizeAttendance(
        $admin,
        2026,
        12,
        $unit->id,
    );

    expect($attendanceResult['updated_count'])->toBe(1)
        ->and($item->fresh()->quantity)->toBe('22.00');

    $quantityService = app(PayrollQuantityInputService::class);
    $quantityService->save($admin, [[
        'item_id' => $item->id,
        'quantity' => '24',
        'version' => $quantityService->versionToken($item->fresh()),
    ]]);

    Livewire::actingAs($admin)
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSet('quantityInputs.'.$item->id, '24')
        ->assertSet('attendanceSummary.hadir', 22)
        ->assertDontSeeHtml('wire:click="openAttendanceSyncConfirmation"')
        ->call('openPayrollSyncConfirmation')
        ->call('synchronizePayrollConfiguration')
        ->assertHasNoErrors()
        ->assertSet('quantityInputs.'.$item->id, '24')
        ->assertSet('attendanceSummary.hadir', 22);

    expect($item->fresh()->quantity)->toBe('24.00')
        ->and($item->fresh()->rate)->toBe('60000.00')
        ->and($item->fresh()->amount)->toBe('1440000.00');
});

it('synchronizes existing items from latest payroll configuration and replaces corrections', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $fixed = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $manualMonthly = payrollSyncComponent(PayrollCalculationMethod::ManualMonthlyAmount, PayrollComponentType::Deduction);
    $attendance = payrollSyncComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $manualQuantity = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $withoutConfiguration = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $notInTransaction = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $fixedItem = payrollSyncItem($payroll, $fixed, ['amount' => '900000.00']);
    $manualMonthlyItem = payrollSyncItem($payroll, $manualMonthly, ['amount' => '9999.00']);
    $attendanceItem = payrollSyncItem($payroll, $attendance, [
        'quantity' => '2.00',
        'rate' => '50000.00',
        'amount' => '175000.00',
    ]);
    $manualItem = payrollSyncItem($payroll, $manualQuantity, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '275000.00',
    ]);
    $emptyItem = payrollSyncItem($payroll, $withoutConfiguration, ['amount' => '12345.00']);
    payrollSyncConfiguration($employee, $fixed, fixedAmount: '1000000.00');
    payrollSyncConfiguration($employee, $manualMonthly, fixedAmount: '1500.50');
    payrollSyncConfiguration($employee, $attendance, rate: '60000.00');
    payrollSyncConfiguration($employee, $manualQuantity, rate: '70000.00');
    payrollSyncConfiguration($employee, $notInTransaction, fixedAmount: '999999.00');
    $itemCount = $payroll->items()->count();
    $masterBefore = DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $configBefore = DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

    $result = app(PayrollFixService::class)->synchronizePayrollConfiguration(payrollSyncUser(), $payroll->id, payrollSyncVersions($payroll));

    expect($result)->toBe(['synced_count' => 6, 'changed_count' => 5])
        ->and($fixedItem->fresh()->amount)->toBe('1000000.00')
        ->and($manualMonthlyItem->fresh()->amount)->toBe('9999.00')
        ->and($attendanceItem->fresh()->quantity)->toBe('2.00')
        ->and($attendanceItem->fresh()->rate)->toBe('60000.00')
        ->and($attendanceItem->fresh()->amount)->toBe('120000.00')
        ->and($manualItem->fresh()->quantity)->toBe('4.00')
        ->and($manualItem->fresh()->rate)->toBe('70000.00')
        ->and($manualItem->fresh()->amount)->toBe('280000.00')
        ->and($emptyItem->fresh()->amount)->toBe('0.00')
        ->and($payroll->items()->count())->toBe($itemCount + 1)
        ->and($payroll->items()->where('payroll_component_id', $notInTransaction->id)->value('amount'))->toBe('999999.00')
        ->and($payroll->fresh()->total_earnings)->toBe('2399999.00')
        ->and($payroll->fresh()->total_deductions)->toBe('9999.00')
        ->and($payroll->fresh()->net_amount)->toBe('2390000.00')
        ->and(DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($masterBefore)
        ->and(DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($configBefore);
});

it('preserves manual monthly amounts during bulk payroll synchronization', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '590020.00',
        'total_deductions' => '0.00',
        'net_amount' => '590020.00',
    ]);
    $manualEarning = payrollSyncComponent(PayrollCalculationMethod::ManualMonthlyAmount);
    $manualDeduction = payrollSyncComponent(PayrollCalculationMethod::ManualMonthlyAmount, PayrollComponentType::Deduction);
    $newManualEarning = payrollSyncComponent(PayrollCalculationMethod::ManualMonthlyAmount);
    $fixedEarning = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $quantityEarning = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $manualEarningItem = payrollSyncItem($payroll, $manualEarning, ['amount' => '500000.00']);
    $manualDeductionItem = payrollSyncItem($payroll, $manualDeduction, ['amount' => '0.00']);
    $fixedItem = payrollSyncItem($payroll, $fixedEarning, ['amount' => '90000.00']);
    $quantityItem = payrollSyncItem($payroll, $quantityEarning, [
        'quantity' => '2.00',
        'rate' => '10.00',
        'amount' => '20.00',
    ]);
    payrollSyncConfiguration($employee, $manualDeduction, fixedAmount: '12500.00');
    payrollSyncConfiguration($employee, $newManualEarning, fixedAmount: '750000.00');
    payrollSyncConfiguration($employee, $fixedEarning, fixedAmount: '100000.00');
    payrollSyncConfiguration($employee, $quantityEarning, rate: '30.00');

    $finalEmployee = payrollSyncEmployee($unit);
    $finalPayroll = payrollSyncPayroll($finalEmployee, $unit, ['status' => PayrollStatus::Final]);
    $finalItem = payrollSyncItem($finalPayroll, $manualEarning, ['amount' => '700000.00']);
    payrollSyncConfiguration($finalEmployee, $manualEarning, fixedAmount: '1.00');

    $paidEmployee = payrollSyncEmployee($unit);
    $paidPayroll = payrollSyncPayroll($paidEmployee, $unit, ['payment_status' => PayrollPaymentStatus::Paid]);
    $paidItem = payrollSyncItem($paidPayroll, $manualEarning, ['amount' => '800000.00']);
    payrollSyncConfiguration($paidEmployee, $manualEarning, fixedAmount: '1.00');

    $result = app(PayrollSynchronizationService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(),
        2026,
        12,
        $unit->id,
    );
    $newManualItem = $payroll->items()->where('payroll_component_id', $newManualEarning->id)->firstOrFail();

    expect($result)->toBe(['updated_count' => 1, 'unchanged_count' => 0, 'skipped_count' => 2])
        ->and($manualEarningItem->fresh()->quantity)->toBeNull()
        ->and($manualEarningItem->fresh()->rate)->toBeNull()
        ->and($manualEarningItem->fresh()->amount)->toBe('500000.00')
        ->and($manualDeductionItem->fresh()->quantity)->toBeNull()
        ->and($manualDeductionItem->fresh()->rate)->toBeNull()
        ->and($manualDeductionItem->fresh()->amount)->toBe('0.00')
        ->and($newManualItem->quantity)->toBeNull()
        ->and($newManualItem->rate)->toBeNull()
        ->and($newManualItem->amount)->toBe('0.00')
        ->and($fixedItem->fresh()->amount)->toBe('100000.00')
        ->and($quantityItem->fresh()->quantity)->toBe('2.00')
        ->and($quantityItem->fresh()->rate)->toBe('30.00')
        ->and($quantityItem->fresh()->amount)->toBe('60.00')
        ->and($payroll->fresh()->total_earnings)->toBe('600060.00')
        ->and($payroll->fresh()->total_deductions)->toBe('0.00')
        ->and($payroll->fresh()->net_amount)->toBe('600060.00')
        ->and($finalItem->fresh()->amount)->toBe('700000.00')
        ->and($paidItem->fresh()->amount)->toBe('800000.00');
});

dataset('payroll calculation method transitions', [
    'fixed to fixed' => [PayrollCalculationMethod::FixedMonthly, PayrollCalculationMethod::FixedMonthly, null, null, '500.00'],
    'fixed to manual monthly' => [PayrollCalculationMethod::FixedMonthly, PayrollCalculationMethod::ManualMonthlyAmount, null, null, '100.00'],
    'fixed to manual quantity' => [PayrollCalculationMethod::FixedMonthly, PayrollCalculationMethod::ManualQuantityXRate, '0.00', '10.00', '0.00'],
    'fixed to attendance' => [PayrollCalculationMethod::FixedMonthly, PayrollCalculationMethod::AttendanceQuantityXRate, '0.00', '10.00', '0.00'],
    'manual monthly to fixed' => [PayrollCalculationMethod::ManualMonthlyAmount, PayrollCalculationMethod::FixedMonthly, null, null, '500.00'],
    'manual monthly unchanged' => [PayrollCalculationMethod::ManualMonthlyAmount, PayrollCalculationMethod::ManualMonthlyAmount, null, null, '100.00'],
    'manual monthly to manual quantity' => [PayrollCalculationMethod::ManualMonthlyAmount, PayrollCalculationMethod::ManualQuantityXRate, '0.00', '10.00', '0.00'],
    'manual monthly to attendance' => [PayrollCalculationMethod::ManualMonthlyAmount, PayrollCalculationMethod::AttendanceQuantityXRate, '0.00', '10.00', '0.00'],
    'manual quantity to fixed' => [PayrollCalculationMethod::ManualQuantityXRate, PayrollCalculationMethod::FixedMonthly, null, null, '500.00'],
    'manual quantity to manual monthly' => [PayrollCalculationMethod::ManualQuantityXRate, PayrollCalculationMethod::ManualMonthlyAmount, null, null, '8.00'],
    'manual quantity unchanged' => [PayrollCalculationMethod::ManualQuantityXRate, PayrollCalculationMethod::ManualQuantityXRate, '4.00', '10.00', '40.00'],
    'manual quantity to attendance' => [PayrollCalculationMethod::ManualQuantityXRate, PayrollCalculationMethod::AttendanceQuantityXRate, '0.00', '10.00', '0.00'],
    'attendance to fixed' => [PayrollCalculationMethod::AttendanceQuantityXRate, PayrollCalculationMethod::FixedMonthly, null, null, '500.00'],
    'attendance to manual monthly' => [PayrollCalculationMethod::AttendanceQuantityXRate, PayrollCalculationMethod::ManualMonthlyAmount, null, null, '8.00'],
    'attendance to manual quantity' => [PayrollCalculationMethod::AttendanceQuantityXRate, PayrollCalculationMethod::ManualQuantityXRate, '0.00', '10.00', '0.00'],
    'attendance unchanged' => [PayrollCalculationMethod::AttendanceQuantityXRate, PayrollCalculationMethod::AttendanceQuantityXRate, '4.00', '10.00', '40.00'],
]);

it('applies the complete calculation method transition matrix and refreshes item snapshots', function (
    PayrollCalculationMethod $oldMethod,
    PayrollCalculationMethod $newMethod,
    ?string $expectedQuantity,
    ?string $expectedRate,
    string $expectedAmount,
) {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent($oldMethod);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => $oldMethod->usesQuantity() ? '4.00' : null,
        'rate' => $oldMethod->usesQuantity() ? '2.00' : null,
        'amount' => $oldMethod->usesQuantity() ? '8.00' : '100.00',
    ]);
    $originalCode = $item->component_code;
    $shift = WorkShift::factory()->create(['school_unit_id' => $unit->id]);
    payrollSyncAttendance($employee, $shift, '2026-12-01', '06:00:00', '12:00:00');

    $component->update([
        'name' => 'Snapshot Terbaru',
        'type' => PayrollComponentType::Deduction,
        'calculation_method' => $newMethod,
        'sort_order' => 77,
        'tu_can_input_quantity' => $newMethod->usesQuantity(),
        'is_active' => true,
    ]);
    payrollSyncConfiguration(
        $employee,
        $component,
        rate: $newMethod->usesQuantity() ? '10.00' : null,
        fixedAmount: $newMethod->usesQuantity() ? null : '500.00',
    );

    $result = app(PayrollFixService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        payrollSyncVersions($payroll),
    );
    $item->refresh();

    expect($result)->toBe(['synced_count' => 1, 'changed_count' => 1])
        ->and($item->component_code)->toBe($originalCode)
        ->and($item->component_name)->toBe('Snapshot Terbaru')
        ->and($item->component_type)->toBe(PayrollComponentType::Deduction)
        ->and($item->calculation_method)->toBe($newMethod)
        ->and($item->sort_order)->toBe(77)
        ->and($item->tu_can_input_quantity)->toBe($newMethod->usesQuantity())
        ->and($item->quantity)->toBe($expectedQuantity)
        ->and($item->rate)->toBe($expectedRate)
        ->and($item->amount)->toBe($expectedAmount)
        ->and($payroll->fresh()->total_earnings)->toBe('0.00')
        ->and($payroll->fresh()->total_deductions)->toBe($expectedAmount)
        ->and($payroll->fresh()->net_amount)->toBe(bcsub('0.00', $expectedAmount, 2));
})->with('payroll calculation method transitions');

it('initializes a transition to attendance at zero without requiring a recap projection', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit, ['joined_at' => '2027-01-01']);
    $payroll = payrollSyncPayroll($employee, $unit, ['total_earnings' => '100.00', 'net_amount' => '100.00']);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '25.00',
        'amount' => '100.00',
    ]);
    $inactiveComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $inactiveItem = payrollSyncItem($payroll, $inactiveComponent, ['amount' => '50.00']);
    $component->update(['calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate]);
    $inactiveComponent->update(['is_active' => false]);
    payrollSyncConfiguration($employee, $component, rate: '30.00');

    $result = app(PayrollFixService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        payrollSyncVersions($payroll),
    );

    expect($result)->toBe(['synced_count' => 1, 'changed_count' => 2])
        ->and($item->fresh()->calculation_method)->toBe(PayrollCalculationMethod::AttendanceQuantityXRate)
        ->and($item->fresh()->quantity)->toBe('0.00')
        ->and($item->fresh()->rate)->toBe('30.00')
        ->and($item->fresh()->amount)->toBe('0.00')
        ->and($inactiveItem->fresh())->toBeNull()
        ->and($payroll->fresh()->net_amount)->toBe('0.00');
});

it('uses zero when the latest employee configuration is absent', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '300.00',
        'net_amount' => '300.00',
    ]);
    $monthlyComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $quantityComponent = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $monthlyItem = payrollSyncItem($payroll, $monthlyComponent, ['amount' => '100.00']);
    $quantityItem = payrollSyncItem($payroll, $quantityComponent, [
        'quantity' => '2.00',
        'rate' => '100.00',
        'amount' => '200.00',
    ]);

    app(PayrollFixService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        payrollSyncVersions($payroll),
    );

    expect($monthlyItem->fresh()->quantity)->toBeNull()
        ->and($monthlyItem->fresh()->rate)->toBeNull()
        ->and($monthlyItem->fresh()->amount)->toBe('0.00')
        ->and($quantityItem->fresh()->quantity)->toBe('2.00')
        ->and($quantityItem->fresh()->rate)->toBe('0.00')
        ->and($quantityItem->fresh()->amount)->toBe('0.00')
        ->and($payroll->fresh()->total_earnings)->toBe('0.00')
        ->and($payroll->fresh()->net_amount)->toBe('0.00');
});

it('reconciles active and inactive components without duplicates or affecting other payrolls', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $otherPayroll = payrollSyncPayroll($employee, $unit, [
        'period_month' => 11,
        'period_start_date' => '2026-10-26',
        'period_end_date' => '2026-11-25',
    ]);
    $inactiveComponent = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $existingComponent = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $newFixedComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $newAttendanceComponent = payrollSyncComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $inactiveItem = payrollSyncItem($payroll, $inactiveComponent, [
        'quantity' => '5.00',
        'rate' => '10.00',
        'amount' => '50.00',
    ]);
    $existingItem = payrollSyncItem($payroll, $existingComponent, [
        'quantity' => '3.00',
        'rate' => '20.00',
        'amount' => '60.00',
    ]);
    $otherPayrollItem = payrollSyncItem($otherPayroll, $inactiveComponent, [
        'quantity' => '5.00',
        'rate' => '10.00',
        'amount' => '50.00',
    ]);
    payrollSyncConfiguration($employee, $inactiveComponent, rate: '10.00');
    payrollSyncConfiguration($employee, $existingComponent, rate: '20.00');
    payrollSyncConfiguration($employee, $newFixedComponent, fixedAmount: '100.00');
    payrollSyncConfiguration($employee, $newAttendanceComponent, rate: '10.00');
    $shift = WorkShift::factory()->create(['school_unit_id' => $unit->id]);
    payrollSyncAttendance($employee, $shift, '2026-12-01', '06:00:00', '12:00:00');
    $inactiveComponent->update(['is_active' => false]);
    $masterBefore = DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $configBefore = DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $service = app(PayrollFixService::class);
    $staleAdminVersions = payrollSyncVersions($payroll);

    $firstResult = $service->synchronizePayrollConfiguration(payrollSyncUser(), $payroll->id, $staleAdminVersions);

    expect($firstResult)->toBe(['synced_count' => 3, 'changed_count' => 3])
        ->and($payroll->items()->where('payroll_component_id', $inactiveComponent->id)->exists())->toBeFalse()
        ->and($existingItem->fresh()->quantity)->toBe('3.00')
        ->and($existingItem->fresh()->amount)->toBe('60.00')
        ->and($payroll->items()->where('payroll_component_id', $newFixedComponent->id)->value('amount'))->toBe('100.00')
        ->and($payroll->items()->where('payroll_component_id', $newAttendanceComponent->id)->value('quantity'))->toBe('0.00')
        ->and($payroll->items()->where('payroll_component_id', $newAttendanceComponent->id)->value('amount'))->toBe('0.00')
        ->and($payroll->items()->count())->toBe(3)
        ->and($payroll->fresh()->total_earnings)->toBe('160.00')
        ->and($payroll->fresh()->net_amount)->toBe('160.00')
        ->and($otherPayrollItem->fresh()->amount)->toBe('50.00')
        ->and(DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($masterBefore)
        ->and(DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($configBefore);

    $secondResult = $service->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        payrollSyncVersions($payroll),
    );

    expect($secondResult)->toBe(['synced_count' => 3, 'changed_count' => 0])
        ->and($payroll->items()->count())->toBe(3);

    expect(fn () => $service->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        $staleAdminVersions,
    ))->toThrow(ValidationException::class, 'telah berubah');

    $inactiveComponent->update(['is_active' => true]);
    $reactivationResult = $service->synchronizePayrollConfiguration(
        payrollSyncUser(),
        $payroll->id,
        payrollSyncVersions($payroll),
    );
    $reactivatedItem = $payroll->items()->where('payroll_component_id', $inactiveComponent->id)->firstOrFail();

    expect($reactivationResult)->toBe(['synced_count' => 4, 'changed_count' => 1])
        ->and($reactivatedItem->id)->not->toBe($inactiveItem->id)
        ->and($reactivatedItem->quantity)->toBe('0.00')
        ->and($reactivatedItem->rate)->toBe('10.00')
        ->and($reactivatedItem->amount)->toBe('0.00')
        ->and($payroll->items()->count())->toBe(4);
});

it('rejects payroll configuration synchronization for unauthorized actors', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $service = app(PayrollFixService::class);
    $actor = payrollSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    expect(fn () => $service->synchronizePayrollConfiguration($actor, $payroll->id, payrollSyncVersions($payroll)))
        ->toThrow(AuthorizationException::class);
});

it('rejects synchronization for final and paid payrolls', function (PayrollStatus $status, PayrollPaymentStatus $paymentStatus) {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'status' => $status,
        'payment_status' => $paymentStatus,
    ]);
    $component = payrollSyncComponent(PayrollCalculationMethod::AttendanceQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '5.00',
        'rate' => '100.00',
        'amount' => '500.00',
    ]);
    $service = app(PayrollFixService::class);
    $actor = payrollSyncUser();

    expect(fn () => $service->synchronizePayrollConfiguration($actor, $payroll->id, payrollSyncVersions($payroll)))
        ->toThrow(ValidationException::class);

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->rate)->toBe('100.00')
        ->and($item->fresh()->amount)->toBe('500.00');
})->with([
    'final' => [PayrollStatus::Final, PayrollPaymentStatus::Unpaid],
    'paid' => [PayrollStatus::Draft, PayrollPaymentStatus::Paid],
]);

it('rolls back every payroll configuration change when totals exceed storage precision', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '3.00',
        'net_amount' => '3.00',
    ]);
    $firstComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $secondComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $firstItem = payrollSyncItem($payroll, $firstComponent, ['amount' => '1.00']);
    $secondItem = payrollSyncItem($payroll, $secondComponent, ['amount' => '2.00']);
    payrollSyncConfiguration($employee, $firstComponent, fixedAmount: '9999999999999.99');
    payrollSyncConfiguration($employee, $secondComponent, fixedAmount: '9999999999999.99');

    expect(fn () => app(PayrollFixService::class)->synchronizePayrollConfiguration(payrollSyncUser(), $payroll->id, payrollSyncVersions($payroll)))
        ->toThrow(ValidationException::class);

    expect($firstItem->fresh()->amount)->toBe('1.00')
        ->and($secondItem->fresh()->amount)->toBe('2.00')
        ->and($payroll->fresh()->total_earnings)->toBe('3.00')
        ->and($payroll->fresh()->net_amount)->toBe('3.00');
});

it('keeps stale Admin and TU forms protected after payroll synchronization', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    payrollSyncConfiguration($employee, $component, rate: '60000.00');
    $fixService = app(PayrollFixService::class);
    $quantityService = app(PayrollQuantityInputService::class);
    $staleFixToken = $fixService->versionToken($item);
    $staleTuToken = $quantityService->versionToken($item);
    $admin = payrollSyncUser(User::ROLE_ADMIN_PAYROLL);
    $tu = payrollSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $fixService->synchronizePayrollConfiguration($admin, $payroll->id, payrollSyncVersions($payroll));

    expect(fn () => $fixService->save($admin, $payroll->id, [[
        'item_id' => $item->id,
        'quantity' => '5.00',
        'rate' => '50000.00',
        'amount' => '250000.00',
        'version' => $staleFixToken,
    ]]))->toThrow(ValidationException::class, 'telah berubah')
        ->and(fn () => $quantityService->save($tu, [[
            'item_id' => $item->id,
            'quantity' => '5.00',
            'version' => $staleTuToken,
        ]]))->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->rate)->toBe('60000.00')
        ->and($item->fresh()->amount)->toBe('240000.00');
});

it('rejects stale Admin and TU tokens when snapshot metadata changes without financial changes', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $fixService = app(PayrollFixService::class);
    $quantityService = app(PayrollQuantityInputService::class);
    $staleFixToken = $fixService->versionToken($item);
    $staleTuToken = $quantityService->versionToken($item);

    DB::table('payroll_items')->where('id', $item->id)->update([
        'component_name' => 'Nama Snapshot Berubah',
        'updated_at' => $item->updated_at,
    ]);

    expect(fn () => $fixService->save(payrollSyncUser(User::ROLE_ADMIN_PAYROLL), $payroll->id, [[
        'item_id' => $item->id,
        'quantity' => '5.00',
        'rate' => '50000.00',
        'amount' => '250000.00',
        'version' => $staleFixToken,
    ]]))->toThrow(ValidationException::class, 'telah berubah')
        ->and(fn () => $quantityService->save(
            payrollSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]),
            [[
                'item_id' => $item->id,
                'quantity' => '5.00',
                'version' => $staleTuToken,
            ]],
        ))->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->amount)->toBe('200000.00');
});

it('rejects a stale TU token when payroll synchronization changes the item set', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $manualComponent = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $newComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $item = payrollSyncItem($payroll, $manualComponent, [
        'quantity' => '2.00',
        'rate' => '50.00',
        'amount' => '100.00',
    ]);
    payrollSyncConfiguration($employee, $manualComponent, rate: '50.00');
    payrollSyncConfiguration($employee, $newComponent, fixedAmount: '25.00');
    $quantityService = app(PayrollQuantityInputService::class);
    $staleTuToken = $quantityService->versionToken($item);

    app(PayrollFixService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(User::ROLE_ADMIN_PAYROLL),
        $payroll->id,
        payrollSyncVersions($payroll),
    );

    expect(fn () => app(PayrollQuantityInputService::class)->save(
        payrollSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]),
        [[
            'item_id' => $item->id,
            'quantity' => '3.00',
            'version' => $staleTuToken,
        ]],
    ))->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('2.00')
        ->and($payroll->items()->count())->toBe(2);
});

it('rejects synchronization from a stale modal after a concurrent TU update', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    payrollSyncConfiguration($employee, $component, rate: '60000.00');
    $staleVersions = payrollSyncVersions($payroll);
    $quantityService = app(PayrollQuantityInputService::class);
    $tu = payrollSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $quantityService->save($tu, [[
        'item_id' => $item->id,
        'quantity' => '5.00',
        'version' => $quantityService->versionToken($item),
    ]]);

    expect(fn () => app(PayrollFixService::class)->synchronizePayrollConfiguration(
        payrollSyncUser(User::ROLE_ADMIN_PAYROLL),
        $payroll->id,
        $staleVersions,
    ))->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('250000.00');
});

it('keeps modal open refreshes state and warns before discarding unsaved input', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '200000.00',
        'net_amount' => '200000.00',
    ]);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $item = payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    payrollSyncConfiguration($employee, $component, rate: '60000.00');
    $oldVersion = app(PayrollFixService::class)->versionToken($item);

    $modal = Livewire::actingAs(payrollSyncUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertDontSeeHtml('wire:click="openAttendanceSyncConfirmation"')
        ->assertSee('Sinkronisasi Payroll')
        ->set('amountInputs.'.$item->id, '275000')
        ->call('openPayrollSyncConfirmation')
        ->assertSet('syncConfirmation', 'payroll')
        ->assertSet('syncDiscardsUnsavedChanges', true)
        ->assertSee('Perubahan form yang belum disimpan akan dibuang')
        ->call('cancelSynchronization')
        ->assertSet('syncConfirmation', '')
        ->assertSet('amountInputs.'.$item->id, '275000');

    expect($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('200000.00');

    $modal->call('openPayrollSyncConfirmation')
        ->call('synchronizePayrollConfiguration')
        ->assertSet('isModal', true)
        ->assertSet('syncConfirmation', '')
        ->assertSet('quantityInputs.'.$item->id, '4')
        ->assertSet('rateInputs.'.$item->id, '60000.00')
        ->assertSet('amountInputs.'.$item->id, '240000.00')
        ->assertSet('itemVersions.'.$item->id, fn (string $version): bool => $version !== $oldVersion)
        ->assertDispatched('payroll-fix-synchronized')
        ->assertDispatched('annur-toast', type: 'success');

    expect($item->fresh()->amount)->toBe('240000.00');
});

it('keeps the modal open and refreshes state after adding and removing synchronized items', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '50.00',
        'net_amount' => '50.00',
    ]);
    $inactiveComponent = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    $newComponent = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    $oldItem = payrollSyncItem($payroll, $inactiveComponent, [
        'quantity' => '5.00',
        'rate' => '10.00',
        'amount' => '50.00',
    ]);
    payrollSyncConfiguration($employee, $newComponent, fixedAmount: '125.00');
    $inactiveComponent->update(['is_active' => false]);

    $modal = Livewire::actingAs(payrollSyncUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSee($inactiveComponent->name)
        ->assertDontSee($newComponent->name)
        ->call('openPayrollSyncConfirmation')
        ->assertSee('menambahkan komponen aktif yang belum tersedia')
        ->call('synchronizePayrollConfiguration')
        ->assertSet('isModal', true)
        ->assertSet('syncConfirmation', '')
        ->assertDontSee($inactiveComponent->name)
        ->assertSee($newComponent->name)
        ->assertDispatched('payroll-fix-synchronized');

    $newItem = $payroll->items()->where('payroll_component_id', $newComponent->id)->firstOrFail();

    $modal->assertSet('itemVersions', fn (array $versions): bool => ! array_key_exists($oldItem->id, $versions)
        && array_key_exists($newItem->id, $versions));

    expect($payroll->fresh()->total_earnings)->toBe('125.00')
        ->and($payroll->fresh()->net_amount)->toBe('125.00');
});

it('does not expose direct attendance synchronization actions outside Input Data Payroll', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit);
    $component = payrollSyncComponent(PayrollCalculationMethod::FixedMonthly);
    payrollSyncItem($payroll, $component, ['amount' => '1000.00']);

    Livewire::actingAs(payrollSyncUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertDontSeeHtml('wire:click="openAttendanceSyncConfirmation"')
        ->assertSee('Sinkronisasi Payroll');

    Livewire::actingAs(payrollSyncUser(User::ROLE_ADMIN_PAYROLL))
        ->test(MonthlyPayrollManagement::class)
        ->assertDontSeeHtml('data-testid="monthly-sync-attendance"')
        ->assertSeeHtml('data-testid="monthly-sync-payroll"');

    expect(method_exists(PayrollFix::class, 'openAttendanceSyncConfirmation'))->toBeFalse()
        ->and(method_exists(PayrollFix::class, 'synchronizeAttendance'))->toBeFalse()
        ->and(method_exists(MonthlyPayrollManagement::class, 'openAttendanceSyncConfirmation'))->toBeFalse()
        ->and(method_exists(MonthlyPayrollManagement::class, 'synchronizeAttendance'))->toBeFalse();
});

it('keeps final and paid synchronization controls hidden', function (PayrollStatus $status, PayrollPaymentStatus $paymentStatus) {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'status' => $status,
        'payment_status' => $paymentStatus,
    ]);

    Livewire::actingAs(payrollSyncUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertDontSeeHtml('data-testid="payroll-sync-actions"');
})->with([
    'final' => [PayrollStatus::Final, PayrollPaymentStatus::Unpaid],
    'paid' => [PayrollStatus::Draft, PayrollPaymentStatus::Paid],
]);

it('refreshes the parent summary without closing the payroll modal', function () {
    $unit = payrollSyncUnit();
    $employee = payrollSyncEmployee($unit);
    $payroll = payrollSyncPayroll($employee, $unit, [
        'total_earnings' => '200000.00',
        'net_amount' => '200000.00',
    ]);
    $component = payrollSyncComponent(PayrollCalculationMethod::ManualQuantityXRate);
    payrollSyncItem($payroll, $component, [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    payrollSyncConfiguration($employee, $component, rate: '60000.00');
    $actor = payrollSyncUser(User::ROLE_ADMIN_PAYROLL);
    $parent = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('unitFilter', (string) $unit->id)
        ->call('openPayrollFix', $payroll->id)
        ->assertSet('payrollFixId', $payroll->id);

    app(PayrollFixService::class)->synchronizePayrollConfiguration($actor, $payroll->id, payrollSyncVersions($payroll));

    $parent->dispatch('payroll-fix-synchronized')
        ->assertSet('payrollFixId', $payroll->id)
        ->assertSet('unitFilter', (string) $unit->id)
        ->assertSeeHtml('data-testid="summary-total-net" data-value="240000"');
});
