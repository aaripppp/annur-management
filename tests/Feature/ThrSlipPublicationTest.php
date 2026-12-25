<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrFinalizationService;
use App\Services\ThrSlipPublicationService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

it('publishes final unpaid and paid THR without changing business data', function () {
    [$unpaid, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid);
    [$paid] = createPublicationThr(PayrollPaymentStatus::Paid, actor: $actor);
    $service = app(ThrSlipPublicationService::class);
    $unpaidItems = $unpaid->items()->get()->toArray();
    $paidItems = $paid->items()->get()->toArray();
    $unpaidPreview = $service->preview($actor, [$unpaid->id, $paid->id]);

    $result = $service->publish($actor, [$unpaid->id, $paid->id], $unpaidPreview['versions']);
    $unpaid->refresh();
    $paid->refresh();

    expect($result['published_count'])->toBe(2)
        ->and($result['failed_count'])->toBe(0)
        ->and($unpaid->status)->toBe(PayrollStatus::Final)
        ->and($paid->status)->toBe(PayrollStatus::Final)
        ->and($unpaid->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($paid->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($unpaid->total_amount)->toBe('185.00')
        ->and($paid->total_amount)->toBe('185.00')
        ->and($unpaid->items()->get()->toArray())->toBe($unpaidItems)
        ->and($paid->items()->get()->toArray())->toBe($paidItems)
        ->and($unpaid->published_by)->toBe($actor->id)
        ->and($paid->published_by)->toBe($actor->id)
        ->and($unpaid->published_at)->not->toBeNull()
        ->and($paid->published_at)->not->toBeNull();
});

it('rejects draft, already published, and inconsistent publication state', function () {
    [$draft, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid, PayrollStatus::Draft, actor: null);
    [$published] = createPublicationThr(PayrollPaymentStatus::Unpaid, published: true, actor: $actor);
    [$inconsistent] = createPublicationThr(PayrollPaymentStatus::Unpaid, actor: $actor);
    $inconsistent->update(['published_by' => $actor->id]);

    $preview = app(ThrSlipPublicationService::class)->preview($actor, [
        $draft->id,
        $published->id,
        $inconsistent->id,
    ]);

    expect($preview['eligible_count'])->toBe(0)
        ->and($preview['ineligible_count'])->toBe(3)
        ->and(collect($preview['ineligible_rows'])->pluck('reason')->all())
        ->toContain('Hanya transaksi THR berstatus Final yang dapat diterbitkan.')
        ->toContain('Slip THR sudah diterbitkan.')
        ->toContain('Status publikasi THR tidak konsisten.');
});

it('rejects unauthorized and stale publication confirmations', function () {
    [$transaction, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid);
    $unauthorized = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $service = app(ThrSlipPublicationService::class);

    expect(fn () => $service->preview($unauthorized, [$transaction->id]))
        ->toThrow(AuthorizationException::class);

    $preview = $service->preview($actor, [$transaction->id]);
    $transaction->update(['total_amount' => '186.00']);
    $result = $service->publish($actor, [$transaction->id], $preview['versions']);

    expect($result['published_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(1)
        ->and($transaction->fresh()->published_at)->toBeNull();
});

it('keeps publication when payment is cancelled and clears it when returned to draft', function () {
    [$transaction, $actor] = createPublicationThr(PayrollPaymentStatus::Paid);
    $publication = app(ThrSlipPublicationService::class);
    $publicationPreview = $publication->preview($actor, [$transaction->id]);
    $publication->publish($actor, [$transaction->id], $publicationPreview['versions']);
    $transaction->refresh();

    $lifecycle = app(ThrFinalizationService::class);
    $cancelPreview = $lifecycle->previewCancelPayment($actor, [$transaction->id]);
    $lifecycle->cancelPayment($actor, [$transaction->id], $cancelPreview['versions']);
    $transaction->refresh();

    expect($transaction->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($transaction->published_at)->not->toBeNull()
        ->and($transaction->published_by)->toBe($actor->id);

    $returnPreview = $lifecycle->previewReturnToDraft($actor, [$transaction->id]);
    $lifecycle->returnToDraft($actor, [$transaction->id], $returnPreview['versions']);
    $transaction->refresh();

    expect($transaction->status)->toBe(PayrollStatus::Draft)
        ->and($transaction->published_at)->toBeNull()
        ->and($transaction->published_by)->toBeNull();
});

it('does not republish automatically when a returned transaction is finalized again', function () {
    [$transaction, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid);
    $publication = app(ThrSlipPublicationService::class);
    $publicationPreview = $publication->preview($actor, [$transaction->id]);
    $publication->publish($actor, [$transaction->id], $publicationPreview['versions']);

    $lifecycle = app(ThrFinalizationService::class);
    $returnPreview = $lifecycle->previewReturnToDraft($actor, [$transaction->id]);
    $lifecycle->returnToDraft($actor, [$transaction->id], $returnPreview['versions']);
    $transaction->refresh();

    $finalizePreview = $lifecycle->preview($actor, [$transaction->id]);
    $lifecycle->finalize($actor, [$transaction->id], $finalizePreview['versions']);
    $transaction->refresh();

    expect($transaction->status)->toBe(PayrollStatus::Final)
        ->and($transaction->published_at)->toBeNull()
        ->and($transaction->published_by)->toBeNull();
});

it('publishes through the THR selection modal and resets selection after success', function () {
    [$transaction, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid);

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->call('setThrSelection', $transaction->id, true)
        ->call('openThrSlipPublicationConfirmation')
        ->assertSet('isThrSlipPublicationConfirmationOpen', true)
        ->assertSet('frozenThrSlipPublicationIds', [$transaction->id])
        ->assertSee('Dapat diterbitkan')
        ->call('publishThrSlips')
        ->assertSet('selectedThrTransactionIds', [])
        ->assertSet('allFilteredThrSelected', false)
        ->assertSet('thrSlipPublicationResult.published_count', 1);
});

it('keeps selection when publication fails after a stale confirmation', function () {
    [$transaction, $actor] = createPublicationThr(PayrollPaymentStatus::Unpaid);
    $component = Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->call('setThrSelection', $transaction->id, true)
        ->call('openThrSlipPublicationConfirmation');

    $transaction->update(['employee_name' => 'Changed after preview']);
    $component
        ->call('publishThrSlips')
        ->assertSet('selectedThrTransactionIds', [$transaction->id])
        ->assertSet('thrSlipPublicationResult.failed_count', 1);
});

/**
 * @return array{0:ThrTransaction,1:User}
 */
function createPublicationThr(
    PayrollPaymentStatus $paymentStatus,
    PayrollStatus $status = PayrollStatus::Final,
    bool $published = false,
    ?User $actor = null,
): array {
    $actor ??= User::factory()->adminPayroll()->create();
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'employee_number' => $employee->employee_number,
        'employee_name' => 'Publication Employee',
        'position' => 'Guru',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_amount' => '185.00',
        'finalized_at' => $status === PayrollStatus::Final ? now()->subDay() : null,
        'finalized_by' => $status === PayrollStatus::Final ? $actor->id : null,
        'paid_at' => $paymentStatus === PayrollPaymentStatus::Paid ? now() : null,
        'paid_by' => $paymentStatus === PayrollPaymentStatus::Paid ? $actor->id : null,
        'published_at' => $published ? now() : null,
        'published_by' => $published ? $actor->id : null,
    ]);

    foreach ([
        ['GAJI_POKOK', 'Gaji Pokok', '100.00'],
        ['TUNJANGAN_JABATAN', 'Tunjangan Jabatan', '50.00'],
        ['TUNJANGAN_MASA_KERJA', 'Tunjangan Masa Kerja', '25.00'],
        ['TTM', 'TTM', '10.00'],
    ] as $sortOrder => [$key, $name, $amount]) {
        ThrItem::query()->create([
            'thr_transaction_id' => $transaction->id,
            'component_key' => $key,
            'component_name' => $name,
            'sort_order' => $sortOrder,
            'amount' => $amount,
        ]);
    }

    return [$transaction, $actor];
}
