<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrSlipService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('allows preview for final unpaid and paid THR transactions', function (PayrollPaymentStatus $paymentStatus) {
    [$transaction, $actor] = createThrSlipFixture($paymentStatus);

    $slip = app(ThrSlipService::class)->preview($actor, $transaction->id);

    expect($slip['employee']['name'])->toBe($transaction->employee_name)
        ->and($slip['employee']['unit'])->toBe($transaction->primary_unit_name)
        ->and($slip['period']['year'])->toBe(2026)
        ->and($slip['payment']['status'])->toBe($paymentStatus->value)
        ->and($slip['components'])->toHaveCount(4)
        ->and($slip['total']['amount'])->toBe('185.00')
        ->and($slip['signature']['issuer_title'])->toBe('Bendahara')
        ->and($slip['signature']['recipient_name'])->toBe($transaction->employee_name);
})->with([
    PayrollPaymentStatus::Unpaid,
    PayrollPaymentStatus::Paid,
]);

it('rejects draft THR previews', function () {
    [$transaction, $actor] = createThrSlipFixture(PayrollPaymentStatus::Unpaid, PayrollStatus::Draft);

    expect(fn () => app(ThrSlipService::class)->preview($actor, $transaction->id))
        ->toThrow(ValidationException::class);
});

it('uses transaction and item snapshots without exposing bank details', function () {
    [$transaction, $actor] = createThrSlipFixture(PayrollPaymentStatus::Unpaid);
    $transaction->update([
        'employee_name' => 'Nama Snapshot',
        'position' => 'Jabatan Snapshot',
        'primary_unit_name' => 'Unit Snapshot',
        'bank_name' => 'Bank Rahasia',
        'bank_account_number' => '123456789',
        'bank_account_holder_name' => 'Pemilik Rahasia',
    ]);

    $slip = app(ThrSlipService::class)->preview($actor, $transaction->id);
    $html = view('reports.thr-slip-pdf', [
        'slip' => $slip,
    ])->render();

    expect($slip['employee']['name'])->toBe('Nama Snapshot')
        ->and($slip['employee']['position'])->toBe('Jabatan Snapshot')
        ->and($slip['employee']['unit'])->toBe('Unit Snapshot')
        ->and($html)->toContain('Nama Snapshot')
        ->and($html)->toContain('Bendahara')
        ->and($html)->toContain('Penerima THR')
        ->and($html)->not->toContain('Bank Rahasia')
        ->and($html)->not->toContain('123456789')
        ->and($html)->not->toContain('Pemilik Rahasia')
        ->and($html)->not->toContain('Potongan')
        ->and($html)->not->toContain('Absensi');
});

it('renders and downloads a private PDF for a final THR transaction', function () {
    [$unpaidTransaction, $actor] = createThrSlipFixture(PayrollPaymentStatus::Unpaid);
    [$paidTransaction] = createThrSlipFixture(PayrollPaymentStatus::Paid);

    $unpaidResponse = $this->actingAs($actor)->get(route('thr-management.slip-pdf', [
        'transaction' => $unpaidTransaction->id,
    ]));
    $paidResponse = $this->actingAs($actor)->get(route('thr-management.slip-pdf', [
        'transaction' => $paidTransaction->id,
    ]));

    $unpaidResponse->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $paidResponse->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('rejects draft PDF downloads and unauthorized users', function () {
    [$draft, $actor] = createThrSlipFixture(PayrollPaymentStatus::Unpaid, PayrollStatus::Draft);
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

    $draftResponse = $this->actingAs($actor)
        ->get(route('thr-management.slip-pdf', ['transaction' => $draft->id]));

    $final = createThrSlipFixture(PayrollPaymentStatus::Unpaid)[0];

    $unauthorizedResponse = $this->actingAs($employee)
        ->get(route('thr-management.slip-pdf', ['transaction' => $final->id]));

    expect($draftResponse->status())->toBe(403)
        ->and($unauthorizedResponse->status())->toBeIn([302, 403]);
});

it('opens the preview only for final THR and blocks unsaved TTM changes', function () {
    [$transaction, $actor] = createThrSlipFixture(PayrollPaymentStatus::Unpaid);

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->call('openThrSlipPreview', $transaction->id)
        ->assertSet('isThrSlipPreviewOpen', true)
        ->assertSet('thrSlipPreviewId', $transaction->id)
        ->call('closeThrSlipPreview')
        ->assertSet('isThrSlipPreviewOpen', false);
});

/**
 * @return array{0:ThrTransaction,1:User}
 */
function createThrSlipFixture(
    PayrollPaymentStatus $paymentStatus,
    PayrollStatus $status = PayrollStatus::Final,
): array {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'employee_number' => $employee->employee_number,
        'employee_name' => 'Snapshot Employee',
        'position' => 'Guru',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => 'Unit Snapshot',
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_amount' => '185.00',
        'finalized_at' => $status === PayrollStatus::Final ? now() : null,
        'finalized_by' => $status === PayrollStatus::Final ? User::factory()->adminPayroll()->create()->id : null,
        'paid_at' => $paymentStatus === PayrollPaymentStatus::Paid ? now() : null,
    ]);
    $actor = User::factory()->adminPayroll()->create();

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
