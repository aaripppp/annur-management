<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\EmployeePayslips;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\ThrFinalizationService;
use App\Services\ThrSlipPublicationService;
use App\Services\ThrSlipService;
use Livewire\Livewire;

it('lists only final published THR slips owned by the employee', function () {
    [$user, $employee] = createEmployeeThrUser('THR-EMP-001');
    [, $otherEmployee] = createEmployeeThrUser('THR-EMP-002');
    $visibleUnpaid = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, published: true, periodYear: 2026);
    $visiblePaid = createEmployeeThr($employee, PayrollPaymentStatus::Paid, published: true, periodYear: 2025);
    $draft = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, PayrollStatus::Draft, periodYear: 2024);
    $unpublished = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, periodYear: 2023);
    $other = createEmployeeThr($otherEmployee, PayrollPaymentStatus::Unpaid, published: true);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->call('selectTab', 'thr')
        ->assertSet('activeTab', 'thr')
        ->assertSee('THR 2026')
        ->assertSee('Rp 1.850.000');

    $html = $component->html();

    expect($html)->toContain('employee-thr-slip-'.$visibleUnpaid->id)
        ->not->toContain('employee-thr-slip-'.$draft->id)
        ->not->toContain('employee-thr-slip-'.$unpublished->id)
        ->not->toContain('employee-thr-slip-'.$other->id);

    $component->set('selectedThrYear', 2025)
        ->assertSee('THR 2025');
    expect($component->html())->toContain('employee-thr-slip-'.$visiblePaid->id);
});

it('supports separate THR year state and keeps payroll as the default tab', function () {
    [$user, $employee] = createEmployeeThrUser('THR-EMP-003');
    createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, published: true, periodYear: 2025);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSet('activeTab', 'payroll')
        ->assertSet('selectedYear', 2026)
        ->call('selectTab', 'thr')
        ->assertSet('selectedThrYear', 2025);

    $component->set('selectedThrYear', 2025)
        ->assertSet('selectedThrYear', 2025)
        ->assertSee('THR 2025');
});

it('allows final published unpaid and paid THR detail and PDF access', function () {
    [$user, $employee] = createEmployeeThrUser('THR-EMP-004');
    $unpaid = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, published: true, periodYear: 2026);
    $paid = createEmployeeThr($employee, PayrollPaymentStatus::Paid, published: true, periodYear: 2025);

    $service = app(ThrSlipService::class);
    expect($service->forEmployee($user, $unpaid->id)['total']['amount'])->toBe('1850000.00')
        ->and($service->forEmployee($user, $paid->id)['payment']['status'])->toBe(PayrollPaymentStatus::Paid->value);

    $detail = $this->actingAs($user)->get(route('employee.thr-slips.show', $unpaid));
    $detail->assertOk()
        ->assertSee('Detail Slip THR')
        ->assertSee('Gaji Pokok')
        ->assertSee('Tunjangan Jabatan')
        ->assertSee('Tunjangan Masa Kerja')
        ->assertSee('TTM')
        ->assertSee('Rp 1.850.000');

    $pdf = $this->actingAs($user)->get(route('employee.thr-slips.pdf', $paid));
    $pdf->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('rejects draft, unpublished, and another employees THR URLs', function () {
    [$user, $employee] = createEmployeeThrUser('THR-EMP-005');
    [, $otherEmployee] = createEmployeeThrUser('THR-EMP-006');
    $draft = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, PayrollStatus::Draft, periodYear: 2026);
    $unpublished = createEmployeeThr($employee, PayrollPaymentStatus::Unpaid, periodYear: 2025);
    $other = createEmployeeThr($otherEmployee, PayrollPaymentStatus::Unpaid, published: true);

    $this->actingAs($user)->get(route('employee.thr-slips.show', $draft))->assertForbidden();
    $this->actingAs($user)->get(route('employee.thr-slips.show', $unpublished))->assertForbidden();
    $this->actingAs($user)->get(route('employee.thr-slips.show', $other))->assertForbidden();
    $this->actingAs($user)->get(route('employee.thr-slips.pdf', $draft))->assertForbidden();
    $this->actingAs($user)->get(route('employee.thr-slips.pdf', $other))->assertForbidden();
});

it('keeps access after payment cancellation, removes it on return to draft, and restores it after publication', function () {
    [$user, $employee] = createEmployeeThrUser('THR-EMP-007');
    $transaction = createEmployeeThr($employee, PayrollPaymentStatus::Paid, published: true);
    $admin = User::factory()->adminPayroll()->create();
    $lifecycle = app(ThrFinalizationService::class);

    $cancelPreview = $lifecycle->previewCancelPayment($admin, [$transaction->id]);
    $lifecycle->cancelPayment($admin, [$transaction->id], $cancelPreview['versions']);
    $this->actingAs($user)->get(route('employee.thr-slips.show', $transaction))->assertOk();

    $returnPreview = $lifecycle->previewReturnToDraft($admin, [$transaction->id]);
    $lifecycle->returnToDraft($admin, [$transaction->id], $returnPreview['versions']);
    $this->actingAs($user)->get(route('employee.thr-slips.show', $transaction))->assertForbidden();

    $finalizePreview = $lifecycle->preview($admin, [$transaction->id]);
    $lifecycle->finalize($admin, [$transaction->id], $finalizePreview['versions']);
    $this->actingAs($user)->get(route('employee.thr-slips.show', $transaction))->assertForbidden();

    $publication = app(ThrSlipPublicationService::class);
    $publicationPreview = $publication->preview($admin, [$transaction->id]);
    $publication->publish($admin, [$transaction->id], $publicationPreview['versions']);
    $this->actingAs($user)->get(route('employee.thr-slips.show', $transaction))->assertOk();
});

/**
 * @return array{0:User,1:Employee}
 */
function createEmployeeThrUser(string $employeeNumber): array
{
    $user = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
        'name' => 'Pegawai '.$employeeNumber,
        'employee_number' => $employeeNumber,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return [$user->fresh(), $employee->fresh()];
}

function createEmployeeThr(
    Employee $employee,
    PayrollPaymentStatus $paymentStatus,
    PayrollStatus $status = PayrollStatus::Final,
    bool $published = false,
    int $periodYear = 2026,
): ThrTransaction {
    $unit = SchoolUnit::factory()->create();
    $publisher = User::factory()->adminPayroll()->create();
    $transaction = ThrTransaction::query()->create([
        'employee_id' => $employee->id,
        'period_year' => $periodYear,
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'position' => 'Guru',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_amount' => '1850000.00',
        'finalized_at' => $status === PayrollStatus::Final ? now()->subDay() : null,
        'finalized_by' => $status === PayrollStatus::Final ? $publisher->id : null,
        'paid_at' => $paymentStatus === PayrollPaymentStatus::Paid ? now() : null,
        'paid_by' => $paymentStatus === PayrollPaymentStatus::Paid ? $publisher->id : null,
        'published_at' => $published ? now() : null,
        'published_by' => $published ? $publisher->id : null,
    ]);

    foreach ([
        ['GAJI_POKOK', 'Gaji Pokok', '1000000.00'],
        ['TUNJANGAN_JABATAN', 'Tunjangan Jabatan', '500000.00'],
        ['TUNJANGAN_MASA_KERJA', 'Tunjangan Masa Kerja', '250000.00'],
        ['TTM', 'TTM', '100000.00'],
    ] as $sortOrder => [$key, $name, $amount]) {
        ThrItem::query()->create([
            'thr_transaction_id' => $transaction->id,
            'component_key' => $key,
            'component_name' => $name,
            'sort_order' => $sortOrder,
            'amount' => $amount,
        ]);
    }

    return $transaction;
}
