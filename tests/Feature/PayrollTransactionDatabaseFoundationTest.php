<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeDeletionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

it('creates the payroll transaction tables with their final columns and indexes', function () {
    expect(Schema::hasColumns('payrolls', [
        'employee_id',
        'period_year',
        'period_month',
        'period_start_date',
        'period_end_date',
        'employee_number',
        'employee_name',
        'position',
        'primary_unit_id',
        'primary_unit_code',
        'primary_unit_name',
        'status',
        'payment_status',
        'total_earnings',
        'total_deductions',
        'net_amount',
        'bank_name',
        'bank_account_number',
        'bank_account_holder_name',
        'bank_snapshot_at',
        'finalized_at',
        'finalized_by',
        'paid_at',
        'paid_by',
        'published_at',
        'published_by',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('payroll_items', [
            'payroll_id',
            'payroll_component_id',
            'component_code',
            'component_name',
            'component_type',
            'calculation_method',
            'sort_order',
            'tu_can_input_quantity',
            'quantity',
            'rate',
            'amount',
        ]))->toBeTrue()
        ->and(Schema::hasIndex('payrolls', 'payrolls_employee_period_unique'))->toBeTrue()
        ->and(Schema::hasIndex('payrolls', 'payrolls_period_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex('payrolls', 'payrolls_period_unit_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex('payroll_items', 'payroll_items_payroll_component_unique'))->toBeTrue()
        ->and(Schema::getColumnType('payrolls', 'total_earnings'))->toBeIn(['decimal', 'numeric'])
        ->and(Schema::getColumnType('payroll_items', 'quantity'))->toBeIn(['decimal', 'numeric'])
        ->and(Schema::getColumnType('payroll_items', 'rate'))->toBeIn(['decimal', 'numeric'])
        ->and(Schema::getColumnType('payroll_items', 'amount'))->toBeIn(['decimal', 'numeric']);
});

it('enforces one payroll per employee and period', function () {
    $payroll = Payroll::factory()->create([
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
    ]);

    expect(fn () => Payroll::factory()->create([
        'employee_id' => $payroll->employee_id,
        'period_year' => 2026,
        'period_month' => 12,
    ]))->toThrow(QueryException::class);
});

it('enforces one item per payroll and master component', function () {
    $item = PayrollItem::factory()->create();

    expect(fn () => PayrollItem::factory()->create([
        'payroll_id' => $item->payroll_id,
        'payroll_component_id' => $item->payroll_component_id,
    ]))->toThrow(QueryException::class);
});

it('enforces payroll foreign keys restrictive history and item cascade deletion', function () {
    $payroll = Payroll::factory()->create();
    $item = PayrollItem::factory()->create(['payroll_id' => $payroll->id]);

    expect(fn () => Payroll::factory()->create(['employee_id' => 999_999_999]))
        ->toThrow(QueryException::class)
        ->and(fn () => PayrollItem::factory()->create(['payroll_id' => 999_999_999]))
        ->toThrow(QueryException::class)
        ->and(fn () => $payroll->employee()->firstOrFail()->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => $payroll->primaryUnit()->firstOrFail()->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => $item->payrollComponent()->firstOrFail()->delete())
        ->toThrow(QueryException::class);

    expect($payroll->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull();

    $payroll->delete();

    expect($item->fresh())->toBeNull();
});

it('nulls deleted transaction actors while preserving the payroll', function () {
    $finalizer = User::factory()->create();
    $payer = User::factory()->create();
    $publisher = User::factory()->create();
    $payroll = Payroll::factory()->create([
        'finalized_by' => $finalizer->id,
        'paid_by' => $payer->id,
        'published_by' => $publisher->id,
    ]);

    $finalizer->delete();
    $payer->delete();
    $publisher->delete();
    $payroll->refresh();

    expect($payroll->finalized_by)->toBeNull()
        ->and($payroll->paid_by)->toBeNull()
        ->and($payroll->published_by)->toBeNull();
});

it('exposes payroll relationships enums and typed transaction values', function () {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $component = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'tu_can_input_quantity' => true,
    ]);
    $finalizer = User::factory()->create();
    $payer = User::factory()->create();
    $publisher = User::factory()->create();
    $payroll = Payroll::factory()->create([
        'employee_id' => $employee->id,
        'primary_unit_id' => $unit->id,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'total_earnings' => '2500000.50',
        'total_deductions' => '1500.50',
        'net_amount' => '2498500.00',
        'finalized_at' => '2026-12-26 08:00:00',
        'finalized_by' => $finalizer->id,
        'paid_at' => '2026-12-27 08:00:00',
        'paid_by' => $payer->id,
        'published_at' => '2026-12-28 08:00:00',
        'published_by' => $publisher->id,
    ]);
    $item = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => $component->id,
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '22.50',
        'rate' => '60000.25',
        'amount' => '1350005.63',
        'tu_can_input_quantity' => true,
    ]);
    $payroll->refresh();
    $item->refresh();

    expect($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($payroll->total_earnings)->toBe('2500000.50')
        ->and($payroll->total_deductions)->toBe('1500.50')
        ->and($payroll->net_amount)->toBe('2498500.00')
        ->and($payroll->period_start_date->toDateString())->toBe(substr((string) $payroll->getRawOriginal('period_start_date'), 0, 10))
        ->and($payroll->finalized_at)->not->toBeNull()
        ->and($item->component_type)->toBe(PayrollComponentType::Deduction)
        ->and($item->calculation_method)->toBe(PayrollCalculationMethod::AttendanceQuantityXRate)
        ->and($item->tu_can_input_quantity)->toBeTrue()
        ->and($item->quantity)->toBe('22.50')
        ->and($item->rate)->toBe('60000.25')
        ->and($item->amount)->toBe('1350005.63')
        ->and($payroll->employee->is($employee))->toBeTrue()
        ->and($payroll->primaryUnit->is($unit))->toBeTrue()
        ->and($payroll->items->first()->is($item))->toBeTrue()
        ->and($payroll->finalizer->is($finalizer))->toBeTrue()
        ->and($payroll->payer->is($payer))->toBeTrue()
        ->and($payroll->publisher->is($publisher))->toBeTrue()
        ->and($item->payroll->is($payroll))->toBeTrue()
        ->and($item->payrollComponent->is($component))->toBeTrue()
        ->and($employee->refresh()->payrolls->first()->is($payroll))->toBeTrue()
        ->and($component->refresh()->payrollItems->first()->is($item))->toBeTrue()
        ->and($unit->refresh()->payrolls->first()->is($payroll))->toBeTrue();
});

it('encrypts payroll bank snapshots and hides sensitive values from serialization', function () {
    $payroll = Payroll::factory()->create([
        'bank_name' => 'Bank Syariah',
        'bank_account_number' => '001234567890',
        'bank_account_holder_name' => 'NUR AINI',
        'bank_snapshot_at' => '2026-12-26 08:00:00',
    ]);
    $stored = DB::table('payrolls')->where('id', $payroll->id)->firstOrFail();
    $freshPayroll = $payroll->fresh();

    expect($stored->bank_account_number)->not->toBe('001234567890')
        ->and($stored->bank_account_holder_name)->not->toBe('NUR AINI')
        ->and($freshPayroll?->bank_account_number)->toBe('001234567890')
        ->and($freshPayroll?->bank_account_holder_name)->toBe('NUR AINI')
        ->and($freshPayroll?->bank_snapshot_at)->not->toBeNull()
        ->and($freshPayroll?->toArray())->not->toHaveKeys([
            'bank_account_number',
            'bank_account_holder_name',
        ]);
});

it('blocks employee force deletion and preserves payroll history', function () {
    $employee = Employee::factory()->create(['employee_number' => 'PAYROLL-HISTORY']);
    $payroll = Payroll::factory()->create(['employee_id' => $employee->id]);
    $item = PayrollItem::factory()->create(['payroll_id' => $payroll->id]);
    $actor = User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'is_active' => true,
    ]);
    $service = app(EmployeeDeletionService::class);
    $impact = $service->preview($employee, $actor);

    expect($impact['payroll_history'])->toBe([
        'count' => 1,
        'blocks_deletion' => true,
        'message' => EmployeeDeletionService::PAYROLL_HISTORY_DELETION_MESSAGE,
    ])->and(fn () => $service->delete($employee, $actor, $employee->employee_number))
        ->toThrow(ValidationException::class, 'riwayat penggajian')
        ->and($employee->fresh())->not->toBeNull()
        ->and($payroll->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull();
});
