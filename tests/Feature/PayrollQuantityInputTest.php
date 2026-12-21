<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\PayrollQuantityInput;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollGenerationService;
use App\Services\PayrollQuantityInputService;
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
