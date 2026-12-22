<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\PayrollComponentManagement;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\User;
use App\Services\PayrollComponentOrderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function payroll04ComponentUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function payroll04ComponentLandingRoute(string $role): string
{
    return match ($role) {
        User::ROLE_ADMIN_PAYROLL => route('attendance-recap.index'),
        User::ROLE_ADMIN_KEPEGAWAIAN => route('employees.index'),
        User::ROLE_TU_UNIT => route('siswa.index'),
        User::ROLE_EMPLOYEE => route('employee.home'),
        default => route('dashboard'),
    };
}

function payroll04ComponentSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

it('protects the master payroll component route by role', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('payroll-components.index'))->assertRedirect(route('login'));

        return;
    }

    $user = payroll04ComponentUser($actor, $actor === User::ROLE_TU_UNIT
        ? ['school_level' => SchoolLevel::SD]
        : []);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    $response = $this->actingAs($user)->get(route('payroll-components.index'));

    match ($expected) {
        'ok' => $response->assertOk(),
        'forbidden' => $response->assertForbidden(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'forbidden'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, 'forbidden'],
    'TU Unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
    'guest' => ['guest', 'login'],
]);

it('lets admin payroll use the page and the livewire endpoint', function () {
    $actor = User::factory()->adminPayroll()->create();

    $response = $this->actingAs($actor)
        ->get(route('payroll-components.index'))
        ->assertOk()
        ->assertSee('Master Komponen Gaji')
        ->assertSee('Tambah Komponen')
        ->assertSee('href="'.route('payroll-components.index').'"', false)
        ->assertSee('id="nav-payroll-toggle"', false);

    $this->actingAs($actor)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => payroll04ComponentSnapshot($response->getContent()),
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertOk();
});

it('denies unauthorized roles from opening or acting on the livewire component', function (string $role) {
    $user = payroll04ComponentUser($role, $role === User::ROLE_TU_UNIT
        ? ['school_level' => SchoolLevel::SD]
        : []);

    Livewire::actingAs($user)
        ->test(PayrollComponentManagement::class)
        ->assertForbidden();
})->with([
    'admin' => User::ROLE_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
    'TU Unit' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
]);

it('denies inactive payroll managers from opening the livewire component', function (string $role) {
    $user = payroll04ComponentUser($role, ['is_active' => false]);

    Livewire::actingAs($user)
        ->test(PayrollComponentManagement::class)
        ->assertForbidden();
})->with([
    'inactive super admin' => User::ROLE_SUPER_ADMIN,
    'inactive admin payroll' => User::ROLE_ADMIN_PAYROLL,
]);

it('creates a component with an automatic code', function () {
    $actor = User::factory()->adminPayroll()->create();

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openCreate')
        ->assertSet('isFormOpen', true)
        ->set('name', 'Gaji Pokok')
        ->set('type', PayrollComponentType::Earning->value)
        ->set('calculationMethod', PayrollCalculationMethod::FixedMonthly->value)
        ->set('tuCanInputQuantity', false)
        ->set('isActive', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isFormOpen', false);

    $component = PayrollComponent::query()->sole();

    expect($component->code)->toBe('GAJI_POKOK')
        ->and($component->name)->toBe('Gaji Pokok')
        ->and($component->type)->toBe(PayrollComponentType::Earning)
        ->and($component->calculation_method)->toBe(PayrollCalculationMethod::FixedMonthly)
        ->and($component->tu_can_input_quantity)->toBeFalse()
        ->and($component->sort_order)->toBe(1)
        ->and($component->is_active)->toBeTrue();
});

it('generates unique codes with a fallback and a maximum length', function () {
    $actor = payroll04ComponentUser(User::ROLE_SUPER_ADMIN);
    $component = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);

    foreach (['Transport 01', 'Transport 01', '!!!'] as $name) {
        $component->call('openCreate')
            ->set('name', $name)
            ->set('type', PayrollComponentType::Earning->value)
            ->set('calculationMethod', PayrollCalculationMethod::FixedMonthly->value)
            ->call('save')
            ->assertHasNoErrors();
    }

    $longName = str_repeat('A', 60);

    foreach ([1, 2] as $attempt) {
        $component->call('openCreate')
            ->set('name', $longName)
            ->set('type', PayrollComponentType::Deduction->value)
            ->set('calculationMethod', PayrollCalculationMethod::ManualMonthlyAmount->value)
            ->call('save')
            ->assertHasNoErrors();
    }

    $codes = PayrollComponent::query()->orderBy('id')->pluck('code')->all();

    expect($codes[0])->toBe('TRANSPORT_01')
        ->and($codes[1])->toBe('TRANSPORT_01_2')
        ->and($codes[2])->toBe('KOMPONEN')
        ->and(strlen($codes[3]))->toBeLessThanOrEqual(50)
        ->and(strlen($codes[4]))->toBeLessThanOrEqual(50)
        ->and($codes[3])->not->toBe($codes[4]);
});

it('keeps the code immutable when the name changes', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create([
        'code' => 'GAJI_POKOK',
        'name' => 'Gaji Pokok',
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('edit', $component->id)
        ->assertSet('code', 'GAJI_POKOK')
        ->assertSeeHtml('data-testid="payroll-component-code"')
        ->set('name', 'Gaji Pokok Baru')
        ->call('save')
        ->assertHasNoErrors();

    expect($component->refresh()->name)->toBe('Gaji Pokok Baru')
        ->and($component->code)->toBe('GAJI_POKOK');
});

it('edits an unused component including its type and calculation method', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create([
        'name' => 'Tunjangan Lama',
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'is_active' => true,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('edit', $component->id)
        ->assertSet('usageLocked', false)
        ->set('name', 'Potongan Baru')
        ->set('type', PayrollComponentType::Deduction->value)
        ->set('calculationMethod', PayrollCalculationMethod::ManualQuantityXRate->value)
        ->set('tuCanInputQuantity', true)
        ->set('isActive', false)
        ->call('save')
        ->assertHasNoErrors();

    $component->refresh();

    expect($component->name)->toBe('Potongan Baru')
        ->and($component->type)->toBe(PayrollComponentType::Deduction)
        ->and($component->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and($component->tu_can_input_quantity)->toBeTrue()
        ->and($component->is_active)->toBeFalse();
});

it('rejects invalid types methods and required fields', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);

    $component->call('openCreate')
        ->set('name', '')
        ->set('type', '')
        ->set('calculationMethod', '')
        ->call('save')
        ->assertHasErrors(['name' => 'required', 'type' => 'required', 'calculationMethod' => 'required'])
        ->assertSet('isFormOpen', true);

    $component->call('openCreate')
        ->set('name', 'Komponen Invalid')
        ->set('type', 'invalid')
        ->set('calculationMethod', 'invalid')
        ->call('save')
        ->assertHasErrors(['type', 'calculationMethod']);

    expect(PayrollComponent::query()->count())->toBe(0);
});

it('allows TU input for Nominal Manual and quantity methods but rejects fixed monthly', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);

    $component->call('openCreate')
        ->set('name', 'Bonus Manual')
        ->set('type', PayrollComponentType::Earning->value)
        ->set('calculationMethod', PayrollCalculationMethod::ManualMonthlyAmount->value)
        ->set('tuCanInputQuantity', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isFormOpen', false);

    expect(PayrollComponent::query()->sole()->tu_can_input_quantity)->toBeTrue();

    $component->call('openCreate')
        ->set('calculationMethod', PayrollCalculationMethod::ManualQuantityXRate->value)
        ->set('tuCanInputQuantity', true)
        ->assertSet('tuCanInputQuantity', true)
        ->set('calculationMethod', PayrollCalculationMethod::FixedMonthly->value)
        ->assertSet('tuCanInputQuantity', false);

    $component->call('openCreate')
        ->set('name', 'Nominal Tetap Tidak Valid')
        ->set('type', PayrollComponentType::Earning->value)
        ->set('calculationMethod', PayrollCalculationMethod::FixedMonthly->value)
        ->set('tuCanInputQuantity', true)
        ->call('save')
        ->assertHasErrors(['tuCanInputQuantity']);

    $component->call('openCreate')
        ->set('name', 'Premi Kehadiran')
        ->set('type', PayrollComponentType::Earning->value)
        ->set('calculationMethod', PayrollCalculationMethod::AttendanceQuantityXRate->value)
        ->set('tuCanInputQuantity', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(PayrollComponent::query()->count())->toBe(2)
        ->and(PayrollComponent::query()->where('calculation_method', PayrollCalculationMethod::AttendanceQuantityXRate)->sole()->tu_can_input_quantity)->toBeTrue();
});

it('edits type and method for a used component and normalizes configuration fields', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create([
        'name' => 'Gaji Pokok',
        'type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'is_active' => true,
    ]);

    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
        'rate' => '12500.00',
        'fixed_amount' => 100000,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('edit', $component->id)
        ->set('name', 'Gaji Pokok Baru')
        ->set('type', PayrollComponentType::Deduction->value)
        ->set('calculationMethod', PayrollCalculationMethod::ManualQuantityXRate->value)
        ->set('tuCanInputQuantity', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isFormOpen', false);

    $component->refresh();

    expect($component->name)->toBe('Gaji Pokok Baru')
        ->and($component->type)->toBe(PayrollComponentType::Deduction)
        ->and($component->calculation_method)->toBe(PayrollCalculationMethod::ManualQuantityXRate)
        ->and($component->tu_can_input_quantity)->toBeTrue()
        ->and($component->sort_order)->toBe(1)
        ->and($configuration->fresh()->rate)->toBe('12500.00')
        ->and($configuration->fresh()->fixed_amount)->toBeNull();
});

it('clears rates without converting them when a quantity method becomes monthly', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create([
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'tu_can_input_quantity' => true,
    ]);

    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
        'rate' => '15000.00',
        'fixed_amount' => 100000,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('edit', $component->id)
        ->set('calculationMethod', PayrollCalculationMethod::ManualMonthlyAmount->value)
        ->set('tuCanInputQuantity', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($configuration->fresh()->rate)->toBeNull()
        ->and($configuration->fresh()->fixed_amount)->toBe('100000.00');
});

it('deletes only unreferenced components through confirmation', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();

    $livewire = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);

    $livewire->call('openDeleteConfirmation', $component->id)
        ->assertSet('isDeleteConfirmationOpen', true)
        ->assertSet('deletingEmployeeConfigurationCount', 0)
        ->assertSet('deletingPayrollItemCount', 0)
        ->assertSee('Hapus Komponen Gaji?')
        ->assertSee('Dampak Penghapusan')
        ->assertSee('Komponen akan dihapus secara permanen.')
        ->call('closeDeleteConfirmation')
        ->assertSet('isDeleteConfirmationOpen', false)
        ->call('openDeleteConfirmation', $component->id)
        ->call('deleteComponent')
        ->assertHasNoErrors()
        ->assertSet('isDeleteConfirmationOpen', false);

    expect(PayrollComponent::query()->whereKey($component->id)->exists())->toBeFalse();
});

it('deletes related employee configurations while preserving unrelated configurations', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $otherComponent = PayrollComponent::factory()->create();
    $firstEmployee = Employee::factory()->create();
    $secondEmployee = Employee::factory()->create();
    $firstRelatedConfiguration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $firstEmployee->id,
        'payroll_component_id' => $component->id,
    ]);
    $secondRelatedConfiguration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $secondEmployee->id,
        'payroll_component_id' => $component->id,
    ]);
    $sameEmployeeUnrelatedConfiguration = EmployeePayrollComponent::factory()->create([
        'employee_id' => $firstEmployee->id,
        'payroll_component_id' => $otherComponent->id,
    ]);
    $otherEmployeeUnrelatedConfiguration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $otherComponent->id,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id)
        ->assertSet('deletingEmployeeConfigurationCount', 2)
        ->assertSet('deletingPayrollItemCount', 0)
        ->assertSee('2 konfigurasi pegawai terkait akan dihapus')
        ->call('deleteComponent')
        ->assertHasNoErrors()
        ->assertSet('isDeleteConfirmationOpen', false);

    expect(PayrollComponent::query()->whereKey($component->id)->exists())->toBeFalse()
        ->and(EmployeePayrollComponent::query()->whereKey($firstRelatedConfiguration->id)->exists())->toBeFalse()
        ->and(EmployeePayrollComponent::query()->whereKey($secondRelatedConfiguration->id)->exists())->toBeFalse()
        ->and(EmployeePayrollComponent::query()->whereKey($sameEmployeeUnrelatedConfiguration->id)->exists())->toBeTrue()
        ->and(EmployeePayrollComponent::query()->whereKey($otherEmployeeUnrelatedConfiguration->id)->exists())->toBeTrue()
        ->and(PayrollComponent::query()->whereKey($otherComponent->id)->exists())->toBeTrue();
});

it('blocks deletion when any payroll transaction references the component', function (PayrollStatus $status, PayrollPaymentStatus $paymentStatus) {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $payroll = Payroll::factory()->create([
        'status' => $status,
        'payment_status' => $paymentStatus,
    ]);
    PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => $component->id,
    ]);
    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id)
        ->assertSet('deletingEmployeeConfigurationCount', 1)
        ->assertSet('deletingPayrollItemCount', 1)
        ->assertSee('masih digunakan dalam transaksi payroll')
        ->assertSeeHtml('disabled')
        ->call('deleteComponent')
        ->assertHasErrors(['deletion'])
        ->assertSet('isDeleteConfirmationOpen', true);

    expect(PayrollComponent::query()->whereKey($component->id)->exists())->toBeTrue()
        ->and(EmployeePayrollComponent::query()->whereKey($configuration->id)->exists())->toBeTrue()
        ->and(PayrollItem::query()->where('payroll_component_id', $component->id)->exists())->toBeTrue();
})->with([
    'draft' => [PayrollStatus::Draft, PayrollPaymentStatus::Unpaid],
    'final' => [PayrollStatus::Final, PayrollPaymentStatus::Unpaid],
    'paid' => [PayrollStatus::Draft, PayrollPaymentStatus::Paid],
]);

it('cancels deletion without changing the component or its configurations', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id)
        ->assertSet('deletingEmployeeConfigurationCount', 1)
        ->call('closeDeleteConfirmation')
        ->assertSet('isDeleteConfirmationOpen', false)
        ->assertSet('deletingEmployeeConfigurationCount', 0)
        ->assertSet('deletingPayrollItemCount', 0);

    expect($component->fresh())->toBeInstanceOf(PayrollComponent::class)
        ->and($configuration->fresh())->toBeInstanceOf(EmployeePayrollComponent::class);
});

it('requires renewed confirmation when reference identities change after the dialog opens', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $originalConfiguration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);
    $livewire = Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id)
        ->assertSet('deletingEmployeeConfigurationCount', 1);

    $originalConfiguration->delete();
    $replacementConfiguration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);

    $livewire->call('deleteComponent')
        ->assertHasErrors(['deletion'])
        ->assertSee('Referensi komponen telah berubah')
        ->assertSet('deletingEmployeeConfigurationCount', 1)
        ->assertSet('isDeleteConfirmationOpen', true);

    expect($component->fresh())->toBeInstanceOf(PayrollComponent::class)
        ->and($replacementConfiguration->fresh())->toBeInstanceOf(EmployeePayrollComponent::class);

    $livewire->call('deleteComponent')
        ->assertHasNoErrors()
        ->assertSet('isDeleteConfirmationOpen', false);

    expect($component->fresh())->toBeNull()
        ->and($replacementConfiguration->fresh())->toBeNull();
});

it('refreshes the dialog and blocks deletion when a payroll reference is added after opening', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);
    $livewire = Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id)
        ->assertSet('deletingPayrollItemCount', 0);
    $payroll = Payroll::factory()->create();
    $payrollItem = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => $component->id,
    ]);

    $livewire->call('deleteComponent')
        ->assertHasErrors(['deletion'])
        ->assertSee('Referensi komponen telah berubah')
        ->assertSet('deletingPayrollItemCount', 1)
        ->assertSet('isDeleteConfirmationOpen', true)
        ->call('deleteComponent')
        ->assertHasErrors(['deletion'])
        ->assertSee('tidak dapat dihapus');

    expect($component->fresh())->toBeInstanceOf(PayrollComponent::class)
        ->and($configuration->fresh())->toBeInstanceOf(EmployeePayrollComponent::class)
        ->and($payrollItem->fresh())->toBeInstanceOf(PayrollItem::class);
});

it('rolls back configuration deletion when deleting the master fails', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();
    $configuration = EmployeePayrollComponent::factory()->create([
        'payroll_component_id' => $component->id,
    ]);
    $eventName = 'eloquent.deleting: '.PayrollComponent::class;
    Event::listen($eventName, function (): never {
        throw new RuntimeException('Simulated master deletion failure.');
    });
    $livewire = Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openDeleteConfirmation', $component->id);

    try {
        expect(fn () => $livewire->call('deleteComponent'))
            ->toThrow(RuntimeException::class, 'Simulated master deletion failure.');
    } finally {
        Event::forget($eventName);
    }

    expect($component->fresh())->toBeInstanceOf(PayrollComponent::class)
        ->and($configuration->fresh())->toBeInstanceOf(EmployeePayrollComponent::class);
});

it('keeps the foreign key restriction as final protection for payroll transactions', function () {
    $component = PayrollComponent::factory()->create();
    PayrollItem::factory()->create(['payroll_component_id' => $component->id]);

    expect(fn () => PayrollComponent::query()->whereKey($component->id)->delete())
        ->toThrow(QueryException::class);

    expect($component->fresh())->toBeInstanceOf(PayrollComponent::class);
});

it('moves to the previous page after deleting the only row on the last page', function () {
    $actor = User::factory()->adminPayroll()->create();
    $oldestComponent = PayrollComponent::factory()->create([
        'name' => 'Komponen Terlama',
        'is_active' => true,
        'created_at' => now()->subDay(),
    ]);
    PayrollComponent::factory()->count(10)->create([
        'is_active' => true,
        'created_at' => now(),
    ]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->set('statusFilter', 'active')
        ->call('setPage', 2)
        ->assertSet('paginators.page', 2)
        ->call('openDeleteConfirmation', $oldestComponent->id)
        ->call('deleteComponent')
        ->assertHasNoErrors()
        ->assertSet('paginators.page', 1)
        ->assertSet('statusFilter', 'active');

    expect($oldestComponent->fresh())->toBeNull();
});

it('renders only edit and delete actions in the master table', function () {
    $actor = User::factory()->adminPayroll()->create();
    $component = PayrollComponent::factory()->create();

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->assertSeeHtml('data-testid="payroll-component-edit-'.$component->id.'"')
        ->assertSeeHtml('data-testid="payroll-component-delete-'.$component->id.'"')
        ->assertDontSeeHtml('data-testid="payroll-component-status-action-'.$component->id.'"');
});

it('searches by name and code and filters by type and status', function () {
    $actor = User::factory()->adminPayroll()->create();
    PayrollComponent::factory()->create([
        'name' => 'Gaji Lama',
        'code' => 'GAJI_LAMA',
        'type' => PayrollComponentType::Earning,
        'is_active' => true,
    ]);
    PayrollComponent::factory()->create([
        'name' => 'Potongan Baru',
        'code' => 'POTONGAN_BARU',
        'type' => PayrollComponentType::Deduction,
        'is_active' => false,
    ]);

    $component = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);

    $component->set('search', 'POTONGAN_BARU')
        ->assertSee('Potongan Baru')
        ->assertDontSee('Gaji Lama');

    $component->set('search', 'Gaji')
        ->assertSee('Gaji Lama')
        ->assertDontSee('Potongan Baru');

    $component->set('search', '')
        ->set('typeFilter', PayrollComponentType::Deduction->value)
        ->assertSee('Potongan Baru')
        ->assertDontSee('Gaji Lama');

    $component->set('typeFilter', '')
        ->set('statusFilter', 'active')
        ->assertSee('Gaji Lama')
        ->assertDontSee('Potongan Baru');

    $component->set('statusFilter', 'inactive')
        ->assertSee('Potongan Baru')
        ->assertDontSee('Gaji Lama');
});

it('orders components by the configured global order and paginates ten per page', function () {
    $actor = User::factory()->adminPayroll()->create();
    $oldest = PayrollComponent::factory()->create(['name' => 'Komponen Tertua', 'sort_order' => 1]);

    $components = [];

    for ($index = 1; $index <= 11; $index++) {
        $components[] = PayrollComponent::factory()->create(['name' => 'Komponen '.$index, 'sort_order' => $index + 1]);
    }

    $newestInactive = PayrollComponent::factory()->create([
        'name' => 'Komponen Nonaktif Terbaru',
        'is_active' => false,
        'sort_order' => 13,
    ]);
    $livewire = Livewire::actingAs($actor)->test(PayrollComponentManagement::class);
    $firstPage = $livewire->viewData('components');

    expect($firstPage->first()->id)->toBe($oldest->id)
        ->and($firstPage->count())->toBe(10)
        ->and($firstPage->firstItem())->toBe(1)
        ->and($firstPage->pluck('id'))->not->toContain($newestInactive->id);

    $livewire->call('setPage', 2);
    $secondPage = $livewire->viewData('components');

    expect($secondPage->count())->toBe(3)
        ->and($secondPage->firstItem())->toBe(11)
        ->and($secondPage->last()->id)->toBe($newestInactive->id);

    $livewire->set('search', 'Komponen 1');

    expect($livewire->viewData('components')->currentPage())->toBe(1);
});

it('reorders both groups densely and synchronizes only draft unpaid snapshots', function () {
    $actor = payroll04ComponentUser(User::ROLE_ADMIN_PAYROLL);
    $earningA = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 1]);
    $earningB = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 2, 'is_active' => false]);
    $deductionA = PayrollComponent::factory()->create(['type' => PayrollComponentType::Deduction, 'sort_order' => 3]);
    $deductionB = PayrollComponent::factory()->create(['type' => PayrollComponentType::Deduction, 'sort_order' => 4]);
    $draft = Payroll::factory()->create(['status' => PayrollStatus::Draft, 'payment_status' => PayrollPaymentStatus::Unpaid]);
    $final = Payroll::factory()->create(['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Unpaid]);
    $paid = Payroll::factory()->create(['status' => PayrollStatus::Final, 'payment_status' => PayrollPaymentStatus::Paid]);
    $components = [$earningA, $earningB, $deductionA, $deductionB];
    $draftItems = collect();
    $finalItems = collect();
    $paidItems = collect();

    foreach ($components as $component) {
        $attributes = [
            'payroll_component_id' => $component->id,
            'component_name' => 'Snapshot '.$component->id,
            'component_type' => $component->type,
            'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
            'sort_order' => $component->sort_order,
            'quantity' => '2.00',
            'rate' => '125.00',
            'amount' => '250.00',
        ];
        $draftItems->push(PayrollItem::factory()->create(['payroll_id' => $draft->id, ...$attributes]));
        $finalItems->push(PayrollItem::factory()->create(['payroll_id' => $final->id, ...$attributes]));
        $paidItems->push(PayrollItem::factory()->create(['payroll_id' => $paid->id, ...$attributes]));
    }

    $financialBefore = $draftItems->mapWithKeys(fn (PayrollItem $item): array => [$item->id => $item->only([
        'component_name',
        'component_type',
        'calculation_method',
        'quantity',
        'rate',
        'amount',
    ])]);
    $service = app(PayrollComponentOrderService::class);
    $state = $service->modalState($actor);

    $service->reorder(
        $actor,
        [$earningB->id, $earningA->id],
        [$deductionB->id, $deductionA->id],
        $state['version'],
    );

    expect(PayrollComponent::query()->orderBy('sort_order')->pluck('id')->all())
        ->toBe([$earningB->id, $earningA->id, $deductionB->id, $deductionA->id])
        ->and($earningB->fresh()->is_active)->toBeFalse()
        ->and($draftItems->map(fn (PayrollItem $item): int => $item->fresh()->sort_order)->all())->toBe([2, 1, 4, 3])
        ->and($finalItems->map(fn (PayrollItem $item): int => $item->fresh()->sort_order)->all())->toBe([1, 2, 3, 4])
        ->and($paidItems->map(fn (PayrollItem $item): int => $item->fresh()->sort_order)->all())->toBe([1, 2, 3, 4]);

    foreach ($draftItems as $item) {
        expect($item->fresh()->only(array_keys($financialBefore[$item->id])))->toBe($financialBefore[$item->id]);
    }
});

it('rejects invalid cross-group missing duplicate and stale order submissions', function () {
    $actor = payroll04ComponentUser(User::ROLE_ADMIN_PAYROLL);
    $earning = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 1]);
    $deduction = PayrollComponent::factory()->create(['type' => PayrollComponentType::Deduction, 'sort_order' => 2]);
    $service = app(PayrollComponentOrderService::class);
    $state = $service->modalState($actor);

    expect(fn () => $service->reorder($actor, [$earning->id, $earning->id], [$deduction->id], $state['version']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->reorder($actor, [$deduction->id], [$earning->id], $state['version']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->reorder($actor, [], [$deduction->id], $state['version']))
        ->toThrow(ValidationException::class);

    $earning->update(['name' => 'Berubah bersamaan']);

    expect(fn () => $service->reorder($actor, [$earning->id], [$deduction->id], $state['version']))
        ->toThrow(ValidationException::class, 'telah berubah');
});

it('appends new components and components moved to another type at the end of their group', function () {
    $actor = payroll04ComponentUser(User::ROLE_ADMIN_PAYROLL);
    $earning = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 1]);
    $deduction = PayrollComponent::factory()->create(['type' => PayrollComponentType::Deduction, 'sort_order' => 2]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openCreate')
        ->set('name', 'Pendapatan Baru')
        ->set('type', PayrollComponentType::Earning->value)
        ->set('calculationMethod', PayrollCalculationMethod::FixedMonthly->value)
        ->call('save')
        ->assertHasNoErrors();

    $newEarning = PayrollComponent::query()->where('name', 'Pendapatan Baru')->firstOrFail();

    expect([$earning->fresh()->sort_order, $newEarning->sort_order, $deduction->fresh()->sort_order])->toBe([1, 2, 3]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('edit', $earning->id)
        ->set('type', PayrollComponentType::Deduction->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($newEarning->fresh()->sort_order)->toBe(1)
        ->and($deduction->fresh()->sort_order)->toBe(2)
        ->and($earning->fresh()->sort_order)->toBe(3);
});

it('opens and cancels the order modal without persisting local changes', function () {
    $actor = payroll04ComponentUser(User::ROLE_ADMIN_PAYROLL);
    $first = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 1]);
    $second = PayrollComponent::factory()->create(['type' => PayrollComponentType::Earning, 'sort_order' => 2, 'is_active' => false]);

    Livewire::actingAs($actor)
        ->test(PayrollComponentManagement::class)
        ->call('openOrderModal')
        ->assertSet('isOrderModalOpen', true)
        ->assertSee('Atur Urutan Komponen Gaji')
        ->assertSee('Nonaktif')
        ->call('closeOrderModal')
        ->assertSet('isOrderModalOpen', false);

    expect([$first->fresh()->sort_order, $second->fresh()->sort_order])->toBe([1, 2]);
});

it('renders the collapsible payroll sidebar with its persisted state key', function () {
    $actor = User::factory()->adminPayroll()->create();

    $this->actingAs($actor)
        ->get(route('payroll-components.index'))
        ->assertOk()
        ->assertSeeHtml("x-data=\"sidebarMenu('payroll', true)\"")
        ->assertSee('id="nav-payroll-panel"', false)
        ->assertSee('x-show="payrollOpen"', false);

    expect(file_get_contents(resource_path('js/app.js')))
        ->toContain("payroll: 'sidebar.payroll.open'");
});

it('shows payroll navigation according to role without exposing component management to TU', function (string $role, bool $menuVisible, bool $masterVisible) {
    $user = payroll04ComponentUser($role, $role === User::ROLE_TU_UNIT
        ? ['school_level' => SchoolLevel::SD]
        : []);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    $response = $this->actingAs($user)
        ->get(payroll04ComponentLandingRoute($role))
        ->assertOk();

    if ($menuVisible) {
        $response->assertSee('id="nav-payroll-toggle"', false);
    } else {
        $response->assertDontSee('id="nav-payroll-toggle"', false);
    }

    if ($masterVisible) {
        $response->assertSee('href="'.route('payroll-components.index').'"', false)
            ->assertSee('Master Komponen Gaji');
    } else {
        $response->assertDontSee('href="'.route('payroll-components.index').'"', false)
            ->assertDontSee('Master Komponen Gaji');
    }
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true, true],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, true, true],
    'admin' => [User::ROLE_ADMIN, false, false],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false, false],
    'TU Unit' => [User::ROLE_TU_UNIT, true, false],
    'employee' => [User::ROLE_EMPLOYEE, false, false],
]);
