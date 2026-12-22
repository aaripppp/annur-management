<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\PayrollFix;
use App\Livewire\PayrollQuantityInput;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Services\PayrollGenerationService;
use App\Services\PayrollQuantityInputService;
use App\Services\PayrollSynchronizationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-14 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payroll07User(string $role, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payroll07Unit(string $code, string $name): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'name' => $name]);
}

function payroll07Payroll(SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
    ], $overrides));
}

function payroll07Item(Payroll $payroll, string $name, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'component_code' => strtoupper(str_replace(' ', '-', $name)).'-'.$payroll->id,
        'component_name' => $name,
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'tu_can_input_quantity' => true,
        'quantity' => '0.00',
        'rate' => '100.00',
        'amount' => '0.00',
    ], $overrides));
}

function payroll07Tu(SchoolLevel $level = SchoolLevel::SD): User
{
    return payroll07User(User::ROLE_TU_UNIT, ['school_level' => $level]);
}

function payroll07Snapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

it('authorizes payroll administrators and scoped TU while denying unrelated roles', function () {
    payroll07Unit('SD', 'SD');

    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_PAYROLL] as $role) {
        $this->actingAs(payroll07User($role))
            ->get(route('payroll-quantity-input.index'))
            ->assertOk()
            ->assertSee('Input Data Payroll')
            ->assertSee('href="'.route('payroll-quantity-input.index').'"', false);
    }

    $this->actingAs(payroll07Tu())
        ->get(route('payroll-quantity-input.index'))
        ->assertOk()
        ->assertSee('Input Data Payroll')
        ->assertSee('href="'.route('payroll-quantity-input.index').'"', false);

    foreach ([User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN] as $role) {
        $this->actingAs(payroll07User($role))
            ->get(route('payroll-quantity-input.index'))
            ->assertForbidden();
    }

    expect(fn () => app(PayrollQuantityInputService::class)->accessibleUnitId(payroll07User(User::ROLE_EMPLOYEE)))
        ->toThrow(AuthorizationException::class);
});

it('scopes TU to its payroll unit while administrators can filter all units', function () {
    $sd = payroll07Unit('SD', 'Unit SD');
    $smp = payroll07Unit('SMP', 'Unit SMP');
    $sdPayroll = payroll07Payroll($sd, ['employee_name' => 'Pegawai SD']);
    $smpPayroll = payroll07Payroll($smp, ['employee_name' => 'Pegawai SMP']);
    payroll07Item($sdPayroll, 'Ekskul');
    payroll07Item($smpPayroll, 'Ekskul');

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSee('Pegawai SD')
        ->assertDontSee('Pegawai SMP')
        ->assertDontSeeHtml('data-testid="payroll-quantity-unit"');

    Livewire::actingAs(payroll07User(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollQuantityInput::class)
        ->assertSee('Pegawai SD')
        ->assertSee('Pegawai SMP')
        ->assertSeeHtml('data-testid="payroll-quantity-unit"')
        ->set('unitFilter', (string) $smp->id)
        ->assertDontSee('Pegawai SD')
        ->assertSee('Pegawai SMP');
});

it('renders dynamic snapshot columns and keeps financial data out of TU HTML and snapshot', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit, [
        'employee_name' => 'Pegawai Aman',
        'total_earnings' => '8765432.19',
        'total_deductions' => '7654321.98',
        'net_amount' => '1111110.21',
        'bank_name' => 'BANK-RAHASIA',
        'bank_account_number' => '9988776655',
        'bank_account_holder_name' => 'PEMILIK RAHASIA',
    ]);
    payroll07Item($payroll, 'Ekskul Dinamis', [
        'rate' => '123456.78',
        'amount' => '246913.56',
        'quantity' => '2.00',
    ]);
    payroll07Item($payroll, 'Komponen Tidak Diizinkan', [
        'tu_can_input_quantity' => false,
        'rate' => '333333.33',
        'amount' => '444444.44',
    ]);

    $test = Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSee('Ekskul Dinamis')
        ->assertDontSee('Komponen Tidak Diizinkan');
    $html = $test->html();
    $snapshot = payroll07Snapshot($html);

    foreach (['123456.78', '246913.56', '333333.33', '444444.44', '8765432.19', '7654321.98', '1111110.21', 'BANK-RAHASIA', '9988776655', 'PEMILIK RAHASIA'] as $sensitiveValue) {
        expect($html)->not->toContain($sensitiveValue)
            ->and($snapshot)->not->toContain($sensitiveValue);
    }
});

it('saves changed quantities with half-up amounts and recalculates headers without changing rates or other items', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit);
    $earning = payroll07Item($payroll, 'Ekskul', [
        'quantity' => '1.00',
        'rate' => '100.25',
        'amount' => '100.25',
    ]);
    $deduction = payroll07Item($payroll, 'Potongan Manual', [
        'component_type' => PayrollComponentType::Deduction,
        'quantity' => '2.00',
        'rate' => '50.50',
        'amount' => '101.00',
    ]);
    $unchanged = payroll07Item($payroll, 'Tetap Aman', [
        'tu_can_input_quantity' => false,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'quantity' => null,
        'rate' => null,
        'amount' => '1000.00',
    ]);

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->set('quantityInputs.'.$earning->id, '3.33')
        ->set('quantityInputs.'.$deduction->id, '1.25')
        ->call('save')
        ->assertHasNoErrors();

    expect($earning->fresh()->quantity)->toBe('3.33')
        ->and($earning->fresh()->rate)->toBe('100.25')
        ->and($earning->fresh()->amount)->toBe('333.83')
        ->and($deduction->fresh()->quantity)->toBe('1.25')
        ->and($deduction->fresh()->rate)->toBe('50.50')
        ->and($deduction->fresh()->amount)->toBe('63.13')
        ->and($unchanged->fresh()->amount)->toBe('1000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('1333.83')
        ->and($payroll->fresh()->total_deductions)->toBe('63.13')
        ->and($payroll->fresh()->net_amount)->toBe('1270.70');
});

it('saves permitted manual monthly amounts and exposes them immediately in Fix Gaji', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit, [
        'total_earnings' => '100000.00',
        'total_deductions' => '25000.00',
        'net_amount' => '75000.00',
    ]);
    $bonus = payroll07Item($payroll, 'Bonus', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '100000.00',
    ]);
    $deduction = payroll07Item($payroll, 'Potongan Khusus', [
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '25000.00',
    ]);

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSet('amountInputs.'.$bonus->id, '100000.00')
        ->assertSet('amountInputs.'.$deduction->id, '25000.00')
        ->assertSeeHtml('data-testid="payroll-manual-amount-item-'.$bonus->id.'"')
        ->set('amountInputs.'.$bonus->id, '500000')
        ->set('amountInputs.'.$deduction->id, '50000')
        ->call('save')
        ->assertHasNoErrors();

    expect($bonus->fresh()->amount)->toBe('500000.00')
        ->and($bonus->fresh()->quantity)->toBeNull()
        ->and($bonus->fresh()->rate)->toBeNull()
        ->and($deduction->fresh()->amount)->toBe('50000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('500000.00')
        ->and($payroll->fresh()->total_deductions)->toBe('50000.00')
        ->and($payroll->fresh()->net_amount)->toBe('450000.00');

    Livewire::actingAs(payroll07User(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSet('amountInputs.'.$bonus->id, '500000.00')
        ->assertSet('amountInputs.'.$deduction->id, '50000.00');
});

it('allows zero manual amount and rejects negative manual amount', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $item = payroll07Item(payroll07Payroll($unit), 'Bonus', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '100.00',
    ]);
    $service = app(PayrollQuantityInputService::class);

    $result = $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'amount' => '0',
        'version' => $service->versionToken($item),
    ]]);

    expect($result)->toBe(['changed_count' => 1])
        ->and($item->fresh()->amount)->toBe('0.00');

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'amount' => '-1',
        'version' => $service->versionToken($item->fresh()),
    ]]))->toThrow(ValidationException::class)
        ->and($item->fresh()->amount)->toBe('0.00');
});

it('rejects manual amount access without permission and all fixed monthly payloads', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit);
    $forbiddenManual = payroll07Item($payroll, 'Bonus Rahasia', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'tu_can_input_quantity' => false,
        'quantity' => null,
        'rate' => null,
        'amount' => '100.00',
    ]);
    $fixed = payroll07Item($payroll, 'Gaji Tetap', [
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'quantity' => null,
        'rate' => null,
        'amount' => '1000.00',
    ]);
    $service = app(PayrollQuantityInputService::class);

    foreach ([$forbiddenManual, $fixed] as $item) {
        expect(fn () => $service->save(payroll07Tu(), [[
            'item_id' => $item->id,
            'amount' => '999999.00',
            'version' => $service->versionToken($item),
        ]]))->toThrow(ValidationException::class);
    }

    expect($forbiddenManual->fresh()->amount)->toBe('100.00')
        ->and($fixed->fresh()->amount)->toBe('1000.00');
});

it('detects stale manual amounts without overwriting newer data', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $item = payroll07Item(payroll07Payroll($unit), 'Bonus', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '100.00',
    ]);
    $service = app(PayrollQuantityInputService::class);
    $staleVersion = $service->versionToken($item);
    $item->update(['amount' => '200.00']);

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'amount' => '500000.00',
        'version' => $staleVersion,
    ]]))->toThrow(ValidationException::class, 'telah berubah')
        ->and($item->fresh()->amount)->toBe('200.00');
});

it('detects unsaved manual amounts and aligns rate, non-rate, and manual columns independently', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit);
    $manual = payroll07Item($payroll, 'Bonus', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '100.00',
    ]);
    $rates = ['0.00', '110000.00', '60000.00'];
    $items = collect(['INSENTIF_PRAMUKA', 'INSENTIF_EKSKUL', 'INSENTIF_BIMBEL_PROYEK'])
        ->map(fn (string $code, int $index): PayrollItem => payroll07Item($payroll, $code, [
            'component_code' => $code,
            'rate' => $rates[$index],
        ]));
    $withoutRate = payroll07Item($payroll, 'Transport 02', [
        'component_code' => 'TRANSPORT_02',
        'rate' => '50000.00',
    ]);

    $component = Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSet('hasUnsavedQuantityChanges', false)
        ->set('amountInputs.'.$manual->id, '500000')
        ->assertSet('hasUnsavedQuantityChanges', true)
        ->call('openAttendanceSyncConfirmation')
        ->assertSet('bulkSyncConfirmation', '');

    foreach ($items as $item) {
        $component
            ->assertSeeHtml('data-testid="payroll-quantity-layout-'.$item->id.'"')
            ->assertSeeHtml('data-testid="payroll-quantity-rate-slot-'.$item->id.'"');
    }

    $component
        ->assertSeeHtml('data-testid="payroll-quantity-single-layout-'.$withoutRate->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-quantity-rate-slot-'.$withoutRate->id.'"')
        ->assertSeeHtml('data-testid="payroll-manual-amount-item-'.$manual->id.'"');

    expect(substr_count($component->html(), 'grid-cols-[7rem_7rem]'))->toBeGreaterThanOrEqual(3)
        ->and(substr_count($component->html(), 'h-11 w-28'))->toBeGreaterThanOrEqual(4);
});

it('displays quantities without unnecessary trailing zeroes before and after saving', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $editablePayroll = payroll07Payroll($unit, ['employee_name' => 'Pegawai Editable']);
    $editableItem = payroll07Item($editablePayroll, 'Ekskul', ['quantity' => '12.00']);
    $zeroItem = payroll07Item($editablePayroll, 'Pramuka', ['quantity' => '0.00']);
    $wholeItem = payroll07Item($editablePayroll, 'TM Pengganti', ['quantity' => '1.00']);
    $readOnlyPayroll = payroll07Payroll($unit, [
        'employee_name' => 'Pegawai Read Only',
        'status' => PayrollStatus::Final,
    ]);
    payroll07Item($readOnlyPayroll, 'Ekskul', [
        'payroll_component_id' => $editableItem->payroll_component_id,
        'quantity' => '2.75',
    ]);

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSet('quantityInputs.'.$editableItem->id, '12')
        ->assertSet('quantityInputs.'.$zeroItem->id, '0')
        ->assertSet('quantityInputs.'.$wholeItem->id, '1')
        ->assertSeeHtml('>2.75</span>')
        ->set('quantityInputs.'.$editableItem->id, '1.50')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('quantityInputs.'.$editableItem->id, '1.5');

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSet('quantityInputs.'.$editableItem->id, '1.5')
        ->assertDontSeeHtml('>1.50</span>');
});

it('validates quantity format and range', function (mixed $quantity) {
    $unit = payroll07Unit('SD', 'Unit SD');
    $item = payroll07Item(payroll07Payroll($unit), 'Ekskul');
    $service = app(PayrollQuantityInputService::class);

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'quantity' => $quantity,
        'version' => $service->versionToken($item),
    ]]))->toThrow(ValidationException::class)
        ->and($item->fresh()->quantity)->toBe('0.00');
})->with([
    'negative' => '-1',
    'more than two decimals' => '1.234',
    'over maximum' => '10000000000.00',
    'non numeric' => 'abc',
    'float payload' => 1.25,
]);

it('keeps final and paid payrolls read-only on UI and service', function (PayrollStatus $status, PayrollPaymentStatus $paymentStatus) {
    $unit = payroll07Unit('SD', 'Unit SD');
    $payroll = payroll07Payroll($unit, [
        'status' => $status,
        'payment_status' => $paymentStatus,
    ]);
    $item = payroll07Item($payroll, 'Ekskul');
    $service = app(PayrollQuantityInputService::class);

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertSee('Read-only')
        ->assertDontSeeHtml('data-testid="payroll-quantity-item-'.$item->id.'"');

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'quantity' => '2.00',
        'version' => $service->versionToken($item),
    ]]))->toThrow(ValidationException::class)
        ->and($item->fresh()->quantity)->toBe('0.00');
})->with([
    'final' => [PayrollStatus::Final, PayrollPaymentStatus::Unpaid],
    'paid' => [PayrollStatus::Draft, PayrollPaymentStatus::Paid],
]);

it('rejects forged other-unit and forbidden-component item ids', function () {
    $sd = payroll07Unit('SD', 'Unit SD');
    $smp = payroll07Unit('SMP', 'Unit SMP');
    $otherUnitItem = payroll07Item(payroll07Payroll($smp), 'Ekskul SMP');
    $forbiddenItem = payroll07Item(payroll07Payroll($sd), 'Nominal Tetap', [
        'tu_can_input_quantity' => false,
    ]);
    $service = app(PayrollQuantityInputService::class);
    $tu = payroll07Tu();

    foreach ([$otherUnitItem, $forbiddenItem] as $item) {
        expect(fn () => $service->save($tu, [[
            'item_id' => $item->id,
            'quantity' => '9.00',
            'version' => $service->versionToken($item),
        ]]))->toThrow(ValidationException::class);
    }

    expect($otherUnitItem->fresh()->quantity)->toBe('0.00')
        ->and($forbiddenItem->fresh()->quantity)->toBe('0.00');
});

it('rejects forged rate and amount fields instead of applying them', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $item = payroll07Item(payroll07Payroll($unit), 'Ekskul', [
        'rate' => '150.00',
        'amount' => '0.00',
    ]);
    $service = app(PayrollQuantityInputService::class);

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'quantity' => '2.00',
        'version' => $service->versionToken($item),
        'rate' => '999999.00',
        'amount' => '999999.00',
    ]]))->toThrow(ValidationException::class)
        ->and($item->fresh()->rate)->toBe('150.00')
        ->and($item->fresh()->amount)->toBe('0.00');
});

it('detects concurrent quantity changes and does not silently overwrite them', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $item = payroll07Item(payroll07Payroll($unit), 'Ekskul', ['rate' => '100.00']);
    $service = app(PayrollQuantityInputService::class);
    $staleVersion = $service->versionToken($item);
    $item->update(['quantity' => '4.00', 'amount' => '400.00']);

    expect(fn () => $service->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'quantity' => '5.00',
        'version' => $staleVersion,
    ]]))->toThrow(ValidationException::class, 'telah berubah')
        ->and($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->amount)->toBe('400.00');
});

it('preserves TU quantity when payroll generation is repeated', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    $component = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'type' => PayrollComponentType::Earning,
        'tu_can_input_quantity' => true,
        'is_active' => true,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'rate' => '125.00',
        'fixed_amount' => null,
    ]);
    $adminPayroll = payroll07User(User::ROLE_ADMIN_PAYROLL);
    $generationService = app(PayrollGenerationService::class);
    $generationService->generate($adminPayroll, 2026, 12);
    $item = PayrollItem::query()->where('payroll_component_id', $component->id)->firstOrFail();
    $quantityService = app(PayrollQuantityInputService::class);
    $quantityService->save(payroll07Tu(), [[
        'item_id' => $item->id,
        'quantity' => '2.50',
        'version' => $quantityService->versionToken($item),
    ]]);

    $summary = $generationService->generate($adminPayroll, 2026, 12);

    expect($summary['created_count'])->toBe(0)
        ->and($summary['existing_count'])->toBe(1)
        ->and($item->fresh()->quantity)->toBe('2.50')
        ->and($item->fresh()->rate)->toBe('125.00')
        ->and($item->fresh()->amount)->toBe('312.50');
});

it('shows payroll and component empty states without generating data', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $actor = payroll07Tu();

    Livewire::actingAs($actor)
        ->test(PayrollQuantityInput::class)
        ->assertSee('Penggajian pada periode ini belum tersedia.')
        ->assertSee('Silakan hubungi Admin Payroll.');

    payroll07Payroll($unit);

    Livewire::actingAs($actor)
        ->test(PayrollQuantityInput::class)
        ->assertSee('Tidak ada komponen payroll yang perlu diinput.');
});

it('bulk synchronizes attendance quantities without changing manual items rates or locked payrolls', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $employees = Employee::factory()->count(4)->create();
    $draft = payroll07Payroll($unit, ['employee_id' => $employees[0]->id]);
    $unchanged = payroll07Payroll($unit, ['employee_id' => $employees[1]->id]);
    $final = payroll07Payroll($unit, ['employee_id' => $employees[2]->id, 'status' => PayrollStatus::Final]);
    $paid = payroll07Payroll($unit, ['employee_id' => $employees[3]->id, 'payment_status' => PayrollPaymentStatus::Paid]);
    $attendanceItem = payroll07Item($draft, 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
        'rate' => '100.00',
        'amount' => '100.00',
    ]);
    $manualItem = payroll07Item($draft, 'Transport 02', [
        'quantity' => '3.00',
        'rate' => '50.00',
        'amount' => '150.00',
    ]);
    $manualAmountItem = payroll07Item($draft, 'Bonus Manual', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'quantity' => null,
        'rate' => null,
        'amount' => '500000.00',
    ]);
    payroll07Item($unchanged, 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '2.00',
        'rate' => '100.00',
        'amount' => '200.00',
    ]);
    $finalItem = payroll07Item($final, 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
        'rate' => '100.00',
        'amount' => '100.00',
    ]);
    $paidItem = payroll07Item($paid, 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
        'rate' => '100.00',
        'amount' => '100.00',
    ]);
    $rows = $employees->map(fn (Employee $employee): array => [
        'employee' => ['id' => $employee->id],
        'report_total_hadir' => 2,
    ])->all();
    $attendanceRecap = Mockery::mock(AttendanceRecapService::class);
    $attendanceRecap->shouldReceive('exportProjection')
        ->once()
        ->with(Mockery::type(User::class), 2026, 12, null)
        ->andReturn([
            'chunks' => (function () use ($rows): Generator {
                yield $rows;
            })(),
        ]);
    $this->app->instance(AttendanceRecapService::class, $attendanceRecap);

    $result = app(PayrollQuantityInputService::class)->synchronizeAttendance(
        payroll07User(User::ROLE_ADMIN_PAYROLL),
        2026,
        12,
        null,
    );

    expect($result)->toBe(['updated_count' => 1, 'unchanged_count' => 1, 'skipped_count' => 2])
        ->and($attendanceItem->fresh()->quantity)->toBe('2.00')
        ->and($attendanceItem->fresh()->rate)->toBe('100.00')
        ->and($attendanceItem->fresh()->amount)->toBe('200.00')
        ->and($manualItem->fresh()->quantity)->toBe('3.00')
        ->and($manualItem->fresh()->rate)->toBe('50.00')
        ->and($manualItem->fresh()->amount)->toBe('150.00')
        ->and($manualAmountItem->fresh()->amount)->toBe('500000.00')
        ->and($draft->fresh()->total_earnings)->toBe('500350.00')
        ->and($draft->fresh()->net_amount)->toBe('500350.00')
        ->and($finalItem->fresh()->quantity)->toBe('1.00')
        ->and($paidItem->fresh()->quantity)->toBe('1.00');
});

it('bulk synchronization covers payrolls beyond the current page and respects selected unit scope', function () {
    $sd = payroll07Unit('SD', 'Unit SD');
    $smp = payroll07Unit('SMP', 'Unit SMP');
    $sdEmployees = Employee::factory()->count(11)->create();
    $rows = [];

    foreach ($sdEmployees as $employee) {
        $payroll = payroll07Payroll($sd, ['employee_id' => $employee->id]);
        payroll07Item($payroll, 'Transport 01', [
            'component_code' => 'TRANSPORT_01',
            'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
            'quantity' => '1.00',
            'rate' => '10.00',
            'amount' => '10.00',
        ]);
        $rows[] = ['employee' => ['id' => $employee->id], 'report_total_hadir' => 2];
    }

    $outsideEmployee = Employee::factory()->create();
    $outsideItem = payroll07Item(payroll07Payroll($smp, ['employee_id' => $outsideEmployee->id]), 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
        'rate' => '10.00',
        'amount' => '10.00',
    ]);
    $attendanceRecap = Mockery::mock(AttendanceRecapService::class);
    $attendanceRecap->shouldReceive('exportProjection')
        ->once()
        ->with(Mockery::type(User::class), 2026, 12, $sd->id)
        ->andReturn([
            'chunks' => (function () use ($rows): Generator {
                yield array_slice($rows, 0, 6);
                yield array_slice($rows, 6);
            })(),
        ]);
    $this->app->instance(AttendanceRecapService::class, $attendanceRecap);

    $result = app(PayrollQuantityInputService::class)->synchronizeAttendance(
        payroll07User(User::ROLE_ADMIN_PAYROLL),
        2026,
        12,
        $sd->id,
    );

    expect($result)->toBe(['updated_count' => 11, 'unchanged_count' => 0, 'skipped_count' => 0])
        ->and(PayrollItem::query()->whereIn('payroll_id', Payroll::query()->where('primary_unit_id', $sd->id)->select('id'))->where('quantity', '2.00')->count())->toBe(11)
        ->and($outsideItem->fresh()->quantity)->toBe('1.00');

    Livewire::actingAs(payroll07User(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollQuantityInput::class)
        ->set('unitFilter', (string) $sd->id)
        ->set('search', 'pegawai-yang-tidak-ada')
        ->assertSeeHtml('data-testid="sync-payroll-attendance"');
});

it('prevents TU cross-unit synchronization and keeps unsaved input out of the confirmation flow', function () {
    $sd = payroll07Unit('SD', 'Unit SD');
    $smp = payroll07Unit('SMP', 'Unit SMP');
    $item = payroll07Item(payroll07Payroll($sd), 'Transport 01', [
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
    ]);
    $tu = payroll07Tu();

    expect(fn () => app(PayrollQuantityInputService::class)->synchronizeAttendance($tu, 2026, 12, $smp->id))
        ->toThrow(ValidationException::class);

    Livewire::actingAs($tu)
        ->test(PayrollQuantityInput::class)
        ->set('quantityInputs.'.$item->id, '9')
        ->call('openAttendanceSyncConfirmation')
        ->assertSet('bulkSyncConfirmation', '')
        ->assertDispatched('annur-toast', type: 'error')
        ->assertSet('quantityInputs.'.$item->id, '9');
});

it('synchronizes payroll configuration in bulk while preserving quantities and denying TU access', function () {
    $unit = payroll07Unit('SD', 'Unit SD');
    $employee = Employee::factory()->create();
    $manualComponent = PayrollComponent::factory()->create([
        'code' => 'INSENTIF_EKSKUL',
        'name' => 'Insentif Ekskul',
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'tu_can_input_quantity' => true,
        'is_active' => true,
    ]);
    $attendanceComponent = PayrollComponent::factory()->create([
        'code' => 'TRANSPORT_01',
        'name' => 'Transport 01',
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'tu_can_input_quantity' => true,
        'is_active' => true,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $manualComponent->id,
        'rate' => '200.00',
        'fixed_amount' => null,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $attendanceComponent->id,
        'rate' => '20.00',
        'fixed_amount' => null,
    ]);
    $payroll = payroll07Payroll($unit, ['employee_id' => $employee->id]);
    $manualItem = payroll07Item($payroll, 'Insentif Ekskul', [
        'payroll_component_id' => $manualComponent->id,
        'component_code' => 'INSENTIF_EKSKUL',
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'quantity' => '3.00',
        'rate' => '100.00',
        'amount' => '300.00',
    ]);
    $attendanceItem = payroll07Item($payroll, 'Transport 01', [
        'payroll_component_id' => $attendanceComponent->id,
        'component_code' => 'TRANSPORT_01',
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '7.00',
        'rate' => '10.00',
        'amount' => '70.00',
    ]);
    $finalPayroll = payroll07Payroll($unit, [
        'employee_id' => Employee::factory()->create()->id,
        'status' => PayrollStatus::Final,
        'total_earnings' => '50.00',
        'net_amount' => '50.00',
    ]);

    $service = app(PayrollSynchronizationService::class);
    $result = $service->synchronizePayrollConfiguration(
        payroll07User(User::ROLE_ADMIN_PAYROLL),
        2026,
        12,
        $unit->id,
    );

    expect($result)->toBe(['updated_count' => 1, 'unchanged_count' => 0, 'skipped_count' => 1])
        ->and($manualItem->fresh()->quantity)->toBe('3.00')
        ->and($manualItem->fresh()->rate)->toBe('200.00')
        ->and($manualItem->fresh()->amount)->toBe('600.00')
        ->and($attendanceItem->fresh()->quantity)->toBe('7.00')
        ->and($attendanceItem->fresh()->rate)->toBe('20.00')
        ->and($attendanceItem->fresh()->amount)->toBe('140.00')
        ->and($payroll->fresh()->total_earnings)->toBe('740.00')
        ->and($payroll->fresh()->net_amount)->toBe('740.00')
        ->and($finalPayroll->fresh()->net_amount)->toBe('50.00')
        ->and(fn () => $service->synchronizePayrollConfiguration(payroll07Tu(), 2026, 12, $unit->id))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs(payroll07User(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollQuantityInput::class)
        ->assertSeeHtml('data-testid="sync-payroll-configuration"');

    Livewire::actingAs(payroll07Tu())
        ->test(PayrollQuantityInput::class)
        ->assertDontSeeHtml('data-testid="sync-payroll-configuration"');
});
