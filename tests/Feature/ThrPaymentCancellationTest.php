<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrFinalizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

it('cancels a final paid THR and preserves finalization, snapshot, items, and nominal', function () {
    [$transaction, $actor] = thrCancellationPaidTransaction();
    $service = app(ThrFinalizationService::class);
    $before = [
        'status' => $transaction->status,
        'total_amount' => $transaction->total_amount,
        'bank_name' => $transaction->bank_name,
        'bank_account_number' => $transaction->bank_account_number,
        'bank_account_holder_name' => $transaction->bank_account_holder_name,
        'bank_snapshot_at' => $transaction->bank_snapshot_at,
        'finalized_at' => $transaction->finalized_at,
        'finalized_by' => $transaction->finalized_by,
        'items' => $transaction->items()->pluck('amount', 'component_key')->all(),
    ];
    $preview = $service->previewCancelPayment($actor, [$transaction->id]);

    $result = $service->cancelPayment($actor, [$transaction->id], $preview['versions']);

    $transaction->refresh();
    expect($result['cancelled_count'])->toBe(1)
        ->and($transaction->status)->toBe(PayrollStatus::Final)
        ->and($transaction->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($transaction->paid_at)->toBeNull()
        ->and($transaction->paid_by)->toBeNull()
        ->and($transaction->total_amount)->toBe($before['total_amount'])
        ->and($transaction->bank_name)->toBe($before['bank_name'])
        ->and($transaction->bank_account_number)->toBe($before['bank_account_number'])
        ->and($transaction->bank_account_holder_name)->toBe($before['bank_account_holder_name'])
        ->and($transaction->bank_snapshot_at->equalTo($before['bank_snapshot_at']))->toBeTrue()
        ->and($transaction->finalized_at->equalTo($before['finalized_at']))->toBeTrue()
        ->and($transaction->finalized_by)->toBe($before['finalized_by'])
        ->and($transaction->items()->pluck('amount', 'component_key')->all())->toBe($before['items']);
});

it('rejects draft and unpaid transactions from payment cancellation', function () {
    [$draft, $actor] = thrCancellationPaidTransaction();
    [$unpaidFinal] = thrCancellationPaidTransaction();
    $unpaidFinal->update(['payment_status' => PayrollPaymentStatus::Unpaid]);
    $draft->update(['status' => PayrollStatus::Draft]);
    $service = app(ThrFinalizationService::class);

    $preview = $service->previewCancelPayment($actor, [$draft->id, $unpaidFinal->id]);

    expect($preview['eligible_count'])->toBe(0)
        ->and($preview['ineligible_count'])->toBe(2);
});

it('rejects unauthorized users from payment cancellation', function () {
    [$transaction] = thrCancellationPaidTransaction();
    $unauthorized = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
    ]);

    expect(fn () => app(ThrFinalizationService::class)->previewCancelPayment($unauthorized, [$transaction->id]))
        ->toThrow(AuthorizationException::class);
});

it('rejects stale payment cancellation confirmation', function () {
    [$transaction, $actor] = thrCancellationPaidTransaction();
    $service = app(ThrFinalizationService::class);
    $preview = $service->previewCancelPayment($actor, [$transaction->id]);
    $transaction->update(['paid_at' => now()->addSecond()]);

    $result = $service->cancelPayment($actor, [$transaction->id], $preview['versions']);

    expect($result['cancelled_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(1)
        ->and($transaction->fresh()->payment_status)->toBe(PayrollPaymentStatus::Paid);
});

it('does not change a transaction when payment cancellation is repeated', function () {
    [$transaction, $actor] = thrCancellationPaidTransaction();
    $service = app(ThrFinalizationService::class);
    $preview = $service->previewCancelPayment($actor, [$transaction->id]);
    $service->cancelPayment($actor, [$transaction->id], $preview['versions']);
    $afterFirstCancellation = $transaction->fresh()->toArray();

    $secondPreview = $service->previewCancelPayment($actor, [$transaction->id]);
    $secondResult = $service->cancelPayment($actor, [$transaction->id], $secondPreview['versions']);

    expect($secondResult['cancelled_count'])->toBe(0)
        ->and($secondResult['ineligible_count'])->toBe(1)
        ->and($transaction->fresh()->toArray())->toBe($afterFirstCancellation);
});

it('supports payment cancellation through the THR bulk action modal', function () {
    [$transaction, $actor] = thrCancellationPaidTransaction();

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->call('setThrSelection', $transaction->id, true)
        ->call('openCancelThrPaymentConfirmation')
        ->assertSet('lifecycleConfirmation', 'cancel')
        ->call('cancelThrPayment')
        ->assertSet('lifecycleResult.cancelled_count', 1);

    expect($transaction->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid);
});

/** @return array{0:ThrTransaction,1:User} */
function thrCancellationPaidTransaction(): array
{
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    $employee = Employee::factory()->create(['is_active' => true, 'joined_at' => '2025-01-01']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    $actor = User::factory()->adminPayroll()->create();
    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'total_amount' => '1900000.00',
        'bank_name' => 'Bank Mandiri',
        'bank_account_number' => '123456789',
        'bank_account_holder_name' => $employee->name,
        'bank_snapshot_at' => now(),
        'finalized_at' => now()->subDay(),
        'finalized_by' => $actor->id,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);

    foreach ([
        'GAJI_POKOK' => '1000000.00',
        'TUNJANGAN_JABATAN' => '200000.00',
        'TUNJANGAN_MASA_KERJA' => '300000.00',
        'TTM' => '400000.00',
    ] as $key => $amount) {
        $transaction->items()->create([
            'component_key' => $key,
            'component_code' => $key,
            'component_name' => $key,
            'sort_order' => match ($key) {
                'GAJI_POKOK' => 1,
                'TUNJANGAN_JABATAN' => 2,
                'TUNJANGAN_MASA_KERJA' => 3,
                default => 4,
            },
            'amount' => $amount,
        ]);
    }

    return [$transaction, $actor];
}
