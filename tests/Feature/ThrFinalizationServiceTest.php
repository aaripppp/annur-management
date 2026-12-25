<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrFinalizationService;
use Livewire\Livewire;

it('finalizes THR with a bank snapshot and preserves all items', function () {
    [$transaction, $employee] = thrLifecycleTransaction();
    EmployeeBankAccount::factory()->create(['employee_id' => $employee->id]);
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);

    $preview = $service->preview($actor, [$transaction->id]);
    $result = $service->finalize($actor, [$transaction->id], $preview['versions']);

    $transaction->refresh();

    expect($result['finalized_count'])->toBe(1)
        ->and($transaction->status)->toBe(PayrollStatus::Final)
        ->and($transaction->finalized_by)->toBe($actor->id)
        ->and($transaction->bank_name)->not->toBeNull()
        ->and($transaction->bank_snapshot_at)->not->toBeNull()
        ->and($transaction->items()->count())->toBe(4)
        ->and($transaction->total_amount)->toBe('1900000.00');
});

it('uses a cash snapshot when no complete active bank account exists', function () {
    [$transaction, $employee] = thrLifecycleTransaction();
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => '',
        'account_number' => '',
        'account_holder_name' => '',
    ]);
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);

    $preview = $service->preview($actor, [$transaction->id]);
    $service->finalize($actor, [$transaction->id], $preview['versions']);

    $transaction->refresh();
    expect($preview['cash_count'])->toBe(1)
        ->and($transaction->bank_name)->toBeNull()
        ->and($transaction->bank_snapshot_at)->toBeNull();
});

it('reopens only final unpaid THR without synchronizing or changing items', function () {
    [$transaction] = thrLifecycleTransaction();
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);
    $transaction->update([
        'status' => PayrollStatus::Final,
        'finalized_at' => now(),
        'finalized_by' => $actor->id,
        'bank_name' => 'Bank Mandiri',
        'bank_account_number' => '123',
        'bank_account_holder_name' => 'Pegawai',
        'bank_snapshot_at' => now(),
        'published_at' => now(),
        'published_by' => $actor->id,
    ]);
    $before = $transaction->items()->pluck('amount', 'component_key')->all();

    $preview = $service->previewReturnToDraft($actor, [$transaction->id]);
    $result = $service->returnToDraft($actor, [$transaction->id], $preview['versions']);

    $transaction->refresh();
    expect($result['reverted_count'])->toBe(1)
        ->and($transaction->status)->toBe(PayrollStatus::Draft)
        ->and($transaction->finalized_at)->toBeNull()
        ->and($transaction->bank_name)->toBeNull()
        ->and($transaction->published_at)->toBeNull()
        ->and($transaction->items()->pluck('amount', 'component_key')->all())->toBe($before);
});

it('rejects paid THR from reopening and protects final paid payment transitions', function () {
    [$reopenTransaction] = thrLifecycleTransaction();
    [$paidTransaction] = thrLifecycleTransaction();
    $actor = User::factory()->adminPayroll()->create();
    $reopenTransaction->update(['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Paid]);
    $paidTransaction->update([
        'status' => PayrollStatus::Final,
        'finalized_at' => now(),
        'finalized_by' => $actor->id,
    ]);
    $service = app(ThrFinalizationService::class);

    $reopenPreview = $service->previewReturnToDraft($actor, [$reopenTransaction->id]);
    $paidPreview = $service->previewMarkAsPaid($actor, [$paidTransaction->id]);

    expect($reopenPreview['ineligible_count'])->toBe(1)
        ->and($paidPreview['eligible_count'])->toBe(1);
});

it('marks only a validated final unpaid THR as paid and preserves snapshots', function () {
    [$transaction, $employee] = thrLifecycleTransaction();
    $account = EmployeeBankAccount::factory()->create(['employee_id' => $employee->id]);
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);
    $finalPreview = $service->preview($actor, [$transaction->id]);
    $service->finalize($actor, [$transaction->id], $finalPreview['versions']);
    $transaction->refresh();
    $bankName = $transaction->bank_name;
    $bankSnapshotAt = $transaction->bank_snapshot_at;
    $paidPreview = $service->previewMarkAsPaid($actor, [$transaction->id]);

    $result = $service->markAsPaid($actor, [$transaction->id], $paidPreview['versions']);

    $transaction->refresh();
    expect($result['paid_count'])->toBe(1)
        ->and($transaction->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($transaction->paid_by)->toBe($actor->id)
        ->and($transaction->bank_name)->toBe($bankName)
        ->and($transaction->bank_snapshot_at->equalTo($bankSnapshotAt))->toBeTrue()
        ->and($account->exists)->toBeTrue();
});

it('rejects incomplete or inconsistent THR during finalization', function () {
    [$transaction] = thrLifecycleTransaction();
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);
    $transaction->items()->where('component_key', 'TTM')->delete();

    $incomplete = $service->preview($actor, [$transaction->id]);

    expect($incomplete['eligible_count'])->toBe(0)
        ->and($incomplete['ineligible_count'])->toBe(1);

    $transaction = thrLifecycleTransaction()[0];
    $transaction->update(['total_amount' => '1.00']);
    $inconsistent = $service->preview($actor, [$transaction->id]);

    expect($inconsistent['eligible_count'])->toBe(0)
        ->and($inconsistent['ineligible_count'])->toBe(1);
});

it('rejects stale lifecycle confirmation versions', function () {
    [$transaction] = thrLifecycleTransaction();
    $actor = User::factory()->adminPayroll()->create();
    $service = app(ThrFinalizationService::class);
    $preview = $service->preview($actor, [$transaction->id]);
    $transaction->update(['total_amount' => '1900001.00']);

    $result = $service->finalize($actor, [$transaction->id], $preview['versions']);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(1)
        ->and($transaction->fresh()->status)->toBe(PayrollStatus::Draft);
});

it('blocks lifecycle confirmation while TTM changes are unsaved', function () {
    [$transaction] = thrLifecycleTransaction();
    $actor = User::factory()->adminPayroll()->create();

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->set('ttmInputs', [$transaction->id => '999999.00'])
        ->call('openFinalizeThrConfirmation')
        ->assertSet('lifecycleConfirmation', '')
        ->call('openReturnThrConfirmation')
        ->assertSet('lifecycleConfirmation', '')
        ->call('openMarkThrPaidConfirmation')
        ->assertSet('lifecycleConfirmation', '');
});

/** @return array{0:ThrTransaction,1:Employee} */
function thrLifecycleTransaction(): array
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
    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_amount' => '1900000.00',
    ]);

    foreach ([
        'GAJI_POKOK' => ['amount' => '1000000.00', 'sort_order' => 1],
        'TUNJANGAN_JABATAN' => ['amount' => '200000.00', 'sort_order' => 2],
        'TUNJANGAN_MASA_KERJA' => ['amount' => '300000.00', 'sort_order' => 3],
        'TTM' => ['amount' => '400000.00', 'sort_order' => 4],
    ] as $key => $data) {
        $transaction->items()->create([
            'payroll_component_id' => null,
            'component_key' => $key,
            'component_code' => $key,
            'component_name' => $key,
            'sort_order' => $data['sort_order'],
            'amount' => $data['amount'],
        ]);
    }

    return [$transaction, $employee];
}
