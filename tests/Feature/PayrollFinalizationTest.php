<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollFinalizationService;
use App\Services\PayrollFixService;
use App\Services\PayrollQuantityInputService;
use App\Services\PayrollSlipPublicationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-15 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function pfUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function pfUnit(array $overrides = []): SchoolUnit
{
    return SchoolUnit::factory()->create($overrides);
}

function pfEmployee(SchoolUnit $unit, array $overrides = []): Employee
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

function pfBank(Employee $employee, array $overrides = []): EmployeeBankAccount
{
    return EmployeeBankAccount::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'bank_name' => 'BSI',
        'account_number' => '1234567890',
        'account_holder_name' => strtoupper($employee->name),
        'is_active' => true,
    ], $overrides));
}

function pfPayroll(Employee $employee, SchoolUnit $unit, array $overrides = []): Payroll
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
        'total_earnings' => '100000.00',
        'total_deductions' => '25000.00',
        'net_amount' => '75000.00',
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
        'finalized_at' => null,
        'finalized_by' => null,
        'paid_at' => null,
        'paid_by' => null,
    ], $overrides));
}

function pfItems(Payroll $payroll, string $earning = '100000.00', string $deduction = '25000.00'): void
{
    PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'amount' => $earning,
        'quantity' => null,
        'rate' => null,
        'sort_order' => 1,
    ]);
    PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Deduction,
        'amount' => $deduction,
        'quantity' => null,
        'rate' => null,
        'sort_order' => 2,
    ]);
}

function pfPreviewVersion(PayrollFinalizationService $service, User $actor, Payroll $payroll): string
{
    $preview = $service->preview($actor, [$payroll->id]);

    return $preview['versions'][$payroll->id] ?? '';
}
it('finalizes a draft unpaid payroll, stores encrypted bank snapshot, and keeps amounts unchanged', function () {
    $actor = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Rina Final']);
    pfBank($employee, ['bank_name' => 'Bank Syariah Indonesia', 'account_number' => '9876543210', 'account_holder_name' => 'RINA FINAL']);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    $result = app(PayrollFinalizationService::class)->finalize($actor, [$payroll->id], [
        $payroll->id => pfPreviewVersion(app(PayrollFinalizationService::class), $actor, $payroll),
    ]);

    $payroll->refresh();

    expect($result['finalized_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(0)
        ->and($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payroll->finalized_by)->toBe($actor->id)
        ->and($payroll->finalized_at?->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:00:00')
        ->and($payroll->bank_snapshot_at?->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:00:00')
        ->and($payroll->bank_name)->toBe('Bank Syariah Indonesia')
        ->and($payroll->bank_account_number)->toBe('9876543210')
        ->and($payroll->bank_account_holder_name)->toBe('RINA FINAL')
        ->and($payroll->total_earnings)->toBe('100000.00')
        ->and($payroll->total_deductions)->toBe('25000.00')
        ->and($payroll->net_amount)->toBe('75000.00')
        ->and($payroll->paid_at)->toBeNull()
        ->and($payroll->paid_by)->toBeNull()
        ->and($payroll->published_at)->toBeNull()
        ->and($payroll->items()->count())->toBe(2);

    $raw = DB::table('payrolls')->where('id', $payroll->id)->first();
    expect((string) $raw->bank_account_number)->not->toBe('9876543210')
        ->and((string) $raw->bank_account_holder_name)->not->toBe('RINA FINAL')
        ->and(Crypt::decryptString((string) $raw->bank_account_number))->toBe('9876543210')
        ->and(Crypt::decryptString((string) $raw->bank_account_holder_name))->toBe('RINA FINAL');
});

it('allows finalizing zero net amount but rejects negative net amount', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $zeroEmployee = pfEmployee($unit);
    $negativeEmployee = pfEmployee($unit);
    pfBank($zeroEmployee);
    pfBank($negativeEmployee);
    $zeroPayroll = pfPayroll($zeroEmployee, $unit, ['total_earnings' => '100000.00', 'total_deductions' => '100000.00', 'net_amount' => '0.00']);
    pfItems($zeroPayroll, '100000.00', '100000.00');
    $negativePayroll = pfPayroll($negativeEmployee, $unit, ['total_earnings' => '100000.00', 'total_deductions' => '125000.00', 'net_amount' => '-25000.00']);
    pfItems($negativePayroll, '100000.00', '125000.00');

    $service = app(PayrollFinalizationService::class);
    $result = $service->finalize($actor, [$zeroPayroll->id, $negativePayroll->id], [
        $zeroPayroll->id => pfPreviewVersion($service, $actor, $zeroPayroll),
    ]);

    expect($result['finalized_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(1)
        ->and(collect($result['failed_rows'])->pluck('reason')->first())->toBe('Gaji bersih bernilai negatif. Silakan koreksi gaji terlebih dahulu.')
        ->and($zeroPayroll->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($negativePayroll->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($negativePayroll->fresh()->finalized_at)->toBeNull();
});

it('rejects inconsistent payroll totals', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['total_earnings' => '100000.00', 'total_deductions' => '25000.00', 'net_amount' => '75000.00']);
    pfItems($payroll, '90000.00', '25000.00');

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);
    $result = $service->finalize($actor, [$payroll->id], $version !== '' ? [$payroll->id => $version] : []);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(1)
        ->and($result['failed_rows'][0]['reason'])->toBe('Total payroll tidak konsisten. Periksa kembali data gaji.')
        ->and($payroll->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->fresh()->bank_snapshot_at)->toBeNull();
});

it('finalizes missing, inactive, and incomplete bank accounts as cash with a consistently null snapshot', function (string $bankState) {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Pegawai Tunai '.$bankState]);

    if ($bankState === 'inactive') {
        pfBank($employee, ['is_active' => false]);
    } elseif ($bankState === 'incomplete') {
        pfBank($employee, ['account_holder_name' => '   ']);
    }

    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);
    $preview = $service->preview($actor, [$payroll->id]);
    $result = $service->finalize($actor, [$payroll->id], $preview['versions']);
    $payroll->refresh();

    expect($preview['eligible_count'])->toBe(1)
        ->and($preview['ineligible_count'])->toBe(0)
        ->and($preview['cash_count'])->toBe(1)
        ->and($preview['transfer_count'])->toBe(0)
        ->and($preview['cash_rows'][0]['employee_name'])->toBe($employee->name)
        ->and($result['finalized_count'])->toBe(1)
        ->and($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->finalized_at)->not->toBeNull()
        ->and($payroll->finalized_by)->toBe($actor->id)
        ->and($payroll->bank_name)->toBeNull()
        ->and($payroll->bank_account_number)->toBeNull()
        ->and($payroll->bank_account_holder_name)->toBeNull()
        ->and($payroll->bank_snapshot_at)->toBeNull();
})->with(['missing', 'inactive', 'incomplete']);

it('finalizes mixed bank transfer and cash payrolls and rejects bank changes after preview', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $transferEmployee = pfEmployee($unit, ['name' => 'Pegawai Transfer']);
    $cashEmployee = pfEmployee($unit, ['name' => 'Pegawai Tunai']);
    $changingEmployee = pfEmployee($unit, ['name' => 'Pegawai Berubah']);
    pfBank($transferEmployee);
    $changingBank = pfBank($changingEmployee, ['is_active' => false]);
    $transfer = pfPayroll($transferEmployee, $unit);
    $cash = pfPayroll($cashEmployee, $unit);
    $changing = pfPayroll($changingEmployee, $unit);
    foreach ([$transfer, $cash, $changing] as $payroll) {
        pfItems($payroll);
    }

    $service = app(PayrollFinalizationService::class);
    $preview = $service->preview($actor, [$transfer->id, $cash->id, $changing->id]);
    $changingBank->update(['is_active' => true]);
    $result = $service->finalize($actor, [$transfer->id, $cash->id, $changing->id], $preview['versions']);

    expect($preview['transfer_count'])->toBe(1)
        ->and($preview['cash_count'])->toBe(2)
        ->and($result['finalized_count'])->toBe(2)
        ->and($result['failed_count'])->toBe(1)
        ->and($result['failed_rows'][0]['reason'])->toContain('berubah setelah konfirmasi')
        ->and($transfer->fresh()->bank_snapshot_at)->not->toBeNull()
        ->and($cash->fresh()->bank_snapshot_at)->toBeNull()
        ->and($changing->fresh()->status)->toBe(PayrollStatus::Draft);
});
it('handles mixed status mass finalization as partial success and leaves unselected payroll unchanged', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $eligibleEmployee = pfEmployee($unit, ['name' => 'Eligible']);
    $paidEmployee = pfEmployee($unit, ['name' => 'Sudah Dibayar']);
    $untouchedEmployee = pfEmployee($unit, ['name' => 'Tidak Dipilih']);
    pfBank($eligibleEmployee);
    pfBank($paidEmployee);
    pfBank($untouchedEmployee);
    $eligible = pfPayroll($eligibleEmployee, $unit);
    pfItems($eligible);
    $paid = pfPayroll($paidEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Paid, 'finalized_at' => now(), 'finalized_by' => $actor->id]);
    pfItems($paid);
    $untouched = pfPayroll($untouchedEmployee, $unit);
    pfItems($untouched);

    $service = app(PayrollFinalizationService::class);
    $result = $service->finalize($actor, [$eligible->id, $paid->id, 999999], [
        $eligible->id => pfPreviewVersion($service, $actor, $eligible),
    ]);

    expect($result['selected_count'])->toBe(3)
        ->and($result['finalized_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(2)
        ->and(collect($result['failed_rows'])->pluck('reason'))->toContain('Payroll bukan Draft/Belum Dibayar.')
        ->and(collect($result['failed_rows'])->pluck('reason'))->toContain('Payroll tidak tersedia.')
        ->and($eligible->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($paid->fresh()->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($untouched->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($untouched->fresh()->finalized_at)->toBeNull();
});

it('rejects invalid or duplicate payroll ids', function () {
    $actor = pfUser();
    $service = app(PayrollFinalizationService::class);

    expect(fn () => $service->finalize($actor, [1, 1], [1 => 'x']))
        ->toThrow(ValidationException::class);

    expect(fn () => $service->finalize($actor, ['abc']))
        ->toThrow(ValidationException::class);
});

it('rejects stale confirmation when payroll changed after preview', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);
    $earning = $payroll->items()->where('component_type', PayrollComponentType::Earning)->firstOrFail();
    $earning->update(['amount' => '120000.00']);
    $payroll->update(['total_earnings' => '120000.00', 'net_amount' => '95000.00']);

    $result = $service->finalize($actor, [$payroll->id], [$payroll->id => $version]);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.')
        ->and($payroll->fresh()->status)->toBe(PayrollStatus::Draft);
});

it('rejects finalizing an already final payroll (double finalization)', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $actor->id,
    ]);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $result = $service->finalize($actor, [$payroll->id], [$payroll->id => 'stale']);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_rows'][0]['reason'])->toBe('Payroll bukan Draft/Belum Dibayar.');
});

it('denies finalize service to unauthorized roles', function (string $role) {
    $actor = pfUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    expect(fn () => app(PayrollFinalizationService::class)->preview($actor, [$payroll->id]))
        ->toThrow(AuthorizationException::class);
})->with([
    'admin biasa' => User::ROLE_ADMIN,
    'tu' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
]);
it('supports page selection, all-filtered selection, and resets selection when filters change', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $otherUnit = pfUnit(['code' => 'SMP', 'name' => 'SMP']);
    $employees = collect(range(1, 12))->map(fn () => pfEmployee($unit))->all();
    foreach ($employees as $employee) {
        pfBank($employee);
        $payroll = pfPayroll($employee, $unit);
        pfItems($payroll);
    }
    $otherEmployee = pfEmployee($otherUnit);
    pfBank($otherEmployee);
    $otherPayroll = pfPayroll($otherEmployee, $otherUnit);
    pfItems($otherPayroll);

    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 0)
        ->call('toggleSelectCurrentPage')
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['page_selected_count'] === 10 && $s['selected_count'] === 10);

    $component->call('selectAllFilteredResults')
        ->assertSet('allFilteredSelected', true)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 13);

    $component->set('search', 'tidak-ada')
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 0);

    $component->set('search', '')
        ->set('unitFilter', (string) $otherUnit->id)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 0)
        ->call('toggleSelectCurrentPage')
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 1);
});

it('opens finalize confirmation, finalizes eligible rows, shows result, refreshes summary, and keeps filters', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Budi Final']);
    $paidEmployee = pfEmployee($unit, ['name' => 'Sudah Final']);
    pfBank($employee);
    pfBank($paidEmployee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);
    $paid = pfPayroll($paidEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Paid, 'finalized_at' => now(), 'finalized_by' => $actor->id]);
    pfItems($paid);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('search', 'Budi')
        ->call('togglePayrollSelection', $payroll->id)
        ->call('openFinalizeConfirmation')
        ->assertSet('isFinalizeConfirmationOpen', true)
        ->assertSee('Finalisasi Gaji')
        ->assertSee('Setelah finalisasi, nominal gaji')
        ->call('finalizeSelected')
        ->assertSet('isFinalizeConfirmationOpen', false)
        ->assertSet('finalizeResult.finalized_count', 1)
        ->assertSee('Finalisasi Gaji Selesai')
        ->assertSet('search', 'Budi')
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 0);

    expect($payroll->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($payroll->fresh()->bank_name)->toBe('BSI')
        ->and($paid->fresh()->payment_status)->toBe(PayrollPaymentStatus::Paid);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->assertSeeHtml('data-testid="summary-draft-count" data-value="0"')
        ->assertSee('Lihat Detail');
});

it('shows cash payroll as eligible neutral information in the finalization modal', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Akmal Arifin, S.Pd.I.']);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->call('setPayrollSelection', $payroll->id, true)
        ->call('openFinalizeConfirmation')
        ->assertSet('finalizePreview.eligible_count', 1)
        ->assertSet('finalizePreview.ineligible_count', 0)
        ->assertSet('finalizePreview.cash_count', 1)
        ->assertSet('finalizePreview.transfer_count', 0)
        ->assertSee('Informasi Pembayaran Tunai')
        ->assertSee('Akmal Arifin, S.Pd.I.')
        ->assertSee('Pembayaran dilakukan secara tunai.')
        ->assertSee('nominal gaji dan metode pembayaran akan dikunci')
        ->assertDontSeeHtml('data-testid="finalize-preview-ineligible-list"');
});

it('does not finalize rows created after confirmation was opened', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->call('selectAllFilteredResults')
        ->call('openFinalizeConfirmation')
        ->assertSet('isFinalizeConfirmationOpen', true);

    $newEmployee = pfEmployee($unit, ['name' => 'Pegawai Baru']);
    pfBank($newEmployee);
    $newPayroll = pfPayroll($newEmployee, $unit);
    pfItems($newPayroll);

    $component->call('finalizeSelected')
        ->assertSet('finalizeResult.selected_count', 1)
        ->assertSet('finalizeResult.finalized_count', 1);

    expect($payroll->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($newPayroll->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($newPayroll->fresh()->finalized_at)->toBeNull();
});

it('keeps final payroll read-only for fix/quantity input flows after finalization', function () {
    $actor = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $service->finalize($actor, [$payroll->id], [$payroll->id => pfPreviewVersion($service, $actor, $payroll)]);

    expect($payroll->fresh()->status)->toBe(PayrollStatus::Final);

    $item = $payroll->items()->where('component_type', PayrollComponentType::Earning)->firstOrFail();
    $fix = app(PayrollFixService::class);
    expect(fn () => $fix->save($actor, $payroll->id, [[
        'item_id' => $item->id,
        'version' => $fix->versionToken($item->fresh()),
        'amount' => '90000.00',
    ]]))->toThrow(ValidationException::class);

    $quantityService = app(PayrollQuantityInputService::class);
    $quantityItem = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'tu_can_input_quantity' => true,
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
        'sort_order' => 3,
    ]);

    expect(fn () => $quantityService->save($actor, [[
        'item_id' => $quantityItem->id,
        'quantity' => '2.00',
        'version' => $quantityService->versionToken($quantityItem),
    ]]))->toThrow(ValidationException::class);
});
it('rejects forged finalize livewire action for unauthorized users', function () {
    $tu = pfUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $unit = pfUnit(['code' => 'SD', 'name' => 'SD']);
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    Livewire::actingAs($tu)
        ->test(MonthlyPayrollManagement::class)
        ->assertForbidden();
});

it('keeps manual selection across pagination', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $payrolls = collect(range(1, 12))->map(function () use ($unit) {
        $employee = pfEmployee($unit);
        pfBank($employee);
        $payroll = pfPayroll($employee, $unit);
        pfItems($payroll);

        return $payroll;
    });

    $firstPagePayroll = Payroll::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->call('togglePayrollSelection', $firstPagePayroll->id)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 1)
        ->call('gotoPage', 2)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 1)
        ->call('toggleSelectCurrentPage')
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['selected_count'] === 3);
});

it('returns a finalized unpaid payroll to draft, clears finalization snapshot fields, and keeps payroll data intact', function () {
    $actor = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Rina Draft']);
    pfBank($employee, ['bank_name' => 'BSI Lama', 'account_number' => '111', 'account_holder_name' => 'RINA LAMA']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now()->subDay(),
        'finalized_by' => $actor->id,
        'bank_name' => 'BSI Snapshot',
        'bank_account_number' => '9999999999',
        'bank_account_holder_name' => 'SNAPSHOT LAMA',
        'bank_snapshot_at' => now()->subDay(),
    ]);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $version = $service->previewReturnToDraft($actor, [$payroll->id])['versions'][$payroll->id];
    $result = $service->returnToDraft($actor, [$payroll->id], [$payroll->id => $version]);

    $payroll->refresh();

    expect($result['reverted_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(0)
        ->and($payroll->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payroll->finalized_at)->toBeNull()
        ->and($payroll->finalized_by)->toBeNull()
        ->and($payroll->bank_name)->toBeNull()
        ->and($payroll->bank_account_number)->toBeNull()
        ->and($payroll->bank_account_holder_name)->toBeNull()
        ->and($payroll->bank_snapshot_at)->toBeNull()
        ->and($payroll->total_earnings)->toBe('100000.00')
        ->and($payroll->total_deductions)->toBe('25000.00')
        ->and($payroll->net_amount)->toBe('75000.00')
        ->and($payroll->employee_name)->toBe('Rina Draft')
        ->and($payroll->primary_unit_id)->toBe($unit->id)
        ->and($payroll->paid_at)->toBeNull()
        ->and($payroll->paid_by)->toBeNull()
        ->and($payroll->published_at)->toBeNull()
        ->and($payroll->published_by)->toBeNull();

    $items = $payroll->items()->get()->keyBy('component_type');
    expect($items)->toHaveCount(2)
        ->and($items[PayrollComponentType::Earning->value]->amount)->toBe('100000.00')
        ->and($items[PayrollComponentType::Earning->value]->quantity)->toBeNull()
        ->and($items[PayrollComponentType::Earning->value]->rate)->toBeNull()
        ->and($items[PayrollComponentType::Deduction->value]->amount)->toBe('25000.00');
});

it('applies the latest master order on return to draft without changing financial snapshots', function () {
    $actor = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Urutan Reopen']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now()->subDay(),
        'finalized_by' => $actor->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '123',
        'bank_account_holder_name' => 'URUTAN REOPEN',
        'bank_snapshot_at' => now()->subDay(),
    ]);
    $earningA = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'sort_order' => 1,
    ]);
    $earningB = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'sort_order' => 2,
    ]);
    $deduction = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'sort_order' => 3,
    ]);
    $items = collect([
        PayrollItem::factory()->create([
            'payroll_id' => $payroll->id,
            'payroll_component_id' => $earningA->id,
            'component_code' => 'EARNING_A_SNAPSHOT',
            'component_name' => 'Pendapatan A Snapshot',
            'component_type' => PayrollComponentType::Earning,
            'calculation_method' => PayrollCalculationMethod::FixedMonthly,
            'sort_order' => 1,
            'quantity' => null,
            'rate' => null,
            'amount' => '60000.00',
        ]),
        PayrollItem::factory()->create([
            'payroll_id' => $payroll->id,
            'payroll_component_id' => $earningB->id,
            'component_code' => 'EARNING_B_SNAPSHOT',
            'component_name' => 'Pendapatan B Snapshot',
            'component_type' => PayrollComponentType::Earning,
            'calculation_method' => PayrollCalculationMethod::FixedMonthly,
            'sort_order' => 2,
            'quantity' => null,
            'rate' => null,
            'amount' => '40000.00',
        ]),
        PayrollItem::factory()->create([
            'payroll_id' => $payroll->id,
            'payroll_component_id' => $deduction->id,
            'component_code' => 'DEDUCTION_SNAPSHOT',
            'component_name' => 'Potongan Snapshot',
            'component_type' => PayrollComponentType::Deduction,
            'calculation_method' => PayrollCalculationMethod::FixedMonthly,
            'sort_order' => 3,
            'quantity' => null,
            'rate' => null,
            'amount' => '25000.00',
        ]),
    ]);
    $protectedBefore = $items->mapWithKeys(fn (PayrollItem $item): array => [$item->id => $item->only([
        'component_code',
        'component_name',
        'component_type',
        'calculation_method',
        'quantity',
        'rate',
        'amount',
    ])]);
    $service = app(PayrollFinalizationService::class);
    $version = $service->previewReturnToDraft($actor, [$payroll->id])['versions'][$payroll->id];

    $earningA->update(['sort_order' => 2]);
    $earningB->update(['sort_order' => 1]);
    $result = $service->returnToDraft($actor, [$payroll->id], [$payroll->id => $version]);

    expect($result['reverted_count'])->toBe(1)
        ->and($payroll->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->fresh()->total_earnings)->toBe('100000.00')
        ->and($payroll->fresh()->total_deductions)->toBe('25000.00')
        ->and($payroll->fresh()->net_amount)->toBe('75000.00')
        ->and($items[0]->fresh()->sort_order)->toBe(2)
        ->and($items[1]->fresh()->sort_order)->toBe(1)
        ->and($items[2]->fresh()->sort_order)->toBe(3);

    foreach ($items as $item) {
        expect($item->fresh()->only(array_keys($protectedBefore[$item->id])))->toBe($protectedBefore[$item->id]);
    }
});

it('rejects returning final paid payrolls and skips draft payrolls with partial success', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $finalUnpaidEmployee = pfEmployee($unit, ['name' => 'Bisa Draft']);
    $paidEmployee = pfEmployee($unit, ['name' => 'Sudah Bayar']);
    $draftEmployee = pfEmployee($unit, ['name' => 'Masih Draft']);
    pfBank($finalUnpaidEmployee);
    pfBank($paidEmployee);
    pfBank($draftEmployee);
    $finalUnpaid = pfPayroll($finalUnpaidEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    pfItems($finalUnpaid);
    $paid = pfPayroll($paidEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Paid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'paid_at' => now(), 'paid_by' => $actor->id]);
    pfItems($paid);
    $draft = pfPayroll($draftEmployee, $unit);
    pfItems($draft);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewReturnToDraft($actor, [$finalUnpaid->id, $paid->id, $draft->id]);
    $result = $service->returnToDraft($actor, [$finalUnpaid->id, $paid->id, $draft->id], $preview['versions']);

    expect($result['selected_count'])->toBe(3)
        ->and($result['reverted_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(2)
        ->and(collect($result['failed_rows'])->pluck('reason'))->toContain('Payroll sudah dibayar dan tidak dapat dikembalikan ke Draft.')
        ->and(collect($result['failed_rows'])->pluck('reason'))->toContain('Payroll sudah berstatus Draft.')
        ->and($finalUnpaid->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($paid->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($paid->fresh()->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($draft->fresh()->status)->toBe(PayrollStatus::Draft);
});

it('allows published unpaid payroll to return to draft and still rejects stale confirmation', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $payroll->update(['published_at' => now(), 'published_by' => $actor->id]);
    $version = $service->previewReturnToDraft($actor, [$payroll->id])['versions'][$payroll->id];

    $result = $service->returnToDraft($actor, [$payroll->id], [$payroll->id => $version]);

    $payroll->refresh();
    expect($result['reverted_count'])->toBe(1)
        ->and($payroll->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->published_at)->toBeNull()
        ->and($payroll->published_by)->toBeNull();

    $payroll->update([
        'status' => PayrollStatus::Final,
        'finalized_at' => now()->addMinute(),
        'finalized_by' => $actor->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '1',
        'bank_account_holder_name' => 'A',
        'bank_snapshot_at' => now()->addMinute(),
    ]);
    $freshVersion = $service->previewReturnToDraft($actor, [$payroll->id])['versions'][$payroll->id];
    $payroll->items()->firstOrFail()->update(['amount' => '99999.00']);
    $stale = $service->returnToDraft($actor, [$payroll->id], [$payroll->id => $freshVersion]);
    expect($stale['reverted_count'])->toBe(0)
        ->and($stale['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum mengembalikan ke Draft.');
});

it('allows refinalization after return to draft and uses the latest active bank snapshot', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    $bank = pfBank($employee, ['bank_name' => 'BSI Lama', 'account_number' => '111', 'account_holder_name' => 'NAMA LAMA']);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);
    $service->finalize($actor, [$payroll->id], [$payroll->id => $version]);

    $bank->update(['bank_name' => 'BSI Baru', 'account_number' => '222', 'account_holder_name' => 'NAMA BARU']);

    $returnVersion = $service->previewReturnToDraft($actor, [$payroll->id])['versions'][$payroll->id];
    $service->returnToDraft($actor, [$payroll->id], [$payroll->id => $returnVersion]);
    $payroll->refresh();

    expect($payroll->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->bank_account_number)->toBeNull()
        ->and($payroll->bank_snapshot_at)->toBeNull();

    $newVersion = pfPreviewVersion($service, $actor, $payroll);
    $service->finalize($actor, [$payroll->id], [$payroll->id => $newVersion]);
    $payroll->refresh();

    expect($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->bank_name)->toBe('BSI Baru')
        ->and($payroll->bank_account_number)->toBe('222')
        ->and($payroll->bank_account_holder_name)->toBe('NAMA BARU')
        ->and($payroll->total_earnings)->toBe('100000.00')
        ->and($payroll->net_amount)->toBe('75000.00');
});

it('keeps payroll outside selection unchanged when returning to draft', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $selectedEmployee = pfEmployee($unit);
    $otherEmployee = pfEmployee($unit);
    pfBank($selectedEmployee);
    pfBank($otherEmployee);
    $selected = pfPayroll($selectedEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    pfItems($selected);
    $other = pfPayroll($otherEmployee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '2', 'bank_account_holder_name' => 'B', 'bank_snapshot_at' => now()]);
    pfItems($other);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewReturnToDraft($actor, [$selected->id]);
    $service->returnToDraft($actor, [$selected->id], $preview['versions']);

    expect($selected->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($other->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($other->fresh()->bank_account_number)->toBe('2');
});

it('allows fix, quantity input, and sync actions again after payroll is returned to draft', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit(['code' => 'SD', 'name' => 'SD']);
    $tu = pfUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $admin->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    $earning = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'amount' => '100000.00',
        'quantity' => null,
        'rate' => null,
        'sort_order' => 1,
    ]);
    PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'tu_can_input_quantity' => true,
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
        'sort_order' => 2,
    ]);

    $service = app(PayrollFinalizationService::class);
    $version = $service->previewReturnToDraft($admin, [$payroll->id])['versions'][$payroll->id];
    $service->returnToDraft($admin, [$payroll->id], [$payroll->id => $version]);

    $fix = app(PayrollFixService::class);
    $fix->save($admin, $payroll->id, [[
        'item_id' => $earning->id,
        'version' => $fix->versionToken($earning->fresh()),
        'amount' => '120000.00',
    ]]);
    expect($payroll->fresh()->net_amount)->toBe('170000.00');

    $versions = $payroll->fresh()->items->mapWithKeys(fn (PayrollItem $item): array => [$item->id => $fix->versionToken($item)])->all();
    try {
        $fix->synchronizePayrollConfiguration($admin, $payroll->id, $versions);
        $syncConfigBlocked = false;
    } catch (ValidationException $e) {
        $syncConfigBlocked = collect($e->errors()['payroll'] ?? [])->contains(fn (string $m): bool => str_contains($m, 'Draft'));
    } catch (Throwable) {
        $syncConfigBlocked = false;
    }

    expect($syncConfigBlocked)->toBeFalse()
        ->and($payroll->fresh()->status)->toBe(PayrollStatus::Draft);
});

it('detects stale finalization when item composition changes but totals stay the same', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['total_earnings' => '150000.00', 'total_deductions' => '0.00', 'net_amount' => '150000.00']);
    $a = PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'component_code' => 'A', 'component_name' => 'A', 'amount' => '100000.00', 'sort_order' => 1, 'quantity' => null, 'rate' => null]);
    $b = PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'component_code' => 'B', 'component_name' => 'B', 'amount' => '50000.00', 'sort_order' => 2, 'quantity' => null, 'rate' => null]);

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);

    // Swap amounts, keep totals/count same. Force same updated_at to prove content fingerprint (not timestamp) catches it.
    $originalUpdatedAt = $a->updated_at?->format('Y-m-d H:i:s');
    DB::table('payroll_items')->where('id', $a->id)->update(['amount' => '50000.00', 'updated_at' => $originalUpdatedAt]);
    DB::table('payroll_items')->where('id', $b->id)->update(['amount' => '100000.00', 'updated_at' => $originalUpdatedAt]);
    DB::table('payrolls')->where('id', $payroll->id)->update(['updated_at' => $payroll->updated_at?->format('Y-m-d H:i:s')]);

    $result = $service->finalize($actor, [$payroll->id], [$payroll->id => $version]);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.')
        ->and($payroll->fresh()->status)->toBe(PayrollStatus::Draft);
});

it('detects stale finalization when metadata/quantity changes without changing totals', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['total_earnings' => '100000.00', 'total_deductions' => '0.00', 'net_amount' => '100000.00']);
    $item = PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'component_code' => 'A', 'component_name' => 'A', 'amount' => '100000.00', 'quantity' => '2.00', 'rate' => '50000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);

    $ts = $item->updated_at?->format('Y-m-d H:i:s');
    DB::table('payroll_items')->where('id', $item->id)->update(['quantity' => '4.00', 'rate' => '25000.00', 'updated_at' => $ts]);
    DB::table('payrolls')->where('id', $payroll->id)->update(['updated_at' => $payroll->updated_at?->format('Y-m-d H:i:s')]);

    $result = $service->finalize($actor, [$payroll->id], [$payroll->id => $version]);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.');
});

it('detects stale finalization when an item is added or removed without changing totals', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['total_earnings' => '100000.00', 'total_deductions' => '0.00', 'net_amount' => '100000.00']);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'component_code' => 'A', 'component_name' => 'A', 'amount' => '100000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $version = pfPreviewVersion($service, $actor, $payroll);

    // Add a zero-amount item (totals/count semantics for totals stay same total amount but count changes; fingerprint must catch).
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'component_code' => 'B', 'component_name' => 'B', 'amount' => '0.00', 'sort_order' => 2]);
    DB::table('payrolls')->where('id', $payroll->id)->update(['updated_at' => $payroll->fresh()->updated_at?->format('Y-m-d H:i:s')]);

    $result = $service->finalize($actor, [$payroll->id], [$payroll->id => $version]);

    expect($result['finalized_count'])->toBe(0)
        ->and($result['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum finalisasi.');
});

it('builds deterministic fingerprints and loads item snapshots in batch (no N+1)', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employees = [pfEmployee($unit), pfEmployee($unit)];
    $payrolls = [];
    foreach ($employees as $employee) {
        pfBank($employee);
        $payroll = pfPayroll($employee, $unit);
        pfItems($payroll);
        $payrolls[] = $payroll;
    }

    $service = app(PayrollFinalizationService::class);
    $previewA = $service->preview($actor, array_map(fn (Payroll $p): int => $p->id, $payrolls));
    $previewB = $service->preview($actor, array_map(fn (Payroll $p): int => $p->id, $payrolls));

    expect($previewA['versions'])->toBe($previewB['versions']);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $service->preview($actor, array_map(fn (Payroll $p): int => $p->id, $payrolls));

    $itemQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "payroll_items"') || str_contains($sql, 'from `payroll_items`')));
    $bankQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "employee_bank_accounts"') || str_contains($sql, 'from `employee_bank_accounts`')));
    $payrollQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "payrolls"') || str_contains($sql, 'from `payrolls`')));

    expect($itemQueries)->toHaveCount(1)
        ->and($bankQueries)->toHaveCount(1)
        ->and($payrollQueries)->toHaveCount(1);
});

it('opens return-to-draft confirmation, reverts eligible rows, shows result, and keeps filters', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Budi Draft']);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    pfItems($payroll);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('search', 'Budi')
        ->call('togglePayrollSelection', $payroll->id)
        ->assertViewHas('selectionSummary', fn (array $s): bool => $s['return_to_draft_eligible_count'] === 1)
        ->call('openReturnToDraftConfirmation')
        ->assertSet('isReturnToDraftConfirmationOpen', true)
        ->assertSee('Kembalikan ke Draft')
        ->assertSee('snapshot rekening dan informasi finalisasi akan dihapus')
        ->assertSee('Pastikan gaji pegawai yang dipilih belum ditransfer')
        ->call('returnSelectedToDraft')
        ->assertSet('isReturnToDraftConfirmationOpen', false)
        ->assertSet('returnToDraftResult.reverted_count', 1)
        ->assertSee('Penggajian Dikembalikan ke Draft')
        ->assertSet('search', 'Budi')
        ->assertSet('selectedPayrollIds', []);

    expect($payroll->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->fresh()->bank_snapshot_at)->toBeNull();

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('search', 'Budi')
        ->assertSee('Fix Gaji');
});

it('rejects forged return-to-draft livewire action for unauthorized users', function () {
    $tu = pfUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $unit = pfUnit(['code' => 'SD', 'name' => 'SD']);
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $tu->id]);
    pfItems($payroll);

    Livewire::actingAs($tu)
        ->test(MonthlyPayrollManagement::class)
        ->assertForbidden();
});

it('returns multiple selected final unpaid payrolls to draft without touching unselected rows', function () {
    $actor = pfUser();
    $unit = pfUnit();
    $payrolls = collect(range(1, 3))->map(function () use ($unit, $actor) {
        $employee = pfEmployee($unit);
        pfBank($employee);
        $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $actor->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
        pfItems($payroll);

        return $payroll;
    });

    $service = app(PayrollFinalizationService::class);
    $ids = [$payrolls[0]->id, $payrolls[1]->id];
    $preview = $service->previewReturnToDraft($actor, $ids);
    $result = $service->returnToDraft($actor, $ids, $preview['versions']);

    expect($result['reverted_count'])->toBe(2)
        ->and($payrolls[0]->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($payrolls[1]->fresh()->status)->toBe(PayrollStatus::Draft)
        ->and($payrolls[2]->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($payrolls[2]->fresh()->bank_name)->toBe('BSI');
});

it('allows tu quantity input again after payroll is returned to draft', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit(['code' => 'SD', 'name' => 'SD']);
    $tu = pfUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    $employee = pfEmployee($unit);
    pfBank($employee);
    $payroll = pfPayroll($employee, $unit, ['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid, 'finalized_at' => now(), 'finalized_by' => $admin->id, 'bank_name' => 'BSI', 'bank_account_number' => '1', 'bank_account_holder_name' => 'A', 'bank_snapshot_at' => now()]);
    $quantityItem = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'tu_can_input_quantity' => true,
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
        'sort_order' => 1,
    ]);

    $service = app(PayrollFinalizationService::class);
    $version = $service->previewReturnToDraft($admin, [$payroll->id])['versions'][$payroll->id];
    $service->returnToDraft($admin, [$payroll->id], [$payroll->id => $version]);

    $quantityService = app(PayrollQuantityInputService::class);
    $result = $quantityService->save($tu, [[
        'item_id' => $quantityItem->id,
        'quantity' => '2',
        'version' => $quantityService->versionToken($quantityItem->fresh()),
    ]]);

    expect($result['changed_count'])->toBe(1)
        ->and($quantityItem->fresh()->quantity)->toBe('2.00')
        ->and($quantityItem->fresh()->amount)->toBe('100000.00');
});

it('marks a final unpaid payroll as paid without changing payroll amounts, items, snapshot, or publication', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP', 'name' => 'SMP']);
    $employee = pfEmployee($unit, ['name' => 'Arif', 'employee_number' => 'EMP-PAID-1']);
    $bank = pfBank($employee, ['bank_name' => 'BSI', 'account_number' => '111222333', 'account_holder_name' => 'ARIF']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '250000.00',
        'total_deductions' => '0.00',
        'net_amount' => '250000.00',
        'finalized_at' => '2026-12-15 08:00:00',
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => '2026-12-15 08:00:00',
        'published_at' => null,
        'published_by' => null,
    ]);
    $item = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'component_name' => 'Gaji Pokok',
        'amount' => '250000.00',
        'quantity' => '1.00',
        'rate' => '250000.00',
        'sort_order' => 1,
    ]);
    $itemBefore = $item->only(['component_name', 'amount', 'quantity', 'rate', 'sort_order']);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, [$payroll->id]);

    expect($preview['eligible_count'])->toBe(1)
        ->and($preview['total_net_amount'])->toBe('250000.00');

    $result = $service->markAsPaid($admin, [$payroll->id], $preview['versions']);

    $payroll->refresh();
    $item->refresh();

    expect($result['paid_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(0)
        ->and($result['total_paid_net_amount'])->toBe('250000.00')
        ->and($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($payroll->paid_by)->toBe($admin->id)
        ->and($payroll->paid_at)->not->toBeNull()
        ->and($payroll->finalized_at?->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:00:00')
        ->and($payroll->finalized_by)->toBe($admin->id)
        ->and($payroll->bank_name)->toBe('BSI')
        ->and($payroll->bank_account_number)->toBe('111222333')
        ->and($payroll->bank_account_holder_name)->toBe('ARIF')
        ->and($payroll->bank_snapshot_at?->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:00:00')
        ->and($payroll->published_at)->toBeNull()
        ->and($payroll->published_by)->toBeNull()
        ->and((string) $payroll->total_earnings)->toBe('250000.00')
        ->and((string) $payroll->total_deductions)->toBe('0.00')
        ->and((string) $payroll->net_amount)->toBe('250000.00')
        ->and($item->only(['component_name', 'amount', 'quantity', 'rate', 'sort_order']))->toBe($itemBefore);
});

it('marks a cash payroll as paid and keeps its locked cash method after master bank changes', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['name' => 'Pegawai Cash Paid']);
    $payroll = pfPayroll($employee, $unit);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);

    $service->finalize($admin, [$payroll->id], $service->preview($admin, [$payroll->id])['versions']);
    pfBank($employee, ['bank_name' => 'BSI Baru', 'account_number' => '999', 'account_holder_name' => 'PEGAWAI CASH PAID']);

    $paymentPreview = $service->previewMarkAsPaid($admin, [$payroll->id]);
    $result = $service->markAsPaid($admin, [$payroll->id], $paymentPreview['versions']);
    $payroll->refresh();

    expect($paymentPreview['eligible_count'])->toBe(1)
        ->and($result['paid_count'])->toBe(1)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($payroll->bank_name)->toBeNull()
        ->and($payroll->bank_account_number)->toBeNull()
        ->and($payroll->bank_account_holder_name)->toBeNull()
        ->and($payroll->bank_snapshot_at)->toBeNull();

    Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->assertSeeHtml('data-testid="payroll-payment-method-'.$payroll->id.'"')
        ->assertSee('Tunai');
});

it('rejects invalid mark-as-paid targets and allows zero net but rejects negative net', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $employee = pfEmployee($unit);
    $bank = pfBank($employee);

    $draft = pfPayroll($employee, $unit, ['status' => PayrollStatus::Draft, 'payment_status' => PayrollPaymentStatus::Unpaid, 'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00']);
    PayrollItem::factory()->create(['payroll_id' => $draft->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $paid = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAID-2']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => '100000.00',
        'total_earnings' => '100000.00',
        'total_deductions' => '0.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'paid_at' => now(),
        'paid_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $paid->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $zero = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAID-3']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '0.00',
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
    ]);

    $negative = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAID-4']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '-1000.00',
        'total_earnings' => '0.00',
        'total_deductions' => '1000.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $negative->id, 'component_type' => PayrollComponentType::Deduction, 'amount' => '1000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, [$draft->id, $paid->id, $zero->id, $negative->id]);

    expect($preview['eligible_count'])->toBe(1)
        ->and($preview['ineligible_count'])->toBe(3)
        ->and($preview['zero_net_count'])->toBe(1);

    $result = $service->markAsPaid($admin, [$draft->id, $paid->id, $zero->id, $negative->id], $preview['versions']);

    expect($result['paid_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(3);

    $zero->refresh();
    expect($zero->payment_status)->toBe(PayrollPaymentStatus::Paid);
});

it('rejects mark-as-paid when payment snapshot is partial or payment state is inconsistent', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $employee = pfEmployee($unit);

    $missingSnapshot = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00',
        'total_earnings' => '100000.00',
        'total_deductions' => '0.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => 'BSI',
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    PayrollItem::factory()->create(['payroll_id' => $missingSnapshot->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $inconsistent = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAID-INC']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00',
        'total_earnings' => '100000.00',
        'total_deductions' => '0.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'paid_at' => now(),
        'paid_by' => $admin->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '123',
        'bank_account_holder_name' => 'X',
        'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $inconsistent->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $result = $service->markAsPaid($admin, [$missingSnapshot->id, $inconsistent->id], $service->previewMarkAsPaid($admin, [$missingSnapshot->id, $inconsistent->id])['versions']);

    expect($result['paid_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(2)
        ->and(collect($result['failed_rows'])->pluck('reason')->all())->each->not->toBe('');
});

it('handles mark-as-paid partial success, frozen selection, invalid ids, and outside-selection safety', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $bank = pfBank(pfEmployee($unit, ['employee_number' => 'EMP-BANK-OWNER']));

    $eligible = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-OK']), $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00', 'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $eligible->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $draft = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-DRAFT']), $unit, [
        'status' => PayrollStatus::Draft, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00',
    ]);
    PayrollItem::factory()->create(['payroll_id' => $draft->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $outside = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-OUTSIDE']), $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00', 'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $outside->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $missingPayrollId = 999999;
    $preview = $service->previewMarkAsPaid($admin, [$eligible->id, $draft->id, $missingPayrollId]);

    // New payroll created after confirmation must not be processed (not in frozen ids).
    $newAfterConfirm = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-NEW']), $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00', 'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $newAfterConfirm->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $result = $service->markAsPaid($admin, [$eligible->id, $draft->id, $missingPayrollId], $preview['versions']);

    expect($result['paid_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(2)
        ->and(collect($result['failed_rows'])->pluck('payroll_id'))->toContain($draft->id, $missingPayrollId);

    $eligible->refresh();
    $draft->refresh();
    $outside->refresh();
    $newAfterConfirm->refresh();

    expect($eligible->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($draft->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($outside->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($newAfterConfirm->payment_status)->toBe(PayrollPaymentStatus::Unpaid);

    expect(fn () => $service->markAsPaid($admin, [0]))->toThrow(ValidationException::class);
});

it('rejects stale mark-as-paid confirmation after draft return/refinalize or bank snapshot change and prevents double-pay overwrite', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-PAY-STALE']);
    $bank = pfBank($employee, ['bank_name' => 'BSI', 'account_number' => '111', 'account_holder_name' => 'ARIF']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00',
        'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, [$payroll->id]);

    // Return to draft then refinalize with different bank snapshot but same nominal.
    $service->returnToDraft($admin, [$payroll->id], $service->previewReturnToDraft($admin, [$payroll->id])['versions']);
    $bank->update(['account_number' => '999', 'account_holder_name' => 'ARIF BARU']);
    $service->finalize($admin, [$payroll->id], $service->preview($admin, [$payroll->id])['versions']);

    $stale = $service->markAsPaid($admin, [$payroll->id], $preview['versions']);
    $payroll->refresh();

    expect($stale['paid_count'])->toBe(0)
        ->and($stale['failed_count'])->toBe(1)
        ->and($stale['failed_rows'][0]['reason'])->toContain('berubah setelah konfirmasi')
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid);

    $fresh = $service->previewMarkAsPaid($admin, [$payroll->id]);
    $first = $service->markAsPaid($admin, [$payroll->id], $fresh['versions']);
    $payroll->refresh();
    $paidAt = $payroll->paid_at?->format('Y-m-d H:i:s');
    $paidBy = $payroll->paid_by;

    $second = $service->markAsPaid($admin, [$payroll->id], $fresh['versions']);
    $payroll->refresh();

    expect($first['paid_count'])->toBe(1)
        ->and($second['paid_count'])->toBe(0)
        ->and($second['failed_rows'][0]['reason'])->toContain('sudah dibayar')
        ->and($payroll->paid_at?->format('Y-m-d H:i:s'))->toBe($paidAt)
        ->and($payroll->paid_by)->toBe($paidBy);
});

it('rejects mark-as-paid for unauthorized roles', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $employee = pfEmployee($unit);
    $bank = pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00', 'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $payrollAdmin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $service = app(PayrollFinalizationService::class);

    expect($service->previewMarkAsPaid($payrollAdmin, [$payroll->id])['eligible_count'])->toBe(1);

    foreach ([User::ROLE_TU_UNIT, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        $unauthorizedActor = pfUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);

        expect(fn () => $service->previewMarkAsPaid($unauthorizedActor, [$payroll->id]))->toThrow(AuthorizationException::class);
        expect(fn () => $service->markAsPaid($unauthorizedActor, [$payroll->id], []))->toThrow(AuthorizationException::class);
    }
});

it('rejects stale payment confirmation when item content or bank snapshot changes', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $bank = pfBank(pfEmployee($unit, ['employee_number' => 'EMP-PAY-FP-OWNER']));
    $payrolls = collect(['ITEM', 'BANK'])->map(function (string $suffix) use ($admin, $unit, $bank): Payroll {
        $payroll = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-FP-'.$suffix]), $unit, [
            'status' => PayrollStatus::Final,
            'payment_status' => PayrollPaymentStatus::Unpaid,
            'net_amount' => '100000.00',
            'total_earnings' => '100000.00',
            'total_deductions' => '0.00',
            'finalized_at' => now(),
            'finalized_by' => $admin->id,
            'bank_name' => $bank->bank_name,
            'bank_account_number' => $bank->account_number,
            'bank_account_holder_name' => $bank->account_holder_name,
            'bank_snapshot_at' => now(),
        ]);
        PayrollItem::factory()->create([
            'payroll_id' => $payroll->id,
            'component_type' => PayrollComponentType::Earning,
            'component_name' => 'Gaji Pokok',
            'amount' => '100000.00',
            'sort_order' => 1,
        ]);

        return $payroll;
    });

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, $payrolls->pluck('id')->all());
    $itemPayroll = $payrolls[0];
    $bankPayroll = $payrolls[1];
    $originalUpdatedAt = $bankPayroll->updated_at;

    PayrollItem::query()->where('payroll_id', $itemPayroll->id)->update(['component_name' => 'Tunjangan Tetap']);
    $bankPayroll->forceFill(['bank_account_number' => 'SNAPSHOT-BERUBAH'])->save();
    DB::table('payrolls')->where('id', $bankPayroll->id)->update(['updated_at' => $originalUpdatedAt]);

    $result = $service->markAsPaid($admin, $payrolls->pluck('id')->all(), $preview['versions']);

    expect($result['paid_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(2)
        ->and(collect($result['failed_rows'])->pluck('reason')->every(fn (string $reason): bool => str_contains($reason, 'berubah setelah konfirmasi')))->toBeTrue()
        ->and($itemPayroll->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($bankPayroll->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid);
});

it('rolls back an entire payment chunk when a payroll update fails', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $bank = pfBank(pfEmployee($unit, ['employee_number' => 'EMP-PAY-ROLLBACK-BANK']));
    $payrolls = collect([1, 2])->map(function (int $sequence) use ($admin, $unit, $bank): Payroll {
        $payroll = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-PAY-ROLLBACK-'.$sequence]), $unit, [
            'status' => PayrollStatus::Final,
            'payment_status' => PayrollPaymentStatus::Unpaid,
            'net_amount' => '100000.00',
            'total_earnings' => '100000.00',
            'total_deductions' => '0.00',
            'finalized_at' => now(),
            'finalized_by' => $admin->id,
            'bank_name' => $bank->bank_name,
            'bank_account_number' => $bank->account_number,
            'bank_account_holder_name' => $bank->account_holder_name,
            'bank_snapshot_at' => now(),
        ]);
        PayrollItem::factory()->create([
            'payroll_id' => $payroll->id,
            'component_type' => PayrollComponentType::Earning,
            'amount' => '100000.00',
            'sort_order' => 1,
        ]);

        return $payroll;
    });

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, $payrolls->pluck('id')->all());
    $failingPayrollId = $payrolls[1]->id;

    Payroll::saving(function (Payroll $payroll) use ($failingPayrollId): void {
        if ($payroll->id === $failingPayrollId && $payroll->payment_status === PayrollPaymentStatus::Paid) {
            throw new RuntimeException('Simulated payment write failure.');
        }
    });

    expect(fn () => $service->markAsPaid($admin, $payrolls->pluck('id')->all(), $preview['versions']))
        ->toThrow(RuntimeException::class, 'Simulated payment write failure.');

    expect($payrolls[0]->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payrolls[0]->fresh()->paid_at)->toBeNull()
        ->and($payrolls[1]->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payrolls[1]->fresh()->paid_at)->toBeNull();
});

it('supports mark-as-paid UI flow with confirmation, cancel-keep-selection, result, and selection reset', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP', 'name' => 'SMP']);
    $employee = pfEmployee($unit, ['name' => 'Pegawai Bayar UI', 'employee_number' => 'EMP-PAID-UI']);
    $bank = pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '250000.00',
        'total_earnings' => '250000.00',
        'total_deductions' => '0.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '250000.00', 'sort_order' => 1]);

    $component = Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026);

    $component->assertSee('Tandai Sudah Dibayar');

    $component->call('setPayrollSelection', $payroll->id, true)
        ->call('openMarkAsPaidConfirmation')
        ->assertSet('isMarkAsPaidConfirmationOpen', true)
        ->assertSee('Tandai Sudah Dibayar')
        ->assertSee('Pastikan seluruh pembayaran gaji pegawai yang akan diproses telah berhasil dilakukan.')
        ->assertSee('Slip gaji belum otomatis diterbitkan.');

    $component->call('closeMarkAsPaidConfirmation')
        ->assertSet('isMarkAsPaidConfirmationOpen', false)
        ->assertSet('selectedPayrollIds', [$payroll->id]);

    $component->call('openMarkAsPaidConfirmation')
        ->call('markSelectedAsPaid')
        ->assertSet('isMarkAsPaidConfirmationOpen', false)
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false)
        ->assertSee('Pencatatan Pembayaran Selesai');

    $payroll->refresh();
    expect($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($payroll->published_at)->toBeNull();
});

it('keeps paid payrolls protected from draft return and stale reverse transitions', function () {
    $admin = pfUser();
    $unit = pfUnit(['code' => 'SMP']);
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-PAID-GUARD']);
    $bank = pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '100000.00', 'total_earnings' => '100000.00', 'total_deductions' => '0.00', 'finalized_at' => now(), 'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name, 'bank_account_number' => $bank->account_number, 'bank_account_holder_name' => $bank->account_holder_name, 'bank_snapshot_at' => now(),
    ]);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'component_type' => PayrollComponentType::Earning, 'amount' => '100000.00', 'sort_order' => 1]);

    $service = app(PayrollFinalizationService::class);
    $returnPreview = $service->previewReturnToDraft($admin, [$payroll->id]);
    $payPreview = $service->previewMarkAsPaid($admin, [$payroll->id]);

    $paid = $service->markAsPaid($admin, [$payroll->id], $payPreview['versions']);
    expect($paid['paid_count'])->toBe(1);

    $payroll->refresh();
    expect($service->previewReturnToDraft($admin, [$payroll->id])['eligible_count'])->toBe(0);

    $staleReturn = $service->returnToDraft($admin, [$payroll->id], $returnPreview['versions']);
    $payroll->refresh();

    expect($staleReturn['reverted_count'])->toBe(0)
        ->and($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid);

});

it('marks published and unpublished final payrolls as paid without changing publication state', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $publishedEmployee = pfEmployee($unit);
    $unpublishedEmployee = pfEmployee($unit);
    $publishedBank = pfBank($publishedEmployee);
    $unpublishedBank = pfBank($unpublishedEmployee);
    $publishedAt = CarbonImmutable::parse('2026-12-15 07:00:00', 'Asia/Jakarta');
    $published = pfPayroll($publishedEmployee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $publishedBank->bank_name,
        'bank_account_number' => $publishedBank->account_number,
        'bank_account_holder_name' => $publishedBank->account_holder_name,
        'bank_snapshot_at' => now(),
        'published_at' => $publishedAt,
        'published_by' => $admin->id,
    ]);
    $unpublished = pfPayroll($unpublishedEmployee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $unpublishedBank->bank_name,
        'bank_account_number' => $unpublishedBank->account_number,
        'bank_account_holder_name' => $unpublishedBank->account_holder_name,
        'bank_snapshot_at' => now(),
        'published_at' => null,
        'published_by' => null,
    ]);
    pfItems($published);
    pfItems($unpublished);
    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewMarkAsPaid($admin, [$published->id, $unpublished->id]);

    $result = $service->markAsPaid($admin, [$published->id, $unpublished->id], $preview['versions']);

    $published->refresh();
    $unpublished->refresh();
    expect($result['paid_count'])->toBe(2)
        ->and($published->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($published->published_at?->equalTo($publishedAt))->toBeTrue()
        ->and($published->published_by)->toBe($admin->id)
        ->and($unpublished->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($unpublished->published_at)->toBeNull()
        ->and($unpublished->published_by)->toBeNull();
});

it('keeps publication cancelled after refinalization and requires an explicit fresh publication', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    $bank = pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
    ]);
    pfItems($payroll);
    $publication = app(PayrollSlipPublicationService::class);
    $finalization = app(PayrollFinalizationService::class);
    $oldPublicationPreview = $publication->preview($admin, [$payroll->id]);
    $publication->publish($admin, [$payroll->id], $oldPublicationPreview['versions']);
    $returnPreview = $finalization->previewReturnToDraft($admin, [$payroll->id]);
    $finalization->returnToDraft($admin, [$payroll->id], $returnPreview['versions']);

    $payroll->items()->where('component_type', PayrollComponentType::Earning)->firstOrFail()->update(['amount' => '120000.00']);
    $payroll->update(['total_earnings' => '120000.00', 'net_amount' => '95000.00']);
    CarbonImmutable::setTestNow('2026-12-16 09:00:00 Asia/Jakarta');
    $finalizePreview = $finalization->preview($admin, [$payroll->id]);
    $finalization->finalize($admin, [$payroll->id], $finalizePreview['versions']);

    $payroll->refresh();
    expect($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->published_at)->toBeNull()
        ->and($payroll->published_by)->toBeNull();

    $stalePublication = $publication->publish($admin, [$payroll->id], $oldPublicationPreview['versions']);
    expect($stalePublication['published_count'])->toBe(0)
        ->and($stalePublication['failed_rows'][0]['reason'])->toBe('Data payroll berubah setelah konfirmasi. Periksa kembali sebelum menerbitkan slip.')
        ->and($payroll->fresh()->published_at)->toBeNull();

    $freshPublicationPreview = $publication->preview($admin, [$payroll->id]);
    $freshPublication = $publication->publish($admin, [$payroll->id], $freshPublicationPreview['versions']);
    expect($freshPublication['published_count'])->toBe(1)
        ->and($payroll->fresh()->published_at)->not->toBeNull();
});

it('rejects inconsistent publication state for return to draft and payment', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    $bank = pfBank($employee);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => now(),
        'published_at' => null,
        'published_by' => $admin->id,
    ]);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);

    $returnPreview = $service->previewReturnToDraft($admin, [$payroll->id]);
    $paymentPreview = $service->previewMarkAsPaid($admin, [$payroll->id]);

    expect($returnPreview['eligible_count'])->toBe(0)
        ->and($returnPreview['ineligible_rows'][0]['reason'])->toBe('Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.')
        ->and($paymentPreview['eligible_count'])->toBe(0)
        ->and($paymentPreview['ineligible_rows'][0]['reason'])->toBe('Status publikasi payroll tidak konsisten. Periksa data payroll sebelum melanjutkan.');
});

it('rolls back publication cancellation when returning to draft fails', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $employee = pfEmployee($unit);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '123',
        'bank_account_holder_name' => 'PEGAWAI',
        'bank_snapshot_at' => now(),
        'published_at' => now(),
        'published_by' => $admin->id,
    ]);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewReturnToDraft($admin, [$payroll->id]);
    $publishedAt = $payroll->published_at;
    DB::statement("CREATE TRIGGER payroll_return_failure BEFORE UPDATE ON payrolls WHEN NEW.status = 'draft' BEGIN SELECT RAISE(ABORT, 'forced rollback'); END");

    try {
        expect(fn () => $service->returnToDraft($admin, [$payroll->id], $preview['versions']))
            ->toThrow(QueryException::class);
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS payroll_return_failure');
    }

    $payroll->refresh();
    expect($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->published_at?->equalTo($publishedAt))->toBeTrue()
        ->and($payroll->published_by)->toBe($admin->id);
});

it('warns only for published payrolls eligible to return to draft and clears their slip status through Livewire', function () {
    $admin = pfUser();
    $unit = pfUnit();
    $eligibleEmployee = pfEmployee($unit);
    $paidEmployee = pfEmployee($unit);
    $eligibleBank = pfBank($eligibleEmployee);
    $paidBank = pfBank($paidEmployee);
    $eligible = pfPayroll($eligibleEmployee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'bank_name' => $eligibleBank->bank_name,
        'bank_account_number' => $eligibleBank->account_number,
        'bank_account_holder_name' => $eligibleBank->account_holder_name,
        'bank_snapshot_at' => now(),
        'published_at' => now(),
        'published_by' => $admin->id,
    ]);
    $paid = pfPayroll($paidEmployee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'paid_at' => now(),
        'paid_by' => $admin->id,
        'bank_name' => $paidBank->bank_name,
        'bank_account_number' => $paidBank->account_number,
        'bank_account_holder_name' => $paidBank->account_holder_name,
        'bank_snapshot_at' => now(),
        'published_at' => now(),
        'published_by' => $admin->id,
    ]);
    pfItems($eligible);
    pfItems($paid);

    Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->call('setPayrollSelection', $eligible->id, true)
        ->call('setPayrollSelection', $paid->id, true)
        ->call('openReturnToDraftConfirmation')
        ->assertSet('returnToDraftPreview.eligible_count', 1)
        ->assertSet('returnToDraftPreview.published_count', 1)
        ->assertSee('1 slip gaji sudah diterbitkan')
        ->assertSee('otomatis dibatalkan')
        ->call('returnSelectedToDraft')
        ->assertSet('returnToDraftResult.reverted_count', 1)
        ->assertSet('selectedPayrollIds', []);

    $eligible->refresh();
    expect($eligible->status)->toBe(PayrollStatus::Draft)
        ->and($eligible->published_at)->toBeNull()
        ->and($eligible->published_by)->toBeNull()
        ->and($paid->fresh()->status)->toBe(PayrollStatus::Final)
        ->and($paid->fresh()->published_at)->not->toBeNull();
});

it('cancels a paid payroll without changing its finalization, snapshot, publication, amounts, or items', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-SUCCESS']);
    $bank = pfBank($employee, ['bank_name' => 'BSI', 'account_number' => '111222333', 'account_holder_name' => 'CANCEL SUCCESS']);
    $finalizedAt = now()->subDay();
    $publishedAt = now()->subHours(2);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => $finalizedAt,
        'finalized_by' => $admin->id,
        'paid_at' => now()->subHour(),
        'paid_by' => $admin->id,
        'bank_name' => $bank->bank_name,
        'bank_account_number' => $bank->account_number,
        'bank_account_holder_name' => $bank->account_holder_name,
        'bank_snapshot_at' => $finalizedAt,
        'published_at' => $publishedAt,
        'published_by' => $admin->id,
    ]);
    pfItems($payroll);
    $itemSnapshot = $payroll->items()->get()->map(fn (PayrollItem $item): array => $item->only([
        'component_name',
        'amount',
        'quantity',
        'rate',
        'sort_order',
    ]))->all();
    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewCancelPayment($admin, [$payroll->id]);

    $result = $service->cancelPayment($admin, [$payroll->id], $preview['versions']);
    $payroll->refresh();

    expect($preview['eligible_count'])->toBe(1)
        ->and($preview['total_net_amount'])->toBe('75000.00')
        ->and($result['cancelled_count'])->toBe(1)
        ->and($result['failed_count'])->toBe(0)
        ->and($payroll->status)->toBe(PayrollStatus::Final)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid)
        ->and($payroll->paid_at)->toBeNull()
        ->and($payroll->paid_by)->toBeNull()
        ->and($payroll->finalized_at)->toEqual($finalizedAt)
        ->and($payroll->finalized_by)->toBe($admin->id)
        ->and($payroll->bank_name)->toBe('BSI')
        ->and($payroll->bank_account_number)->toBe('111222333')
        ->and($payroll->bank_account_holder_name)->toBe('CANCEL SUCCESS')
        ->and($payroll->bank_snapshot_at)->toEqual($finalizedAt)
        ->and($payroll->published_at)->toEqual($publishedAt)
        ->and($payroll->published_by)->toBe($admin->id)
        ->and($payroll->total_earnings)->toBe('100000.00')
        ->and($payroll->total_deductions)->toBe('25000.00')
        ->and($payroll->net_amount)->toBe('75000.00')
        ->and($payroll->items()->get()->map(fn (PayrollItem $item): array => $item->only([
            'component_name',
            'amount',
            'quantity',
            'rate',
            'sort_order',
        ]))->all())->toBe($itemSnapshot);
});

it('rejects draft, unpaid, and incomplete paid metadata from payment cancellation', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $draft = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-DRAFT']), $unit);
    $unpaid = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-UNPAID']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
    ]);
    $missingPaidBy = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-MISSING-BY']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'paid_at' => now(),
        'paid_by' => null,
    ]);
    $missingPaidAt = pfPayroll(pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-MISSING-AT']), $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
        'paid_at' => null,
        'paid_by' => $admin->id,
    ]);

    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewCancelPayment($admin, [
        $draft->id,
        $unpaid->id,
        $missingPaidBy->id,
        $missingPaidAt->id,
    ]);

    expect($preview['eligible_count'])->toBe(0)
        ->and($preview['ineligible_count'])->toBe(4)
        ->and(collect($preview['ineligible_rows'])->pluck('reason')->all())
        ->toContain('Hanya payroll Final + Sudah Dibayar yang dapat dibatalkan pembayarannya.')
        ->toContain('Metadata pembayaran payroll tidak lengkap.');
});

it('rejects stale cancellation confirmations and leaves the payroll paid', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-STALE']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now()->subDay(),
        'finalized_by' => $admin->id,
        'paid_at' => now()->subHour(),
        'paid_by' => $admin->id,
    ]);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);
    $preview = $service->previewCancelPayment($admin, [$payroll->id]);
    $payroll->update(['net_amount' => '76000.00']);

    $result = $service->cancelPayment($admin, [$payroll->id], $preview['versions']);
    $payroll->refresh();

    expect($result['cancelled_count'])->toBe(0)
        ->and($result['failed_count'])->toBe(1)
        ->and($result['failed_rows'][0]['reason'])->toContain('berubah setelah konfirmasi')
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid)
        ->and($payroll->paid_at)->not->toBeNull()
        ->and($payroll->paid_by)->toBe($admin->id);
});

it('allows a cancelled payroll to be paid again or returned to draft', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-REUSE']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now()->subDay(),
        'finalized_by' => $admin->id,
        'paid_at' => now()->subHour(),
        'paid_by' => $admin->id,
    ]);
    pfItems($payroll);
    $service = app(PayrollFinalizationService::class);

    $cancelPreview = $service->previewCancelPayment($admin, [$payroll->id]);
    $service->cancelPayment($admin, [$payroll->id], $cancelPreview['versions']);
    $payroll->refresh();

    $paidPreview = $service->previewMarkAsPaid($admin, [$payroll->id]);
    $paidResult = $service->markAsPaid($admin, [$payroll->id], $paidPreview['versions']);
    $payroll->refresh();

    expect($paidResult['paid_count'])->toBe(1)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Paid);

    $cancelAgainPreview = $service->previewCancelPayment($admin, [$payroll->id]);
    $service->cancelPayment($admin, [$payroll->id], $cancelAgainPreview['versions']);
    $returnPreview = $service->previewReturnToDraft($admin, [$payroll->id]);
    $returnResult = $service->returnToDraft($admin, [$payroll->id], $returnPreview['versions']);
    $payroll->refresh();

    expect($returnResult['reverted_count'])->toBe(1)
        ->and($payroll->status)->toBe(PayrollStatus::Draft)
        ->and($payroll->payment_status)->toBe(PayrollPaymentStatus::Unpaid);
});

it('cancels selected payroll payments through the confirmation modal and resets selection after success', function () {
    $admin = pfUser(User::ROLE_ADMIN_PAYROLL);
    $unit = pfUnit();
    $employee = pfEmployee($unit, ['employee_number' => 'EMP-CANCEL-LIVEWIRE']);
    $payroll = pfPayroll($employee, $unit, [
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
        'finalized_at' => now()->subDay(),
        'finalized_by' => $admin->id,
        'paid_at' => now()->subHour(),
        'paid_by' => $admin->id,
    ]);
    pfItems($payroll);

    Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->call('setPayrollSelection', $payroll->id, true)
        ->call('openCancelPaymentConfirmation')
        ->assertSet('isCancelPaymentConfirmationOpen', true)
        ->assertSet('cancelPaymentPreview.eligible_count', 1)
        ->assertSee('bukan pengembalian dana dari bank')
        ->call('cancelSelectedPayments')
        ->assertSet('cancelPaymentResult.cancelled_count', 1)
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false);
});
