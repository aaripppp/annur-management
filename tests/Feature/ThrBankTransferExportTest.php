<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\ThrManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrBankTransferExportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('applies THR export eligibility and payment filters', function () {
    [$unpaidTransfer, $actor] = thrExportTransaction('transfer', PayrollPaymentStatus::Unpaid, '100000.00');
    [$paidCash] = thrExportTransaction('cash', PayrollPaymentStatus::Paid, '200000.00');
    [$zero] = thrExportTransaction('cash', PayrollPaymentStatus::Unpaid, '0.00');
    [$draft] = thrExportTransaction('cash', PayrollPaymentStatus::Unpaid, '300000.00', PayrollStatus::Draft);
    $service = app(ThrBankTransferExportService::class);

    $unpaidPreview = $service->preview($actor, [$unpaidTransfer->id, $paidCash->id, $zero->id, $draft->id], ThrBankTransferExportService::FILTER_UNPAID);
    $allPreview = $service->preview($actor, [$unpaidTransfer->id, $paidCash->id], ThrBankTransferExportService::FILTER_ALL);

    expect($unpaidPreview['export_count'])->toBe(1)
        ->and($unpaidPreview['total_amount'])->toBe('100000.00')
        ->and($unpaidPreview['ineligible_count'])->toBe(3)
        ->and($allPreview['export_count'])->toBe(2)
        ->and($allPreview['total_amount'])->toBe('300000.00');
});

it('creates one styled workbook with transfer rows before cash rows and an accurate total', function () {
    [$transfer, $actor] = thrExportTransaction('transfer', PayrollPaymentStatus::Unpaid, '100000.00');
    [$cash] = thrExportTransaction('cash', PayrollPaymentStatus::Paid, '200000.00');
    $service = app(ThrBankTransferExportService::class);
    $preview = $service->preview($actor, [$cash->id, $transfer->id], ThrBankTransferExportService::FILTER_ALL);

    $export = $service->create($actor, [$cash->id, $transfer->id], ThrBankTransferExportService::FILTER_ALL, $preview['versions']);
    $archive = new ZipArchive;

    try {
        expect($archive->open($export['path']))->toBeTrue();
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');

        expect($export['row_count'])->toBe(2)
            ->and($export['total_amount'])->toBe('300000.00')
            ->and($sheet)->toContain('DAFTAR TRANSFER THR')
            ->and($sheet)->toContain('Transfer Employee')
            ->and($sheet)->toContain('TUNAI')
            ->and(strpos($sheet, 'Transfer Employee'))->toBeLessThan(strpos($sheet, 'Cash Employee'));
    } finally {
        $archive->close();
        @unlink($export['path']);
    }
});

it('uses the finalization account snapshot and rejects stale confirmation', function () {
    [$transaction, $actor] = thrExportTransaction('transfer', PayrollPaymentStatus::Unpaid, '125000.00');
    $transaction->update([
        'bank_name' => 'Bank Snapshot',
        'bank_account_number' => '999999',
        'bank_account_holder_name' => 'Snapshot Holder',
    ]);
    $service = app(ThrBankTransferExportService::class);
    $preview = $service->preview($actor, [$transaction->id], ThrBankTransferExportService::FILTER_UNPAID);

    $transaction->update(['total_amount' => '126000.00']);

    expect(fn () => $service->create($actor, [$transaction->id], ThrBankTransferExportService::FILTER_UNPAID, $preview['versions']))
        ->toThrow(ValidationException::class);
});

it('rejects unauthorized export users', function () {
    [$transaction] = thrExportTransaction('cash', PayrollPaymentStatus::Unpaid, '100000.00');
    $unauthorized = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

    expect(fn () => app(ThrBankTransferExportService::class)->preview($unauthorized, [$transaction->id], ThrBankTransferExportService::FILTER_UNPAID))
        ->toThrow(AuthorizationException::class);
});

it('freezes the selected THR IDs when opening the export modal', function () {
    [$transaction, $actor] = thrExportTransaction('cash', PayrollPaymentStatus::Unpaid, '100000.00');

    Livewire::actingAs($actor)
        ->test(ThrManagement::class)
        ->call('setThrSelection', $transaction->id, true)
        ->call('openThrBankTransferExport')
        ->assertSet('isThrBankTransferExportOpen', true)
        ->assertSet('frozenThrBankTransferExportIds', [$transaction->id])
        ->assertSet('thrBankTransferPaymentFilter', ThrBankTransferExportService::FILTER_UNPAID);
});

/** @return array{0:ThrTransaction,1:User} */
function thrExportTransaction(
    string $snapshotType,
    PayrollPaymentStatus $paymentStatus,
    string $amount,
    PayrollStatus $status = PayrollStatus::Final,
): array {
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
        'employee_name' => $snapshotType === 'transfer' ? 'Transfer Employee' : 'Cash Employee',
        'position' => $employee->position,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_amount' => $amount,
        'bank_name' => $snapshotType === 'transfer' ? 'Bank Snapshot' : null,
        'bank_account_number' => $snapshotType === 'transfer' ? '123456' : null,
        'bank_account_holder_name' => $snapshotType === 'transfer' ? 'Snapshot Holder' : null,
        'bank_snapshot_at' => $snapshotType === 'transfer' ? now() : null,
        'finalized_at' => $status === PayrollStatus::Final ? now()->subDay() : null,
        'finalized_by' => $status === PayrollStatus::Final ? $actor->id : null,
        'paid_at' => $paymentStatus === PayrollPaymentStatus::Paid ? now() : null,
        'paid_by' => $paymentStatus === PayrollPaymentStatus::Paid ? $actor->id : null,
    ]);

    return [$transaction, $actor];
}
