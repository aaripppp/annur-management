<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Livewire\PayrollFix;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Services\PayrollFixService;
use App\Services\PayrollGenerationService;
use App\Services\PayrollQuantityInputService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-14 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payrollFixUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payrollFixUnit(string $code = 'SD', string $name = 'Unit SD'): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => $code, 'name' => $name]);
}

function payrollFixPayroll(SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'employee_number' => 'NIP-FIX-001',
        'employee_name' => 'Pegawai Fix',
        'position' => 'Guru',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'net_amount' => '0.00',
    ], $overrides));
}

function payrollFixItem(Payroll $payroll, string $name, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'component_code' => strtoupper(str_replace(' ', '-', $name)).'-'.$payroll->id,
        'component_name' => $name,
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'sort_order' => 0,
        'tu_can_input_quantity' => true,
        'quantity' => '0.00',
        'rate' => '0.00',
        'amount' => '0.00',
    ], $overrides));
}

function payrollFixChange(PayrollItem $item, array $overrides = []): array
{
    return array_merge([
        'item_id' => $item->id,
        'quantity' => $item->quantity,
        'rate' => $item->rate,
        'amount' => $item->amount,
        'version' => app(PayrollFixService::class)->versionToken($item),
    ], $overrides);
}

function payrollFixTu(SchoolLevel $level = SchoolLevel::SD): User
{
    return payrollFixUser(User::ROLE_TU_UNIT, ['school_level' => $level]);
}

function payrollFixSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

function payrollFixRow(string $html, string $section, int $itemId): string
{
    preg_match('~<tr wire:key="payroll-fix-'.$section.'-'.$itemId.'".*?</tr>~s', $html, $matches);

    return $matches[0] ?? '';
}

function payrollFixActionLabel(string $html, int $payrollId): string
{
    preg_match('~<button[^>]*data-testid="payroll-action-'.$payrollId.'".*?</button>~s', $html, $matches);
    preg_match('~<span>([^<]+)</span>~', $matches[0] ?? '', $label);

    return trim($label[1] ?? '');
}

/** @param array<string,mixed>|null $projection */
function payrollFixAttendanceProjection(?array $projection): void
{
    $service = Mockery::mock(AttendanceRecapService::class);
    $service->shouldReceive('employeeProjection')
        ->once()
        ->andReturn($projection);
    app()->instance(AttendanceRecapService::class, $service);
}

it('allows payroll administrators to open fix gaji and denies other roles', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);

    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_PAYROLL] as $role) {
        $response = $this->actingAs(payrollFixUser($role))
            ->get(route('payroll-fix.edit', $payroll))
            ->assertOk()
            ->assertSee('Fix Gaji')
            ->assertSee('Pegawai Fix')
            ->assertSee('NIP-FIX-001');

        expect((string) $response->headers->get('Cache-Control'))
            ->toContain('no-store')
            ->toContain('private');
    }

    $this->actingAs(payrollFixTu())
        ->get(route('payroll-fix.edit', $payroll))
        ->assertRedirect(route('tu.pending'));

    $this->actingAs(payrollFixUser(User::ROLE_EMPLOYEE))
        ->get(route('payroll-fix.edit', $payroll))
        ->assertRedirect(route('login'));

    foreach ([User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN] as $role) {
        $this->actingAs(payrollFixUser($role))
            ->get(route('payroll-fix.edit', $payroll))
            ->assertForbidden();
    }
});

it('denies the fix gaji livewire component to users without the payroll gate', function (string $role) {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);

    Livewire::actingAs(payrollFixUser($role))
        ->test(PayrollFix::class, ['payroll' => $payroll])
        ->assertForbidden();
})->with([
    'admin' => User::ROLE_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
    'tu unit' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
]);

it('allows the admin payroll livewire component through the shared update endpoint', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    payrollFixItem($payroll, 'Ekskul', ['quantity' => '1.00', 'rate' => '10000.00', 'amount' => '10000.00']);
    $admin = payrollFixUser(User::ROLE_ADMIN_PAYROLL);

    $page = $this->actingAs($admin)
        ->get(route('payroll-fix.edit', $payroll))
        ->assertOk();

    $this->actingAs($admin)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => payrollFixSnapshot($page->getContent()),
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertOk();
});

it('updates fixed and manual monthly amounts without requiring quantity or rate', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $fixed = payrollFixItem($payroll, 'Gaji Pokok', [
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'quantity' => null,
        'rate' => null,
        'amount' => '1500000.00',
    ]);
    $manual = payrollFixItem($payroll, 'Tunjangan Manual', [
        'calculation_method' => PayrollCalculationMethod::ManualMonthlyAmount,
        'sort_order' => 2,
        'quantity' => null,
        'rate' => null,
        'amount' => '500000.00',
    ]);
    $deduction = payrollFixItem($payroll, 'Potongan Tetap', [
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 3,
        'quantity' => null,
        'rate' => null,
        'amount' => '100000.00',
    ]);

    $result = app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($fixed, ['amount' => '1600000']),
        payrollFixChange($manual, ['amount' => '600000.00']),
    ]);

    expect($result['changed_count'])->toBe(2)
        ->and($fixed->fresh()->amount)->toBe('1600000.00')
        ->and($fixed->fresh()->quantity)->toBeNull()
        ->and($fixed->fresh()->rate)->toBeNull()
        ->and($manual->fresh()->amount)->toBe('600000.00')
        ->and($manual->fresh()->quantity)->toBeNull()
        ->and($manual->fresh()->rate)->toBeNull()
        ->and($deduction->fresh()->amount)->toBe('100000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('2200000.00')
        ->and($payroll->fresh()->total_deductions)->toBe('100000.00')
        ->and($payroll->fresh()->net_amount)->toBe('2100000.00');
});

it('recalculates amounts when quantity or rate changes', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $service = app(PayrollFixService::class);
    $actor = payrollFixUser();

    $service->save($actor, $payroll->id, [
        payrollFixChange($item, [
            'quantity' => '5.00',
            'rate' => '50000.00',
            'amount' => '250000.00',
        ]),
    ]);

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('250000.00');

    $item->refresh();

    $service->save($actor, $payroll->id, [
        payrollFixChange($item, [
            'quantity' => '5.00',
            'rate' => '60000.00',
            'amount' => '300000.00',
        ]),
    ]);

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->rate)->toBe('60000.00')
        ->and($item->fresh()->amount)->toBe('300000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('300000.00')
        ->and($payroll->fresh()->net_amount)->toBe('300000.00');
});

it('keeps a directly edited amount when quantity and rate are unchanged', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);

    app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($item, ['amount' => '275000']),
    ]);

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('275000.00');
});

it('keeps an explicit amount after quantity changes and ignores a stale amount field', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $explicit = payrollFixItem($payroll, 'Ekskul Manual', [
        'sort_order' => 1,
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $stale = payrollFixItem($payroll, 'Ekskul Otomatis', [
        'sort_order' => 2,
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);

    app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($explicit, [
            'quantity' => '5.00',
            'rate' => '50000.00',
            'amount' => '275000.00',
        ]),
        payrollFixChange($stale, [
            'quantity' => '5.00',
            'rate' => '50000.00',
            'amount' => '200000.00',
        ]),
    ]);

    expect($explicit->fresh()->amount)->toBe('275000.00')
        ->and($stale->fresh()->amount)->toBe('250000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('525000.00');
});

it('recalculates payroll headers without touching unchanged items', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $unchangedEarning = payrollFixItem($payroll, 'Tunjangan Tetap', [
        'sort_order' => 1,
        'quantity' => '2.00',
        'rate' => '50000.00',
        'amount' => '100000.00',
    ]);
    $changedEarning = payrollFixItem($payroll, 'Ekskul', [
        'sort_order' => 2,
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
    ]);
    $unchangedDeduction = payrollFixItem($payroll, 'Kasbon', [
        'component_type' => PayrollComponentType::Deduction,
        'sort_order' => 3,
        'quantity' => '1.00',
        'rate' => '20000.00',
        'amount' => '20000.00',
    ]);
    DB::table('payroll_items')
        ->where('id', $unchangedEarning->id)
        ->update(['updated_at' => '2026-01-01 00:00:00']);

    app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($changedEarning, [
            'quantity' => '1.50',
            'rate' => '50000.00',
            'amount' => '75000.00',
        ]),
    ]);

    expect($changedEarning->fresh()->amount)->toBe('75000.00')
        ->and($unchangedEarning->fresh()->amount)->toBe('100000.00')
        ->and($unchangedEarning->fresh()->quantity)->toBe('2.00')
        ->and($unchangedEarning->fresh()->updated_at?->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00')
        ->and($unchangedDeduction->fresh()->amount)->toBe('20000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('175000.00')
        ->and($payroll->fresh()->total_deductions)->toBe('20000.00')
        ->and($payroll->fresh()->net_amount)->toBe('155000.00');
});

it('validates quantity rate and amount inputs without changing stored values', function (string $field, mixed $value): void {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Komponen Validasi', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);

    $changes = [
        payrollFixChange($item, [
            'quantity' => '4.00',
            'rate' => '50000.00',
            'amount' => '200000.00',
            $field => $value,
        ]),
    ];

    expect(fn () => app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, $changes))
        ->toThrow(ValidationException::class);

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->rate)->toBe('50000.00')
        ->and($item->fresh()->amount)->toBe('200000.00');
})->with([
    'negative quantity' => ['quantity', '-1'],
    'quantity with three decimals' => ['quantity', '1.234'],
    'quantity text' => ['quantity', 'abc'],
    'quantity as float' => ['quantity', 1.25],
    'quantity over schema limit' => ['quantity', '10000000000.00'],
    'negative rate' => ['rate', '-1'],
    'rate with three decimals' => ['rate', '1.234'],
    'rate over schema limit' => ['rate', '10000000000000.00'],
    'negative amount' => ['amount', '-1'],
    'amount with three decimals' => ['amount', '1.234'],
    'amount text' => ['amount', 'abc'],
    'missing amount' => ['amount', null],
    'amount over schema limit' => ['amount', '10000000000000.00'],
]);

it('rejects forged duplicate foreign and unknown item ids', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $otherPayroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul Utama', [
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
    ]);
    $foreign = payrollFixItem($otherPayroll, 'Ekskul Lain', [
        'quantity' => '1.00',
        'rate' => '75000.00',
        'amount' => '75000.00',
    ]);
    $service = app(PayrollFixService::class);
    $actor = payrollFixUser();

    expect(fn () => $service->save($actor, $payroll->id, [
        payrollFixChange($foreign, ['amount' => '1.00']),
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->save($actor, $payroll->id, [
        payrollFixChange($item),
        payrollFixChange($item),
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->save($actor, $payroll->id, [[
        'item_id' => 999999,
        'amount' => '1.00',
        'version' => 'forged',
    ]]))->toThrow(ValidationException::class);

    expect(fn () => $service->save($actor, $payroll->id, [
        payrollFixChange($item, ['version' => 'forged', 'amount' => '1.00']),
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->save($actor, $payroll->id, [
        payrollFixChange($item, ['payroll_id' => $otherPayroll->id]),
    ]))->toThrow(ValidationException::class);

    expect($item->fresh()->amount)->toBe('50000.00')
        ->and($foreign->fresh()->amount)->toBe('75000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('0.00')
        ->and($otherPayroll->fresh()->total_earnings)->toBe('0.00');
});

it('does not silently overwrite a TU quantity update with a stale admin fix', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $fixService = app(PayrollFixService::class);
    $quantityService = app(PayrollQuantityInputService::class);
    $staleFix = payrollFixChange($item, ['amount' => '900000.00']);

    $quantityService->save(payrollFixTu(), [[
        'item_id' => $item->id,
        'quantity' => '6.00',
        'version' => $quantityService->versionToken($item),
    ]]);

    expect(fn () => $fixService->save(payrollFixUser(User::ROLE_ADMIN_PAYROLL), $payroll->id, [$staleFix]))
        ->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('6.00')
        ->and($item->fresh()->amount)->toBe('300000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('300000.00');
});

it('does not silently overwrite an admin fix with a stale TU quantity update', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $fixService = app(PayrollFixService::class);
    $quantityService = app(PayrollQuantityInputService::class);
    $staleQuantityVersion = $quantityService->versionToken($item);

    $fixService->save(payrollFixUser(User::ROLE_SUPER_ADMIN), $payroll->id, [
        payrollFixChange($item, ['amount' => '275000.00']),
    ]);

    expect(fn () => $quantityService->save(payrollFixTu(), [[
        'item_id' => $item->id,
        'quantity' => '5.00',
        'version' => $staleQuantityVersion,
    ]]))->toThrow(ValidationException::class, 'telah berubah');

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->amount)->toBe('275000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('275000.00');
});

it('keeps final and paid payrolls read-only in the service and page', function (PayrollStatus $status, PayrollPaymentStatus $paymentStatus) {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit, [
        'status' => $status,
        'payment_status' => $paymentStatus,
        'total_earnings' => '200000.00',
        'net_amount' => '200000.00',
    ]);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $service = app(PayrollFixService::class);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll])
        ->assertSee('hanya dapat dilihat')
        ->assertDontSeeHtml('data-testid="save-payroll-fix"')
        ->assertDontSeeHtml('data-testid="payroll-fix-quantity-'.$item->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-fix-rate-'.$item->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-fix-amount-'.$item->id.'"')
        ->assertSee('Rp 200.000');

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSeeHtml('data-testid="payroll-fix-modal"')
        ->assertSeeHtml('data-testid="payroll-fix-attendance-summary"')
        ->assertSee('hanya dapat dilihat')
        ->assertDontSeeHtml('data-testid="save-payroll-fix"')
        ->assertDontSeeHtml('data-testid="payroll-fix-quantity-'.$item->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-fix-rate-'.$item->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-fix-amount-'.$item->id.'"');

    expect(fn () => $service->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($item, ['amount' => '900000.00']),
    ]))->toThrow(ValidationException::class);

    expect($item->fresh()->amount)->toBe('200000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('200000.00');
})->with([
    'final unpaid' => [PayrollStatus::Final, PayrollPaymentStatus::Unpaid],
    'draft paid' => [PayrollStatus::Draft, PayrollPaymentStatus::Paid],
    'final paid' => [PayrollStatus::Final, PayrollPaymentStatus::Paid],
]);

it('does not change payroll master configuration when fixing an item', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $component = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'type' => PayrollComponentType::Earning,
        'tu_can_input_quantity' => true,
        'is_active' => true,
    ]);
    $configuration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $payroll->employee_id,
        'payroll_component_id' => $component->id,
        'rate' => '50000.00',
        'fixed_amount' => null,
    ]);
    $item = payrollFixItem($payroll, 'Komponen Master', [
        'payroll_component_id' => $component->id,
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $componentsBefore = DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $configurationsBefore = DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $attendanceCountBefore = DB::table('employee_attendances')->count();

    app(PayrollFixService::class)->save(payrollFixUser(), $payroll->id, [
        payrollFixChange($item, [
            'quantity' => '5.00',
            'rate' => '55000.00',
            'amount' => '275000.00',
        ]),
    ]);

    expect($component->fresh()->only(['calculation_method', 'type', 'tu_can_input_quantity', 'is_active']))
        ->toMatchArray([
            'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
            'type' => PayrollComponentType::Earning,
            'tu_can_input_quantity' => true,
            'is_active' => true,
        ])
        ->and($configuration->fresh()->rate)->toBe('50000.00')
        ->and($configuration->fresh()->fixed_amount)->toBeNull()
        ->and(DB::table('payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($componentsBefore)
        ->and(DB::table('employee_payroll_components')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($configurationsBefore)
        ->and(DB::table('employee_attendances')->count())->toBe($attendanceCountBefore);
});

it('keeps fix gaji corrections when payroll generation is repeated', function () {
    $unit = payrollFixUnit();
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
    $actor = payrollFixUser(User::ROLE_ADMIN_PAYROLL);
    $generationService = app(PayrollGenerationService::class);
    $generationService->generate($actor, 2026, 12);
    $item = PayrollItem::query()->where('payroll_component_id', $component->id)->firstOrFail();

    app(PayrollFixService::class)->save($actor, $item->payroll_id, [
        payrollFixChange($item, [
            'quantity' => '2.50',
            'rate' => '125.00',
            'amount' => '312.50',
        ]),
    ]);
    $summary = $generationService->generate($actor, 2026, 12);

    expect($summary['created_count'])->toBe(0)
        ->and($summary['existing_count'])->toBe(1)
        ->and($item->fresh()->quantity)->toBe('2.50')
        ->and($item->fresh()->rate)->toBe('125.00')
        ->and($item->fresh()->amount)->toBe('312.50');
});

it('shows fix gaji and detail actions on the monthly payroll table', function () {
    $unit = payrollFixUnit();
    $draft = payrollFixPayroll($unit, ['employee_name' => 'Pegawai Draft']);
    $final = payrollFixPayroll($unit, [
        'employee_name' => 'Pegawai Final',
        'status' => PayrollStatus::Final,
    ]);
    $paid = payrollFixPayroll($unit, [
        'employee_name' => 'Pegawai Dibayar',
        'payment_status' => PayrollPaymentStatus::Paid,
    ]);

    $html = Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(MonthlyPayrollManagement::class)
        ->assertSee('Aksi')
        ->html();

    expect(payrollFixActionLabel($html, $draft->id))->toBe('Fix Gaji')
        ->and(payrollFixActionLabel($html, $final->id))->toBe('Lihat Detail')
        ->and(payrollFixActionLabel($html, $paid->id))->toBe('Lihat Detail')
        ->and($html)->toContain('wire:click="openPayrollFix('.$draft->id.')"')
        ->and($html)->toContain('whitespace-nowrap');
});

it('opens only the selected payroll in the modal and resets state for another employee', function () {
    $unit = payrollFixUnit();
    $firstPayroll = payrollFixPayroll($unit, ['employee_name' => 'Pegawai Modal Pertama']);
    $secondPayroll = payrollFixPayroll($unit, ['employee_name' => 'Pegawai Modal Kedua']);
    payrollFixItem($firstPayroll, 'Komponen Modal Pertama', ['amount' => '100.00']);
    payrollFixItem($secondPayroll, 'Komponen Modal Kedua', ['amount' => '200.00']);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(MonthlyPayrollManagement::class)
        ->assertDontSee('Komponen Modal Pertama')
        ->assertDontSee('Komponen Modal Kedua')
        ->call('openPayrollFix', $firstPayroll->id)
        ->assertSet('payrollFixId', $firstPayroll->id)
        ->assertSeeHtml('data-testid="payroll-fix-modal"')
        ->assertSee('Pegawai Modal Pertama')
        ->assertSee('Komponen Modal Pertama')
        ->assertDontSee('Komponen Modal Kedua')
        ->call('openPayrollFix', $secondPayroll->id)
        ->assertSet('payrollFixId', $secondPayroll->id)
        ->assertSee('Pegawai Modal Kedua')
        ->assertSee('Komponen Modal Kedua')
        ->assertDontSee('Komponen Modal Pertama');
});

it('shows the read only attendance summary from the existing projection', function (bool $isSatpam, string $unit) {
    $payroll = payrollFixPayroll(payrollFixUnit());
    $item = payrollFixItem($payroll, 'Komponen Ringkasan', [
        'quantity' => '2.00',
        'rate' => '50000.00',
        'amount' => '100000.00',
    ]);
    payrollFixAttendanceProjection([
        'is_satpam' => $isSatpam,
        'report_total_hadir' => 8,
        'report_total_izin' => 2,
        'report_total_sakit' => 1,
        'report_total_alfa' => 3,
    ]);
    $payrollBefore = $payroll->fresh()->getRawOriginal();
    $itemBefore = $item->fresh()->getRawOriginal();

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSeeHtml('data-testid="payroll-fix-modal"')
        ->assertSeeHtml('data-testid="payroll-fix-attendance-summary"')
        ->assertSee('Ringkasan Absensi')
        ->assertSee('26 November 2026 - 25 Desember 2026')
        ->assertSet('attendanceSummary', [
            'hadir' => 8,
            'izin' => 2,
            'sakit' => 1,
            'alfa' => 3,
        ])
        ->assertSet('attendanceUnit', $unit)
        ->assertSet('attendanceIsSatpam', $isSatpam)
        ->assertSet('attendanceSummaryAvailable', true)
        ->assertSee('Satuan: '.$unit)
        ->assertDontSeeHtml('data-testid="payroll-fix-attendance-fallback"');

    expect($payroll->fresh()->getRawOriginal())->toBe($payrollBefore)
        ->and($item->fresh()->getRawOriginal())->toBe($itemBefore);
})->with([
    'guru atau pegawai menggunakan hari' => [false, 'Hari'],
    'satpam menggunakan sesi' => [true, 'Sesi'],
]);

it('shows a safe zero fallback when the attendance projection is unavailable', function () {
    $payroll = payrollFixPayroll(payrollFixUnit());
    payrollFixAttendanceProjection(null);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSeeHtml('data-testid="payroll-fix-attendance-summary"')
        ->assertSeeHtml('data-testid="payroll-fix-attendance-fallback"')
        ->assertSee('Ringkasan ditampilkan dengan nilai 0.')
        ->assertSet('attendanceSummary', [
            'hadir' => 0,
            'izin' => 0,
            'sakit' => 0,
            'alfa' => 0,
        ])
        ->assertSet('attendanceUnit', 'Hari')
        ->assertSet('attendanceIsSatpam', false)
        ->assertSet('attendanceSummaryAvailable', false);
});

it('refreshes the attendance summary from the projection already used by attendance synchronization', function () {
    $payroll = payrollFixPayroll(payrollFixUnit());
    $item = payrollFixItem($payroll, 'Kehadiran', [
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
    ]);
    $recapService = Mockery::mock(AttendanceRecapService::class);
    $recapService->shouldReceive('employeeProjection')
        ->twice()
        ->andReturn(
            [
                'is_satpam' => false,
                'report_total_hadir' => 1,
                'report_total_izin' => 0,
                'report_total_sakit' => 0,
                'report_total_alfa' => 0,
            ],
            [
                'is_satpam' => true,
                'report_total_hadir' => 4,
                'report_total_izin' => 2,
                'report_total_sakit' => 1,
                'report_total_alfa' => 3,
            ],
        );
    app()->instance(AttendanceRecapService::class, $recapService);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSet('attendanceSummary.hadir', 1)
        ->call('openAttendanceSyncConfirmation')
        ->call('synchronizeAttendance')
        ->assertHasNoErrors()
        ->assertSet('attendanceSummary', [
            'hadir' => 4,
            'izin' => 2,
            'sakit' => 1,
            'alfa' => 3,
        ])
        ->assertSet('attendanceIsSatpam', true)
        ->assertSet('attendanceUnit', 'Sesi')
        ->assertSet('attendanceSummaryAvailable', true);

    expect($item->fresh()->quantity)->toBe('4.00')
        ->and($item->fresh()->amount)->toBe('200000.00');
});

it('refreshes the attendance summary when payroll synchronization already requires a projection', function () {
    $payroll = payrollFixPayroll(payrollFixUnit());
    $component = PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'tu_can_input_quantity' => true,
        'is_active' => true,
    ]);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $payroll->employee_id,
        'payroll_component_id' => $component->id,
        'rate' => '25000.00',
        'fixed_amount' => null,
    ]);
    $item = payrollFixItem($payroll, 'Kehadiran Lama', [
        'payroll_component_id' => $component->id,
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'quantity' => '2.00',
        'rate' => '25000.00',
        'amount' => '50000.00',
    ]);
    $recapService = Mockery::mock(AttendanceRecapService::class);
    $recapService->shouldReceive('employeeProjection')
        ->twice()
        ->andReturn(
            [
                'is_satpam' => false,
                'report_total_hadir' => 2,
                'report_total_izin' => 0,
                'report_total_sakit' => 0,
                'report_total_alfa' => 0,
            ],
            [
                'is_satpam' => false,
                'report_total_hadir' => 6,
                'report_total_izin' => 1,
                'report_total_sakit' => 2,
                'report_total_alfa' => 1,
            ],
        );
    app()->instance(AttendanceRecapService::class, $recapService);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->call('openPayrollSyncConfirmation')
        ->call('synchronizePayrollConfiguration')
        ->assertHasNoErrors()
        ->assertSet('attendanceSummary', [
            'hadir' => 6,
            'izin' => 1,
            'sakit' => 2,
            'alfa' => 1,
        ])
        ->assertSet('attendanceIsSatpam', false)
        ->assertSet('attendanceUnit', 'Hari');

    expect($item->fresh()->calculation_method)->toBe(PayrollCalculationMethod::AttendanceQuantityXRate)
        ->and($item->fresh()->quantity)->toBe('6.00')
        ->and($item->fresh()->amount)->toBe('150000.00');
});

it('does not reload the attendance projection while editing payroll inputs', function () {
    $payroll = payrollFixPayroll(payrollFixUnit());
    $item = payrollFixItem($payroll, 'Komponen Edit', [
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
    ]);
    payrollFixAttendanceProjection([
        'is_satpam' => false,
        'report_total_hadir' => 1,
        'report_total_izin' => 0,
        'report_total_sakit' => 0,
        'report_total_alfa' => 0,
    ]);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->set('quantityInputs.'.$item->id, '2')
        ->set('rateInputs.'.$item->id, '60000')
        ->call('recalculateAmount', $item->id)
        ->set('amountInputs.'.$item->id, '125000')
        ->call('refreshTotals')
        ->assertSet('attendanceSummary.hadir', 1);
});

it('saves from the modal and dispatches the parent refresh event', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit, [
        'total_earnings' => '200000.00',
        'net_amount' => '200000.00',
    ]);
    $item = payrollFixItem($payroll, 'Ekskul Modal', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSet('isModal', true)
        ->assertSeeHtml('data-testid="payroll-fix-modal"')
        ->assertSeeHtml('data-testid="payroll-fix-attendance-summary"')
        ->set('quantityInputs.'.$item->id, '5')
        ->set('amountInputs.'.$item->id, '275000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast')
        ->assertDispatched('payroll-fix-saved');

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->amount)->toBe('275000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('275000.00')
        ->and($payroll->fresh()->net_amount)->toBe('275000.00');
});

it('keeps the modal and admin input open when validation fails', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul Tidak Valid', [
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);

    Livewire::actingAs(payrollFixUser())
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->set('amountInputs.'.$item->id, '-1')
        ->call('save')
        ->assertHasErrors('payroll_items')
        ->assertSet('isModal', true)
        ->assertSet('amountInputs.'.$item->id, '-1')
        ->assertSeeHtml('data-testid="payroll-fix-modal"')
        ->assertNotDispatched('payroll-fix-saved');

    expect($item->fresh()->amount)->toBe('200000.00');
});

it('closes the modal and refreshes table totals while preserving filters and pagination', function () {
    $unit = payrollFixUnit();
    $payrolls = collect();

    foreach (range(1, 11) as $index) {
        $payroll = payrollFixPayroll($unit, [
            'employee_name' => 'Pegawai Refresh '.$index,
            'total_earnings' => '100.00',
            'net_amount' => '100.00',
        ]);
        payrollFixItem($payroll, 'Komponen Refresh '.$index, [
            'quantity' => '1.00',
            'rate' => '100.00',
            'amount' => '100.00',
        ]);
        $payrolls->push($payroll);
    }

    $target = $payrolls->first();
    $item = $target->items()->firstOrFail();
    $actor = payrollFixUser(User::ROLE_ADMIN_PAYROLL);
    $parent = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('unitFilter', (string) $unit->id)
        ->call('setPage', 2)
        ->call('openPayrollFix', $target->id)
        ->assertSet('payrollFixId', $target->id);

    app(PayrollFixService::class)->save($actor, $target->id, [
        payrollFixChange($item, ['amount' => '250.00']),
    ]);

    $parent->dispatch('payroll-fix-saved')
        ->assertSet('payrollFixId', null)
        ->assertSet('unitFilter', (string) $unit->id)
        ->assertSet('paginators.page', 2)
        ->assertSeeHtml('data-testid="summary-total-net" data-value="1250"')
        ->assertDontSeeHtml('data-testid="payroll-fix-modal"');
});

it('renders snapshot headers separated tables sorting zero values and quantity formats', function () {
    $unit = payrollFixUnit('SD', 'Unit SD');
    $payroll = payrollFixPayroll($unit, [
        'employee_name' => 'Pegawai Snapshot',
        'employee_number' => 'NIP-SNAPSHOT',
        'position' => 'Guru Kelas',
        'primary_unit_code' => 'KODE-TIDAK-DITAMPILKAN',
    ]);
    $second = payrollFixItem($payroll, 'Komponen Kedua', [
        'sort_order' => 2,
        'quantity' => '1.00',
        'rate' => '10000.00',
        'amount' => '10000.00',
    ]);
    $first = payrollFixItem($payroll, 'Komponen Pertama', [
        'sort_order' => 1,
        'quantity' => '1.50',
        'rate' => '10000.00',
        'amount' => '15000.00',
    ]);
    $zero = payrollFixItem($payroll, 'Komponen Nol', [
        'sort_order' => 3,
        'quantity' => '0.00',
        'rate' => '5000.00',
        'amount' => '0.00',
    ]);
    $fixedDeduction = payrollFixItem($payroll, 'Komponen Tetap', [
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'quantity' => null,
        'rate' => null,
        'amount' => '25000.00',
    ]);

    $test = Livewire::actingAs(payrollFixUser())
        ->test(PayrollFix::class, ['payroll' => $payroll])
        ->assertSee('Pegawai Snapshot')
        ->assertSee('NIP-SNAPSHOT')
        ->assertSee('Guru Kelas')
        ->assertSee('Unit SD')
        ->assertDontSee('KODE-TIDAK-DITAMPILKAN')
        ->assertSee('26 November 2026 - 25 Desember 2026')
        ->assertSee('Pendapatan')
        ->assertSee('Potongan')
        ->assertSee('Komponen Nol')
        ->assertSee('Komponen Tetap')
        ->assertSet('quantityInputs.'.$zero->id, '0')
        ->assertSet('quantityInputs.'.$first->id, '1.5')
        ->assertSet('quantityInputs.'.$second->id, '1')
        ->assertSeeInOrder(['Komponen Pertama', 'Komponen Kedua', 'Komponen Nol']);

    $html = $test->html();
    $fixedRow = payrollFixRow($html, 'deduction', $fixedDeduction->id);

    expect($html)->toContain('data-testid="payroll-fix-quantity-'.$zero->id.'"')
        ->and($html)->not->toContain('data-testid="payroll-fix-quantity-'.$fixedDeduction->id.'"')
        ->and($html)->not->toContain('data-testid="payroll-fix-rate-'.$fixedDeduction->id.'"')
        ->and(substr_count($fixedRow, '—'))->toBe(2);
});

it('updates amounts and summary live and saves an explicit amount', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit, [
        'total_earnings' => '200000.00',
        'total_deductions' => '25000.00',
        'net_amount' => '175000.00',
    ]);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'sort_order' => 1,
        'quantity' => '4.00',
        'rate' => '50000.00',
        'amount' => '200000.00',
    ]);
    $deduction = payrollFixItem($payroll, 'Kasbon', [
        'component_type' => PayrollComponentType::Deduction,
        'sort_order' => 2,
        'quantity' => '1.00',
        'rate' => '25000.00',
        'amount' => '25000.00',
    ]);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll])
        ->set('quantityInputs.'.$item->id, '5')
        ->assertSet('amountInputs.'.$item->id, '250000.00')
        ->assertSee('Rp 250.000')
        ->set('rateInputs.'.$item->id, '60000.00')
        ->call('recalculateAmount', $item->id)
        ->assertSet('amountInputs.'.$item->id, '300000.00')
        ->set('amountInputs.'.$item->id, '275000')
        ->call('refreshTotals')
        ->assertSee('Rp 275.000')
        ->assertSee('Rp 250.000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('amountInputs.'.$item->id, '275000.00')
        ->assertDispatched('annur-toast', message: '1 komponen payroll berhasil disimpan.', type: 'success');

    expect($item->fresh()->quantity)->toBe('5.00')
        ->and($item->fresh()->rate)->toBe('60000.00')
        ->and($item->fresh()->amount)->toBe('275000.00')
        ->and($deduction->fresh()->amount)->toBe('25000.00')
        ->and($payroll->fresh()->total_earnings)->toBe('275000.00')
        ->and($payroll->fresh()->total_deductions)->toBe('25000.00')
        ->and($payroll->fresh()->net_amount)->toBe('250000.00');
});

it('formats modal rupiah without unnecessary trailing decimal zeroes', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit, [
        'status' => PayrollStatus::Final,
        'total_earnings' => '1500.75',
        'total_deductions' => '0.00',
        'net_amount' => '1500.75',
    ]);
    payrollFixItem($payroll, 'Komponen Pecahan', [
        'quantity' => '1.00',
        'rate' => '1500.50',
        'amount' => '1500.75',
    ]);
    payrollFixItem($payroll, 'Potongan Nol', [
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'quantity' => null,
        'rate' => null,
        'amount' => '0.00',
    ]);

    Livewire::actingAs(payrollFixUser(User::ROLE_ADMIN_PAYROLL))
        ->test(PayrollFix::class, ['payroll' => $payroll, 'modal' => true])
        ->assertSee('Rp 1.500,5')
        ->assertSee('Rp 1.500,75')
        ->assertSee('Rp 0')
        ->assertDontSee('Rp 0,00')
        ->assertDontSee('Rp 1.500,50');
});

it('denies save to a user without the payroll gate even when forged', function () {
    $unit = payrollFixUnit();
    $payroll = payrollFixPayroll($unit);
    $item = payrollFixItem($payroll, 'Ekskul', [
        'quantity' => '1.00',
        'rate' => '50000.00',
        'amount' => '50000.00',
    ]);

    expect(fn () => app(PayrollFixService::class)->save(payrollFixTu(), $payroll->id, [
        payrollFixChange($item, ['amount' => '1.00']),
    ]))->toThrow(AuthorizationException::class);

    expect($item->fresh()->amount)->toBe('50000.00');
});
