<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\SchoolUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-14 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function monthlyPayrollUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));
}

function monthlyPayrollEmployee(?SchoolUnit $unit = null, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));

    if ($unit !== null) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2025-01-01',
            'effective_until' => null,
            'is_primary' => true,
        ]);
    }

    return $employee;
}

function monthlyPayrollRecord(array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '100.00',
        'total_deductions' => '0.00',
        'net_amount' => '100.00',
    ], $overrides));
}

it('allows only Super Admin and Admin Payroll to access the monthly payroll page', function (string $role, string $expected) {
    $actor = monthlyPayrollUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $actor->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    $response = $this->actingAs($actor)->get(route('monthly-payroll.index'));

    match ($expected) {
        'ok' => $response->assertOk()->assertSee('Penggajian Bulanan'),
        'forbidden' => $response->assertForbidden(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'forbidden'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, 'forbidden'],
    'TU unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
]);

it('protects the Livewire component and shows the payroll sidebar link to allowed roles', function () {
    Livewire::actingAs(monthlyPayrollUser(User::ROLE_ADMIN))
        ->test(MonthlyPayrollManagement::class)
        ->assertForbidden();

    $response = $this->actingAs(monthlyPayrollUser(User::ROLE_ADMIN_PAYROLL))
        ->get(route('monthly-payroll.index'))
        ->assertOk()
        ->assertSee('href="'.route('monthly-payroll.index').'"', false)
        ->assertSee('Penggajian Bulanan');

    expect(substr_count($response->getContent(), 'Penggajian Bulanan'))->toBeGreaterThanOrEqual(2);
});

it('generates all units for the selected month and year and reports the result', function () {
    $firstUnit = SchoolUnit::factory()->create(['name' => 'Unit Pertama']);
    $secondUnit = SchoolUnit::factory()->create(['name' => 'Unit Kedua']);
    $first = monthlyPayrollEmployee($firstUnit, ['name' => 'Pegawai Tanpa Rekening']);
    $second = monthlyPayrollEmployee($secondUnit);
    $withoutUnit = monthlyPayrollEmployee(null, ['name' => 'Pegawai Tanpa Unit']);
    EmployeeBankAccount::factory()->create(['employee_id' => $second->id, 'is_active' => true]);

    Livewire::actingAs(monthlyPayrollUser())
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 11)
        ->set('year', 2026)
        ->set('search', 'Filter tidak membatasi generate')
        ->set('payrollStatusFilter', PayrollStatus::Final->value)
        ->set('paymentStatusFilter', PayrollPaymentStatus::Paid->value)
        ->call('openGenerateConfirmation')
        ->assertSet('isGenerateConfirmationOpen', true)
        ->assertSee('Generate penggajian November 2026 untuk seluruh unit?')
        ->call('generatePayroll')
        ->assertHasNoErrors()
        ->assertSet('generateResult.candidate_count', 3)
        ->assertSet('generateResult.created_count', 2)
        ->assertSet('generateResult.skipped_count', 1)
        ->assertSet('generateResult.employees_without_bank_account.0.employee_id', $first->id)
        ->assertSee('Generate Gaji selesai.')
        ->assertSee('Pegawai Tanpa Unit')
        ->assertSee('Unit Utama tidak tersedia')
        ->assertSee('Pegawai Tanpa Rekening');

    expect(Payroll::query()->where('period_year', 2026)->where('period_month', 11)->count())->toBe(2)
        ->and(Payroll::query()->where('employee_id', $first->id)->firstOrFail()->period_start_date->toDateString())->toBe('2026-10-26')
        ->and(Payroll::query()->where('employee_id', $second->id)->firstOrFail()->period_end_date->toDateString())->toBe('2026-11-25')
        ->and(Payroll::query()->where('employee_id', $withoutUnit->id)->exists())->toBeFalse();
});

it('generates only the selected unit and repeated generation does not duplicate payroll', function () {
    $selectedUnit = SchoolUnit::factory()->create(['name' => 'Unit Dipilih']);
    $otherUnit = SchoolUnit::factory()->create(['name' => 'Unit Lain']);
    $selectedEmployee = monthlyPayrollEmployee($selectedUnit);
    $otherEmployee = monthlyPayrollEmployee($otherUnit);
    $actor = monthlyPayrollUser(User::ROLE_ADMIN_PAYROLL);
    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->set('unitFilter', (string) $selectedUnit->id)
        ->call('openGenerateConfirmation')
        ->assertSee('Unit Dipilih')
        ->call('generatePayroll')
        ->assertSet('generateResult.created_count', 1)
        ->assertSet('generateResult.existing_count', 0);

    $component->call('openGenerateConfirmation')
        ->call('generatePayroll')
        ->assertSet('generateResult.created_count', 0)
        ->assertSet('generateResult.existing_count', 1);

    expect(Payroll::query()->where('employee_id', $selectedEmployee->id)->count())->toBe(1)
        ->and(Payroll::query()->where('employee_id', $otherEmployee->id)->exists())->toBeFalse();
});

it('filters payroll by period unit statuses name and employee number', function () {
    $firstUnit = SchoolUnit::factory()->create(['name' => 'Unit Filter A']);
    $secondUnit = SchoolUnit::factory()->create(['name' => 'Unit Filter B']);
    monthlyPayrollRecord([
        'primary_unit_id' => $firstUnit->id,
        'primary_unit_code' => $firstUnit->code,
        'primary_unit_name' => $firstUnit->name,
        'employee_name' => 'Nama Dicari',
        'employee_number' => 'NIP-CARI-01',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
    ]);
    monthlyPayrollRecord([
        'primary_unit_id' => $secondUnit->id,
        'primary_unit_code' => $secondUnit->code,
        'primary_unit_name' => $secondUnit->name,
        'employee_name' => 'Pegawai Lain',
        'employee_number' => 'NIP-LAIN-02',
    ]);
    monthlyPayrollRecord([
        'period_year' => 2026,
        'period_month' => 11,
        'period_start_date' => '2026-10-26',
        'period_end_date' => '2026-11-25',
        'employee_name' => 'Periode November',
    ]);

    $test = Livewire::actingAs(monthlyPayrollUser())
        ->test(MonthlyPayrollManagement::class)
        ->assertSee('Nama Dicari')
        ->assertSee('Pegawai Lain')
        ->assertDontSee('Periode November')
        ->set('unitFilter', (string) $firstUnit->id)
        ->assertSee('Nama Dicari')
        ->assertDontSee('Pegawai Lain')
        ->set('payrollStatusFilter', PayrollStatus::Final->value)
        ->set('paymentStatusFilter', PayrollPaymentStatus::Paid->value)
        ->assertSee('Nama Dicari')
        ->set('search', 'NIP-CARI-01')
        ->assertSee('Nama Dicari')
        ->set('search', 'Nama Dicari')
        ->assertSee('NIP-CARI-01');

    $test->set('unitFilter', '')
        ->set('payrollStatusFilter', '')
        ->set('paymentStatusFilter', '')
        ->set('search', '')
        ->set('month', 11)
        ->assertSee('Periode November')
        ->assertDontSee('Nama Dicari');
});

it('calculates summary over the full filtered result independently of pagination', function () {
    $unit = SchoolUnit::factory()->create();

    foreach (range(1, 12) as $index) {
        monthlyPayrollRecord([
            'primary_unit_id' => $unit->id,
            'primary_unit_code' => $unit->code,
            'primary_unit_name' => $unit->name,
            'employee_name' => 'Pegawai Summary '.$index,
            'status' => $index <= 6 ? PayrollStatus::Draft : PayrollStatus::Final,
            'payment_status' => $index <= 4 ? PayrollPaymentStatus::Paid : PayrollPaymentStatus::Unpaid,
            'net_amount' => '100.00',
        ]);
    }

    $test = Livewire::actingAs(monthlyPayrollUser())
        ->test(MonthlyPayrollManagement::class)
        ->assertSeeHtml('data-testid="summary-total-employees" data-value="12"')
        ->assertSeeHtml('data-testid="summary-total-net" data-value="1200"')
        ->assertSee('Rp 1.200')
        ->assertSeeHtml('>Rp 0</td>')
        ->assertDontSee('Rp 0,00')
        ->assertSeeHtml('data-testid="summary-draft-count" data-value="6"')
        ->assertSeeHtml('data-testid="summary-paid-count" data-value="4"');

    expect(substr_count($test->html(), 'wire:key="monthly-payroll-'))->toBe(10);

    $test->call('setPage', 2)
        ->assertSeeHtml('>11</td>')
        ->assertSeeHtml('>12</td>');

    $test->set('paymentStatusFilter', PayrollPaymentStatus::Paid->value)
        ->assertSet('paginators.page', 1)
        ->assertSeeHtml('data-testid="summary-total-employees" data-value="4"')
        ->assertSeeHtml('data-testid="summary-draft-count" data-value="4"')
        ->assertSeeHtml('data-testid="summary-paid-count" data-value="4"')
        ->assertSee('Rp 400');
});

it('renders historical employee and unit snapshots instead of current master values', function () {
    $employee = Employee::factory()->create(['name' => 'Nama Master Baru', 'employee_number' => 'NIP-BARU']);
    $unit = SchoolUnit::factory()->create(['name' => 'Unit Master Baru', 'code' => 'UNIT-BARU']);
    monthlyPayrollRecord([
        'employee_id' => $employee->id,
        'primary_unit_id' => $unit->id,
        'employee_name' => 'Nama Snapshot Lama',
        'employee_number' => 'NIP-SNAPSHOT',
        'primary_unit_name' => 'Unit Snapshot Lama',
        'primary_unit_code' => 'UNIT-SNAPSHOT',
        'total_earnings' => '2500000.00',
        'total_deductions' => '1500.50',
        'net_amount' => '2498499.50',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
    ]);

    Livewire::actingAs(monthlyPayrollUser())
        ->test(MonthlyPayrollManagement::class)
        ->assertSee('Nama Snapshot Lama')
        ->assertSee('NIP-SNAPSHOT')
        ->assertSee('Unit Snapshot Lama')
        ->assertDontSee('UNIT-SNAPSHOT')
        ->assertSee('Rp 2.500.000')
        ->assertSee('Rp 1.500,5')
        ->assertSee('Rp 2.498.499,5')
        ->assertSee('Final')
        ->assertSee('Sudah Dibayar')
        ->assertDontSee('Nama Master Baru')
        ->assertDontSee('NIP-BARU');
});

it('shows distinct empty states for an empty period and empty filters', function () {
    $actor = monthlyPayrollUser();

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->assertSee('Belum ada penggajian pada periode ini.')
        ->assertSee('Generate Gaji');

    monthlyPayrollRecord(['employee_name' => 'Payroll Tersedia']);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('search', 'Tidak Ditemukan')
        ->assertSee('Tidak ada penggajian yang sesuai filter.')
        ->assertDontSee('Belum ada penggajian pada periode ini.');
});

it('keeps selection state consistent for clear-then-reselect sequence with explicit selection events', function () {
    $admin = monthlyPayrollUser();
    $unit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP']);
    $employee = monthlyPayrollEmployee($unit, ['name' => 'Arif', 'employee_number' => 'EMP-ARIF']);
    $payroll = monthlyPayrollRecord([
        'employee_id' => $employee->id,
        'employee_name' => 'Arif',
        'employee_number' => 'EMP-ARIF',
        'primary_unit_id' => $unit->id,
        'primary_unit_name' => 'SMP',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '240000.00',
        'finalized_at' => now(),
        'finalized_by' => $admin->id,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026);

    $component
        ->call('setPayrollSelection', $payroll->id, true)
        ->assertSet('selectedPayrollIds', [$payroll->id])
        ->assertSet('allFilteredSelected', false);

    $component
        ->call('clearSelection')
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false);

    // Simulates an explicit unchecked event from a stale visual checkbox after clear.
    $component
        ->call('setPayrollSelection', $payroll->id, false)
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false);

    $component
        ->call('setPayrollSelection', $payroll->id, true)
        ->assertSet('selectedPayrollIds', [$payroll->id])
        ->call('setPayrollSelection', $payroll->id, false)
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false);
});

it('renders slip publication badges and enables the toolbar only for eligible selected payrolls', function () {
    $actor = monthlyPayrollUser();
    $draft = monthlyPayrollRecord(['employee_name' => 'Draft Slip']);
    $unpaid = monthlyPayrollRecord([
        'employee_name' => 'Final Unpaid Belum Terbit',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
    ]);
    $paid = monthlyPayrollRecord([
        'employee_name' => 'Final Paid Belum Terbit',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Paid,
    ]);
    $published = monthlyPayrollRecord([
        'employee_name' => 'Final Sudah Terbit',
        'status' => PayrollStatus::Final,
        'published_at' => now(),
        'published_by' => $actor->id,
    ]);

    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->assertSee('Terbitkan Slip')
        ->assertSeeHtml('data-testid="payroll-publication-status-'.$draft->id.'"')
        ->assertSeeHtml('data-testid="payroll-publication-status-'.$unpaid->id.'"')
        ->assertSee('Belum Terbit')
        ->assertSee('Terbit');

    expect($component->html())
        ->toMatch('/data-testid="payroll-publication-status-'.$draft->id.'"[\s\S]*?—[\s\S]*?<\/td>/')
        ->toMatch('/data-testid="payroll-publication-status-'.$unpaid->id.'"[\s\S]*?Belum Terbit[\s\S]*?<\/td>/')
        ->toMatch('/data-testid="payroll-publication-status-'.$paid->id.'"[\s\S]*?Belum Terbit[\s\S]*?<\/td>/')
        ->toMatch('/data-testid="payroll-publication-status-'.$published->id.'"[\s\S]*?>Terbit<[\s\S]*?<\/td>/');

    $component->call('setPayrollSelection', $draft->id, true)
        ->assertSeeHtml('data-testid="open-slip-publication" disabled');

    $component->call('setPayrollSelection', $unpaid->id, true)
        ->call('setPayrollSelection', $paid->id, true)
        ->call('setPayrollSelection', $published->id, true)
        ->assertDontSeeHtml('data-testid="open-slip-publication" disabled')
        ->assertSee('4 pegawai terpilih');
});

it('filters final payrolls by slip publication status and resets canonical selection', function () {
    $actor = monthlyPayrollUser();
    $draft = monthlyPayrollRecord(['employee_name' => 'Draft Tidak Masuk Filter']);
    $unpublished = monthlyPayrollRecord([
        'employee_name' => 'Filter Belum Terbit',
        'status' => PayrollStatus::Final,
        'net_amount' => '200.00',
    ]);
    $published = monthlyPayrollRecord([
        'employee_name' => 'Filter Sudah Terbit',
        'status' => PayrollStatus::Final,
        'published_at' => now(),
        'published_by' => $actor->id,
        'net_amount' => '300.00',
    ]);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->call('setPayrollSelection', $draft->id, true)
        ->set('publicationStatusFilter', 'unpublished')
        ->assertSet('selectedPayrollIds', [])
        ->assertSet('allFilteredSelected', false)
        ->assertSee('Filter Belum Terbit')
        ->assertDontSee('Filter Sudah Terbit')
        ->assertDontSee('Draft Tidak Masuk Filter')
        ->assertSeeHtml('data-testid="summary-total-employees" data-value="1"')
        ->assertSeeHtml('data-testid="summary-total-net" data-value="200"')
        ->set('publicationStatusFilter', 'published')
        ->assertSee('Filter Sudah Terbit')
        ->assertDontSee('Filter Belum Terbit')
        ->assertSeeHtml('data-testid="summary-total-employees" data-value="1"')
        ->call('setSelectCurrentPage', true)
        ->assertSet('selectedPayrollIds', [$published->id]);
});

it('keeps monthly payroll render select queries constant as table rows increase', function () {
    $actor = monthlyPayrollUser();
    monthlyPayrollRecord();
    Livewire::actingAs($actor)->test(MonthlyPayrollManagement::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($actor)->test(MonthlyPayrollManagement::class);
    $oneRowSelects = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select'))
        ->count();

    foreach (range(1, 9) as $index) {
        monthlyPayrollRecord(['employee_name' => 'Query Row '.$index]);
    }

    DB::flushQueryLog();
    Livewire::actingAs($actor)->test(MonthlyPayrollManagement::class);
    $tenRowQueries = DB::getQueryLog();
    DB::disableQueryLog();
    $tenRowSelects = collect($tenRowQueries)
        ->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select'))
        ->count();

    expect($tenRowSelects)->toBe($oneRowSelects)
        ->and(collect($tenRowQueries)->pluck('query')->implode(' '))->not->toContain('payroll_items');
});
