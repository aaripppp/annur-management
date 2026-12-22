<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\PayrollQuantityInput;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeUnitAssignmentService;
use App\Services\PayrollSynchronizationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-14 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payrollUnitSyncUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $overrides));
}

function payrollUnitSyncUnit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'name' => 'Unit '.$code]);
}

function payrollUnitSyncEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $overrides));
}

function payrollUnitSyncPlacement(Employee $employee, SchoolUnit $unit, string $from, ?string $until, bool $primary = true): EmployeeUnit
{
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => $from,
        'effective_until' => $until,
        'is_primary' => $primary,
    ]);
}

function payrollUnitSyncPayroll(Employee $employee, SchoolUnit $unit, array $overrides = []): Payroll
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
        'total_earnings' => '150000.00',
        'total_deductions' => '0.00',
        'net_amount' => '150000.00',
    ], $overrides));
}

function payrollUnitSyncItem(Payroll $payroll, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => PayrollComponent::factory()->create()->id,
        'component_code' => 'COMPONENT_01',
        'component_name' => 'Komponen Uji',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'sort_order' => 1,
        'tu_can_input_quantity' => true,
        'quantity' => '3.00',
        'rate' => '50000.00',
        'amount' => '150000.00',
    ], $overrides));
}

it('moves a Draft Unpaid payroll snapshot to the current primary unit without touching items', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', '2026-12-01', true);
    payrollUnitSyncPlacement($employee, $sma, '2026-12-01', null, true);
    $payroll = payrollUnitSyncPayroll($employee, $smp);
    $item = payrollUnitSyncItem($payroll);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    $fresh = $payroll->fresh();

    expect($result)->toBe(['updated_count' => 1, 'unchanged_count' => 0, 'skipped_count' => 0])
        ->and($fresh->primary_unit_id)->toBe($sma->id)
        ->and($fresh->primary_unit_code)->toBe('SMA')
        ->and($fresh->primary_unit_name)->toBe('Unit SMA')
        ->and($fresh->employee_id)->toBe($employee->id)
        ->and($fresh->status)->toBe(PayrollStatus::Draft)
        ->and($fresh->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($fresh->net_amount)->toBe('150000.00')
        ->and($item->fresh()->quantity)->toBe('3.00')
        ->and($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('150000.00');
});

it('does not write when the snapshot already matches the current primary unit', function () {
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $sma, '2025-01-01', null, true);
    $payroll = payrollUnitSyncPayroll($employee, $sma);
    $originalUpdatedAt = $payroll->fresh()->updated_at;

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $sma->id,
    );

    expect($result)->toBe(['updated_count' => 0, 'unchanged_count' => 1, 'skipped_count' => 0])
        ->and($payroll->fresh()->primary_unit_id)->toBe($sma->id)
        ->and($payroll->fresh()->updated_at->equalTo($originalUpdatedAt))->toBeTrue();
});

it('resolves the unit at the synchronization date instead of the period end date', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    // Change becomes effective after "today" (2026-12-14) but before period end (2026-12-25).
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', '2026-12-20', true);
    payrollUnitSyncPlacement($employee, $sma, '2026-12-20', null, true);
    $payroll = payrollUnitSyncPayroll($employee, $smp);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect($result)->toBe(['updated_count' => 0, 'unchanged_count' => 1, 'skipped_count' => 0])
        ->and($payroll->fresh()->primary_unit_code)->toBe('SMP');
});

it('never changes Final or Paid payrolls', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $finalEmployee = payrollUnitSyncEmployee();
    $paidEmployee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($finalEmployee, $sma, '2025-01-01', null, true);
    payrollUnitSyncPlacement($paidEmployee, $sma, '2025-01-01', null, true);
    $final = payrollUnitSyncPayroll($finalEmployee, $smp, ['status' => PayrollStatus::Final]);
    $paid = payrollUnitSyncPayroll($paidEmployee, $smp, ['payment_status' => PayrollPaymentStatus::Paid]);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect($result)->toBe(['updated_count' => 0, 'unchanged_count' => 0, 'skipped_count' => 2])
        ->and($final->fresh()->primary_unit_code)->toBe('SMP')
        ->and($paid->fresh()->primary_unit_code)->toBe('SMP');
});

it('does not change payrolls from other periods', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $sma, '2025-01-01', null, true);
    $november = payrollUnitSyncPayroll($employee, $smp, ['period_month' => 11]);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect($result)->toBe(['updated_count' => 0, 'unchanged_count' => 0, 'skipped_count' => 0])
        ->and($november->fresh()->primary_unit_code)->toBe('SMP');
});

it('skips payrolls whose employee has no active primary unit', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $employee = payrollUnitSyncEmployee();
    $payroll = payrollUnitSyncPayroll($employee, $smp);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect($result)->toBe(['updated_count' => 0, 'unchanged_count' => 0, 'skipped_count' => 1])
        ->and($payroll->fresh()->primary_unit_code)->toBe('SMP');
});

it('uses only the primary placement and ignores additional units', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $sma, '2025-01-01', null, true);
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', null, false);
    $payroll = payrollUnitSyncPayroll($employee, $smp);

    $result = app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect($result)->toBe(['updated_count' => 1, 'unchanged_count' => 0, 'skipped_count' => 0])
        ->and($payroll->fresh()->primary_unit_code)->toBe('SMA');
});

it('denies the unit sync to non-payroll-admin roles including TU Unit', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', null, true);
    payrollUnitSyncPayroll($employee, $smp);

    foreach ([User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        expect(fn () => app(PayrollSynchronizationService::class)->synchronizeUnits(
            payrollUnitSyncUser($role),
            2026,
            12,
            $smp->id,
        ))->toThrow(AuthorizationException::class);
    }

    expect(fn () => app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SMP]),
        2026,
        12,
        $smp->id,
    ))->toThrow(AuthorizationException::class);
});

it('shifts TU visibility across units after the move', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $sma = payrollUnitSyncUnit('SMA');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', '2026-12-01', true);
    payrollUnitSyncPlacement($employee, $sma, '2026-12-01', null, true);
    $payroll = payrollUnitSyncPayroll($employee, $smp);

    app(PayrollSynchronizationService::class)->synchronizeUnits(
        payrollUnitSyncUser(),
        2026,
        12,
        $smp->id,
    );

    expect(Payroll::query()->where('primary_unit_id', $smp->id)->whereKey($payroll->id)->exists())->toBeFalse()
        ->and(Payroll::query()->where('primary_unit_id', $sma->id)->whereKey($payroll->id)->exists())->toBeTrue();
});

it('resolves current primary units in a single batch without N+1', function () {
    $sma = payrollUnitSyncUnit('SMA');
    $employees = collect(range(1, 5))->map(fn (): Employee => payrollUnitSyncEmployee());
    $employees->each(fn (Employee $employee) => payrollUnitSyncPlacement($employee, $sma, '2025-01-01', null, true));

    DB::flushQueryLog();
    DB::enableQueryLog();

    $result = app(EmployeeUnitAssignmentService::class)->currentPrimaryUnits(
        $employees->pluck('id')->all(),
        CarbonImmutable::now('Asia/Jakarta'),
    );

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($result)->toHaveCount(5)
        ->and($queries->filter(fn (string $query): bool => str_contains($query, 'employee_units'))->count())->toBe(1);
});

it('renders the unit sync button and opens the confirmation modal', function () {
    $smp = payrollUnitSyncUnit('SMP');
    $employee = payrollUnitSyncEmployee();
    payrollUnitSyncPlacement($employee, $smp, '2025-01-01', null, true);
    payrollUnitSyncPayroll($employee, $smp);

    $component = Livewire::actingAs(payrollUnitSyncUser())
        ->test(PayrollQuantityInput::class)
        ->assertSeeHtml('data-testid="sync-payroll-unit"')
        ->call('openUnitSyncConfirmation')
        ->assertSet('bulkSyncConfirmation', 'unit')
        ->assertSee('Sinkronisasi Unit')
        ->assertSee('Perbarui unit utama pegawai pada payroll Draft berdasarkan penempatan unit terkini?')
        ->assertSee('Payroll Final dan Paid tidak akan diubah')
        ->assertSee('Sinkronisasi Unit');
});
