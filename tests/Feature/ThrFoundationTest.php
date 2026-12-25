<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

it('creates the THR tables with the required columns and indexes', function () {
    expect(Schema::hasColumns('thr_transactions', [
        'employee_id', 'period_year', 'employee_number', 'employee_name', 'position',
        'primary_unit_id', 'primary_unit_code', 'primary_unit_name', 'status',
        'payment_status', 'total_amount', 'bank_name', 'bank_account_number',
        'bank_account_holder_name', 'bank_snapshot_at', 'finalized_at', 'finalized_by',
        'paid_at', 'paid_by', 'published_at', 'published_by',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('thr_items', [
            'thr_transaction_id', 'payroll_component_id', 'component_key',
            'component_code', 'component_name', 'sort_order', 'amount',
        ]))->toBeTrue()
        ->and(Schema::hasIndex('thr_transactions', 'thr_transactions_employee_period_unique'))->toBeTrue()
        ->and(Schema::hasIndex('thr_transactions', 'thr_transactions_period_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex('thr_transactions', 'thr_transactions_period_unit_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex('thr_items', 'thr_items_transaction_component_unique'))->toBeTrue()
        ->and(Schema::getColumnType('thr_transactions', 'total_amount'))->toBeIn(['decimal', 'numeric'])
        ->and(Schema::getColumnType('thr_items', 'amount'))->toBeIn(['decimal', 'numeric']);
});

it('enforces one THR transaction per employee and year', function () {
    $transaction = thrFoundationTransaction();

    expect(fn () => ThrTransaction::query()->create([
        ...$transaction->only([
            'employee_id', 'period_year', 'employee_number', 'employee_name',
            'primary_unit_id', 'primary_unit_code', 'primary_unit_name',
        ]),
    ]))->toThrow(QueryException::class);
});

it('enforces one THR item per transaction and component key', function () {
    $transaction = thrFoundationTransaction();

    ThrItem::query()->create([
        'thr_transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'component_name' => 'TTM',
        'amount' => 0,
    ]);

    expect(fn () => ThrItem::query()->create([
        'thr_transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'component_name' => 'TTM',
        'amount' => 0,
    ]))->toThrow(QueryException::class);
});

it('rejects negative THR amounts', function () {
    $transaction = thrFoundationTransaction();

    expect(fn () => ThrItem::query()->create([
        'thr_transaction_id' => $transaction->id,
        'component_key' => 'TTM',
        'component_name' => 'TTM',
        'amount' => -1,
    ]))->toThrow(QueryException::class);
});

it('exposes THR relationships, enum casts, and encrypted bank snapshots', function () {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $component = PayrollComponent::factory()->create();
    $transaction = thrFoundationTransaction([
        'employee_id' => $employee->id,
        'primary_unit_id' => $unit->id,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'total_amount' => '2500000.50',
        'bank_account_number' => '001234567890',
        'bank_account_holder_name' => 'NUR AINI',
    ]);
    $item = ThrItem::query()->create([
        'thr_transaction_id' => $transaction->id,
        'payroll_component_id' => $component->id,
        'component_key' => 'GAJI_POKOK',
        'component_code' => $component->code,
        'component_name' => $component->name,
        'amount' => '2500000.50',
    ]);

    $stored = DB::table('thr_transactions')->where('id', $transaction->id)->firstOrFail();
    $freshTransaction = $transaction->fresh();

    expect($freshTransaction?->status)->toBe(PayrollStatus::Final)
        ->and($freshTransaction?->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($freshTransaction?->total_amount)->toBe('2500000.50')
        ->and($stored->bank_account_number)->not->toBe('001234567890')
        ->and($stored->bank_account_holder_name)->not->toBe('NUR AINI')
        ->and($freshTransaction?->bank_account_number)->toBe('001234567890')
        ->and($freshTransaction?->bank_account_holder_name)->toBe('NUR AINI')
        ->and($freshTransaction?->toArray())->not->toHaveKeys(['bank_account_number', 'bank_account_holder_name'])
        ->and($freshTransaction?->employee->is($employee))->toBeTrue()
        ->and($freshTransaction?->primaryUnit->is($unit))->toBeTrue()
        ->and($freshTransaction?->items->first()->is($item))->toBeTrue()
        ->and($item->fresh()->thrTransaction->is($transaction))->toBeTrue()
        ->and($item->fresh()->payrollComponent->is($component))->toBeTrue()
        ->and($employee->refresh()->thrTransactions->first()->is($transaction))->toBeTrue()
        ->and($component->refresh()->thrItems->first()->is($item))->toBeTrue();
});

it('restricts manage THR to active super admins and admin payroll', function (string $role, bool $expected) {
    $user = User::factory()->create(['role' => $role, 'is_active' => true]);

    expect(Gate::forUser($user)->allows('manage-thr'))->toBe($expected);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, true],
    'admin' => [User::ROLE_ADMIN, false],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
    'tu unit' => [User::ROLE_TU_UNIT, false],
    'employee' => [User::ROLE_EMPLOYEE, false],
]);

it('denies manage THR to inactive authorized roles', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'is_active' => false]);

    expect(Gate::forUser($user)->denies('manage-thr'))->toBeTrue();
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin payroll' => User::ROLE_ADMIN_PAYROLL,
]);

it('protects the THR route and Livewire page', function () {
    $adminPayroll = User::factory()->adminPayroll()->create();
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

    $this->actingAs($adminPayroll)->get(route('thr-management.index'))->assertOk();
    Livewire::actingAs($adminPayroll)->test(ThrManagement::class)->assertOk();
    $this->actingAs($admin)->get(route('thr-management.index'))->assertForbidden();
    Livewire::actingAs($admin)->test(ThrManagement::class)->assertForbidden();
    $this->get(route('thr-management.index'))->assertForbidden();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function thrFoundationTransaction(array $overrides = []): ThrTransaction
{
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();

    return ThrTransaction::query()->create(array_merge([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
    ], $overrides));
}
