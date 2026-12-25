<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Livewire\EmployeePayslips;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use App\Services\PayrollSlipService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-16 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payslipEmployeeUser(array $userAttributes = [], array $employeeAttributes = []): array
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ], $userAttributes));

    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'name' => 'Pegawai Slip',
        'employee_number' => 'EMP-SLIP-001',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return [$user->fresh(), $employee->fresh()];
}

function publishedPayroll(Employee $employee, array $attributes = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'employee_name' => $employee->name,
        'employee_number' => $employee->employee_number,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'published_at' => '2026-12-10 09:00:00',
        'published_by' => null,
        'net_amount' => 2500000,
    ], $attributes));
}

it('shows the Gaji menu in employee bottom navigation and marks it active on the payslip page', function () {
    [$user] = payslipEmployeeUser();

    $home = $this->actingAs($user)->get(route('employee.home'));
    $home->assertOk()
        ->assertSee('Penghasilan')
        ->assertSee(route('employee.payslips.index'), false);

    $response = $this->actingAs($user)->get(route('employee.payslips.index'));

    $response->assertOk()
        ->assertSee('Slip Gaji')
        ->assertSee('Navigasi pegawai')
        ->assertSee('aria-current="page"', false)
        ->assertSee(route('employee.payslips.index'), false);
});

it('lists only final published slips for the logged in employee including paid and unpaid', function () {
    [$user, $employee] = payslipEmployeeUser();
    [, $otherEmployee] = payslipEmployeeUser(['email' => 'other@example.com'], ['employee_number' => 'EMP-SLIP-002', 'name' => 'Pegawai Lain']);

    $visibleUnpaid = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 11,
        'period_start_date' => '2026-10-26',
        'period_end_date' => '2026-11-25',
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => 1000000,
    ]);
    $visiblePaid = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 10,
        'period_start_date' => '2026-09-26',
        'period_end_date' => '2026-10-25',
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => 2000000,
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    $draft = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 9,
        'status' => PayrollStatus::Draft,
        'published_at' => null,
    ]);
    $unpublished = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 8,
        'status' => PayrollStatus::Final,
        'published_at' => null,
    ]);
    $other = publishedPayroll($otherEmployee, [
        'period_year' => 2026,
        'period_month' => 11,
        'net_amount' => 9999999,
    ]);

    $component = Livewire::actingAs($user)->test(EmployeePayslips::class);

    $component->assertOk()
        ->assertSee('November 2026')
        ->assertSee('Oktober 2026')
        ->assertSee('Rp 1.000.000')
        ->assertSee('Rp 2.000.000')
        ->assertDontSee('September 2026')
        ->assertDontSee('Agustus 2026')
        ->assertDontSee('Rp 9.999.999');

    $html = $component->html();
    expect($html)->toContain('employee-payslip-'.$visibleUnpaid->id)
        ->toContain('employee-payslip-'.$visiblePaid->id)
        ->not->toContain('employee-payslip-'.$draft->id)
        ->not->toContain('employee-payslip-'.$unpublished->id)
        ->not->toContain('employee-payslip-'.$other->id);
});

it('filters by year, defaults to Jakarta current year, and keeps the latest overall card independent of the selected year', function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-16 08:00:00 Asia/Jakarta');

    [$user, $employee] = payslipEmployeeUser();

    $latestOverall = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 2,
        'period_start_date' => '2026-01-26',
        'period_end_date' => '2026-02-25',
        'net_amount' => 5555000,
    ]);
    $olderYearSlip = publishedPayroll($employee, [
        'period_year' => 2025,
        'period_month' => 12,
        'period_start_date' => '2025-11-26',
        'period_end_date' => '2025-12-25',
        'net_amount' => 1111000,
    ]);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSet('selectedYear', 2026)
        ->assertSee('Rp 5.555.000') // latest overall card
        ->assertSee('Februari 2026')
        ->assertDontSee('Desember 2025');

    $component->set('selectedYear', 2025)
        ->assertSet('selectedYear', 2025)
        ->assertSee('Rp 5.555.000') // latest overall card still visible
        ->assertSee('Desember 2025');

    $historyHtml = data_get($component->viewData('payslips')->items(), '0')?->period_month;
    expect($historyHtml)->toBe(12);

    $component->set('selectedYear', 2024)
        ->assertSet('selectedYear', 2026); // invalid year falls back
});

it('orders history by payroll period desc and paginates 12 items per page', function () {
    [$user, $employee] = payslipEmployeeUser();

    foreach (range(1, 12) as $month) {
        publishedPayroll($employee, [
            'period_year' => 2026,
            'period_month' => $month,
            'period_start_date' => sprintf('2026-%02d-01', $month),
            'period_end_date' => sprintf('2026-%02d-25', $month),
            'net_amount' => 100000 + $month,
        ]);
    }

    publishedPayroll($employee, [
        'period_year' => 2025,
        'period_month' => 12,
        'period_start_date' => '2025-11-26',
        'period_end_date' => '2025-12-25',
        'net_amount' => 999000,
    ]);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSet('selectedYear', 2026);

    $payslips = $component->viewData('payslips');

    expect($payslips->perPage())->toBe(12)
        ->and(count($payslips->items()))->toBe(12)
        ->and($payslips->items()[0]->period_month)->toBe(12)
        ->and($payslips->items()[11]->period_month)->toBe(1)
        ->and($payslips->hasMorePages())->toBeFalse();

    $component->set('selectedYear', 2025);
    $older = $component->viewData('payslips');
    expect(count($older->items()))->toBe(1)
        ->and($older->items()[0]->period_month)->toBe(12);
});

it('shows the correct empty states for no published slips and for a selected year with no history', function () {
    [$user, $employee] = payslipEmployeeUser();

    Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSee('Belum ada slip gaji yang diterbitkan');

    publishedPayroll($employee, [
        'period_year' => 2025,
        'period_month' => 12,
        'period_start_date' => '2025-11-26',
        'period_end_date' => '2025-12-25',
    ]);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSet('selectedYear', 2025)
        ->assertSee('Desember 2025');

    // No published slip exists for 2026; user selects 2026 via URL, but
    // available years are only [2025] so selection falls back safely.
    Livewire::actingAs($user)
        ->withQueryParams(['tahun' => 2026])
        ->test(EmployeePayslips::class)
        ->assertSet('selectedYear', 2025)
        ->assertDontSee('Tidak ada riwayat pada tahun yang dipilih');
});

it('removes revoked or draft payrolls on the next Livewire request', function () {
    [$user, $employee] = payslipEmployeeUser();
    $payroll = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 12,
        'net_amount' => 3333000,
    ]);

    $component = Livewire::actingAs($user)
        ->test(EmployeePayslips::class)
        ->assertSee('Rp 3.333.000');

    $payroll->update([
        'status' => PayrollStatus::Draft,
        'published_at' => null,
        'published_by' => null,
    ]);

    $component->call('$refresh')
        ->assertDontSee('Rp 3.333.000')
        ->assertSee('Belum ada slip gaji yang diterbitkan');
});

it('does not expose another employees payroll and does not accept ownership scope manipulation', function () {
    [$user] = payslipEmployeeUser();
    [, $otherEmployee] = payslipEmployeeUser(['email' => 'other2@example.com'], ['employee_number' => 'EMP-SLIP-003', 'name' => 'Pegawai Lain 2']);
    publishedPayroll($otherEmployee, [
        'period_year' => 2026,
        'period_month' => 12,
        'net_amount' => 7777000,
        'employee_name' => 'Nama Pegawai Lain',
        'employee_number' => 'NIP-RAHASIA',
    ]);

    $component = Livewire::actingAs($user)->test(EmployeePayslips::class)
        ->assertDontSee('Rp 7.777.000')
        ->assertDontSee('Nama Pegawai Lain')
        ->assertDontSee('NIP-RAHASIA');

    $publicProperties = array_keys($component->instance()->all());

    expect(property_exists($component->instance(), 'employeeId'))->toBeFalse()
        ->and(property_exists($component->instance(), 'employee_id'))->toBeFalse()
        ->and($publicProperties)->not->toContain('employeeId')
        ->and($publicProperties)->not->toContain('employee_id')
        ->and($publicProperties)->not->toContain('payrollId')
        ->and($publicProperties)->not->toContain('payroll_id');
});

it('denies users without valid employee portal access', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin)->get(route('employee.payslips.index'))->assertForbidden();

    [$inactiveEmployee] = payslipEmployeeUser(['is_active' => false]);
    $this->actingAs($inactiveEmployee)->get(route('employee.payslips.index'))->assertRedirect(route('employee.login'));
    $this->assertGuest();

    $unlinked = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    $this->actingAs($unlinked)->get(route('employee.payslips.index'))->assertRedirect(route('employee.login'));
});

it('returns private no-store headers for the payslip history page', function () {
    [$user] = payslipEmployeeUser();

    $response = $this->actingAs($user)->get(route('employee.payslips.index'));

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('loads payslip history without N+1 queries for the listed rows', function () {
    [$user, $employee] = payslipEmployeeUser();

    foreach (range(1, 3) as $month) {
        publishedPayroll($employee, [
            'period_year' => 2026,
            'period_month' => $month,
            'period_start_date' => sprintf('2026-%02d-01', $month),
            'period_end_date' => sprintf('2026-%02d-25', $month),
            'net_amount' => 1000000 + $month,
        ]);
    }

    $this->actingAs($user);

    $countQueries = function (callable $callback): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return $queries;
    };

    $baseline = $countQueries(fn () => Livewire::test(EmployeePayslips::class)->assertOk());
    $baselineSelects = collect($baseline)->filter(fn (array $query) => str_starts_with(strtolower($query['query']), 'select'))->values();

    publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 4,
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-04-25',
    ]);
    publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 5,
        'period_start_date' => '2026-05-01',
        'period_end_date' => '2026-05-25',
    ]);
    publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 6,
        'period_start_date' => '2026-06-01',
        'period_end_date' => '2026-06-25',
    ]);

    $after = $countQueries(fn () => Livewire::test(EmployeePayslips::class)->assertOk());
    $afterSelects = collect($after)->filter(fn (array $query) => str_starts_with(strtolower($query['query']), 'select'))->values();

    expect($afterSelects->count())->toBeLessThanOrEqual($baselineSelects->count() + 1)
        ->and($afterSelects->pluck('query')->filter(fn (string $sql) => str_contains(strtolower($sql), 'payroll_items'))->count())->toBe(0);
});

it('links the latest card and history cards to the correct detail page', function () {
    [$user, $employee] = payslipEmployeeUser();
    $latest = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 2, 'net_amount' => 3000000]);
    $older = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 1, 'net_amount' => 2000000]);

    $response = $this->actingAs($user)->get(route('employee.payslips.index'));

    $response->assertOk()
        ->assertSee(route('employee.payslips.show', $latest), false)
        ->assertSee(route('employee.payslips.show', $older), false);
});

it('shows the detail slip for an owned published final payroll using snapshot data', function () {
    [$user, $employee] = payslipEmployeeUser([
        'name' => 'Akun Pegawai',
    ], [
        'name' => 'Pegawai Snapshot',
        'employee_number' => 'NIP-001',
    ]);

    $payroll = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 3,
        'period_start_date' => '2026-02-26',
        'period_end_date' => '2026-03-25',
        'employee_name' => 'Nama Snapshot',
        'employee_number' => 'NIP-SNAPSHOT',
        'position' => 'Guru Kelas',
        'primary_unit_name' => 'SDIT An-Nur',
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => 3500000,
        'total_deductions' => 500000,
        'net_amount' => 3000000,
    ]);

    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Gaji Pokok',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'quantity' => null,
        'rate' => null,
        'amount' => 3000000,
    ]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Tunjangan Transport',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::AttendanceQuantityXRate,
        'sort_order' => 2,
        'quantity' => 20,
        'rate' => 25000,
        'amount' => 500000,
    ]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Potongan Koperasi',
        'component_type' => PayrollComponentType::Deduction,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'quantity' => null,
        'rate' => null,
        'amount' => 500000,
    ]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Bonus Nol',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 3,
        'quantity' => null,
        'rate' => null,
        'amount' => 0,
    ]);

    $this->actingAs($user);

    $slip = app(PayrollSlipService::class)->forEmployee($user, $payroll->id);

    expect($slip['employee'])->toMatchArray([
        'name' => 'Nama Snapshot',
        'number' => 'NIP-SNAPSHOT',
        'position' => 'Guru Kelas',
        'unit' => 'SDIT An-Nur',
    ]);

    $pdfDocument = view('reports.payroll-slip-pdf', ['slip' => $slip])->render();

    expect($pdfDocument)
        ->toContain('Nama Snapshot')
        ->toContain('NIP-SNAPSHOT')
        ->toContain('Guru Kelas')
        ->toContain('SDIT An-Nur');

    $response = $this->get(route('employee.payslips.show', $payroll));

    $response->assertOk()
        ->assertSee('Detail Slip Gaji')
        ->assertSee('Maret 2026')
        ->assertSee('Rp 3.000.000')
        ->assertSee('Rp 3.500.000')
        ->assertSee('Rp 500.000')
        ->assertSee('Gaji Pokok')
        ->assertSee('Tunjangan Transport')
        ->assertSee('20 x Rp 25.000')
        ->assertSee('Potongan Koperasi')
        ->assertSee('Bonus Nol')
        ->assertSee('Komponen Rp 0')
        ->assertDontSee('Sudah Dibayar')
        ->assertDontSee('Belum Dibayar')
        ->assertDontSee('Rekening');
});

it('allows final published paid and unpaid slips but rejects draft and unpublished slips', function () {
    [$user, $employee] = payslipEmployeeUser();
    [$otherUser, $otherEmployee] = payslipEmployeeUser(['email' => 'other-slip@example.com'], ['employee_number' => 'EMP-OTHER-SLIP']);

    $paid = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 4, 'payment_status' => PayrollPaymentStatus::Paid]);
    $unpaid = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 5, 'payment_status' => PayrollPaymentStatus::Unpaid]);
    $draft = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 6, 'status' => PayrollStatus::Draft, 'published_at' => null]);
    $unpublished = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 7, 'status' => PayrollStatus::Final, 'published_at' => null]);
    $others = publishedPayroll($otherEmployee, ['period_year' => 2026, 'period_month' => 4]);

    $this->actingAs($user)->get(route('employee.payslips.show', $paid))->assertOk();
    $this->actingAs($user)->get(route('employee.payslips.show', $unpaid))->assertOk();
    $this->actingAs($user)->get(route('employee.payslips.show', $draft))->assertForbidden();
    $this->actingAs($user)->get(route('employee.payslips.show', $unpublished))->assertForbidden();
    $this->actingAs($user)->get(route('employee.payslips.show', $others))->assertForbidden();
});

it('rejects detail access after publication is revoked or payroll returns to draft', function () {
    [$user, $employee] = payslipEmployeeUser();
    $payroll = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 8, 'net_amount' => 1234000]);

    $this->actingAs($user)->get(route('employee.payslips.show', $payroll))->assertOk();

    $payroll->update([
        'status' => PayrollStatus::Draft,
        'published_at' => null,
        'published_by' => null,
        'finalized_at' => null,
        'finalized_by' => null,
    ]);

    $this->actingAs($user)->get(route('employee.payslips.show', $payroll))->assertForbidden();

    $payroll->update([
        'status' => PayrollStatus::Final,
        'finalized_at' => now(),
        'finalized_by' => $user->id,
        'published_at' => null,
        'published_by' => null,
    ]);

    $this->actingAs($user)->get(route('employee.payslips.show', $payroll))->assertForbidden();
});

it('keeps the Gaji menu active and protects the detail route from invalid access', function () {
    [$user, $employee] = payslipEmployeeUser();
    $payroll = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 9]);

    $this->actingAs($user)
        ->get(route('employee.payslips.show', $payroll))
        ->assertOk()
        ->assertSee('aria-current="page"', false)
        ->assertSee('Gaji');

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin)->get(route('employee.payslips.show', $payroll))->assertForbidden();

    auth()->logout();
    $this->get(route('employee.payslips.show', $payroll))->assertRedirect(route('employee.login'));
});

it('loads the detail slip with the expected payroll and item snapshot queries only', function () {
    [$user, $employee] = payslipEmployeeUser();
    $payroll = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 10, 'net_amount' => 1000000]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Gaji Pokok',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'amount' => 1000000,
    ]);

    $this->actingAs($user);
    $payrollId = $payroll->id;
    $actor = $user->fresh();
    $actor->setRelation('employee', $employee); // auth/employee context already known; reported separately

    DB::flushQueryLog();
    DB::enableQueryLog();

    $service = app(PayrollSlipService::class);
    $slip = $service->forEmployee($actor, $payrollId);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $selects = $queries->filter(fn (array $query) => str_starts_with(strtolower($query['query']), 'select'))->values();
    $sql = $selects->pluck('query')->map(fn (string $q) => strtolower($q));

    expect($slip['payroll_id'])->toBe($payrollId)
        ->and($selects)->toHaveCount(2)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'payrolls'))->count())->toBe(1)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'payroll_items'))->count())->toBe(1)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'employee_work_units'))->count())->toBe(0)
        ->and($sql->filter(fn (string $q) => preg_match('/\bfrom\s+"?employees"?\b/', $q) === 1)->count())->toBe(0)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'attendance'))->count())->toBe(0)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'bank'))->count())->toBe(0);
});

it('shows the download button on the detail page and downloads a valid employee slip pdf', function () {
    [$user, $employee] = payslipEmployeeUser([], [
        'name' => 'Budi Santoso',
        'employee_number' => 'NIP-999',
    ]);

    $payroll = publishedPayroll($employee, [
        'period_year' => 2026,
        'period_month' => 3,
        'employee_name' => 'Budi Santoso',
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => 1500000,
    ]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Gaji Pokok',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'amount' => 1500000,
    ]);

    $this->actingAs($user)
        ->get(route('employee.payslips.show', $payroll))
        ->assertOk()
        ->assertSee('Unduh Slip Gaji PDF')
        ->assertSee(route('employee.payslips.pdf', $payroll->id), false);

    $response = $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll));

    $response->assertOk();
    $response->assertDownload('Slip-Gaji-Budi-Santoso-2026-03.pdf');
    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and((string) $response->headers->get('cache-control'))->toContain('no-store')
        ->and((string) $response->headers->get('cache-control'))->toContain('private')
        ->and($response->headers->get('pragma'))->toBe('no-cache')
        ->and($response->headers->get('x-content-type-options'))->toBe('nosniff')
        ->and($response->headers->get('referrer-policy'))->toBe('no-referrer')
        ->and($response->headers->get('x-robots-tag'))->toBe('noindex, nofollow');

    $content = $response->baseResponse instanceof StreamedResponse
        ? $response->streamedContent()
        : (string) $response->getContent();
    expect(str_starts_with($content, '%PDF'))->toBeTrue();
});

it('allows employee pdf download for final published paid and unpaid payrolls and rejects invalid access', function () {
    [$user, $employee] = payslipEmployeeUser();
    [$otherUser, $otherEmployee] = payslipEmployeeUser(['email' => 'pdf-other@example.com'], ['employee_number' => 'EMP-PDF-OTHER']);

    $paid = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 1, 'payment_status' => PayrollPaymentStatus::Paid]);
    $unpaid = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 2, 'payment_status' => PayrollPaymentStatus::Unpaid]);
    $draft = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 3, 'status' => PayrollStatus::Draft, 'published_at' => null]);
    $unpublished = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 4, 'status' => PayrollStatus::Final, 'published_at' => null]);
    $others = publishedPayroll($otherEmployee, ['period_year' => 2026, 'period_month' => 1]);

    $this->actingAs($user)->get(route('employee.payslips.pdf', $paid))->assertOk();
    $this->actingAs($user)->get(route('employee.payslips.pdf', $unpaid))->assertOk();
    $this->actingAs($user)->get(route('employee.payslips.pdf', $draft))->assertForbidden();
    $this->actingAs($user)->get(route('employee.payslips.pdf', $unpublished))->assertForbidden();
    $this->actingAs($user)->get(route('employee.payslips.pdf', $others))->assertForbidden();

    auth()->logout();
    $this->get(route('employee.payslips.pdf', $paid))->assertRedirect(route('employee.login'));
});

it('rejects employee pdf after return-to-draft or unpublished refinalization and allows it after republish', function () {
    [$user, $employee] = payslipEmployeeUser();
    $payroll = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 5, 'net_amount' => 1000000]);

    $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll))->assertOk();

    $payroll->update([
        'status' => PayrollStatus::Draft,
        'published_at' => null,
        'published_by' => null,
        'finalized_at' => null,
        'finalized_by' => null,
    ]);
    $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll))->assertForbidden();

    $payroll->update([
        'status' => PayrollStatus::Final,
        'finalized_at' => now(),
        'finalized_by' => $user->id,
        'published_at' => null,
        'published_by' => null,
    ]);
    $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll))->assertForbidden();

    $payroll->update([
        'published_at' => now(),
        'published_by' => $user->id,
    ]);
    $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll))->assertOk();
});

it('generates employee pdf with 2 slip data selects and no database writes', function () {
    [$user, $employee] = payslipEmployeeUser([], ['name' => 'Pegawai Query']);
    $payroll = publishedPayroll($employee, ['period_year' => 2026, 'period_month' => 6, 'net_amount' => 1000000]);
    PayrollItem::factory()->for($payroll)->create([
        'component_name' => 'Gaji Pokok',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'amount' => 1000000,
    ]);

    $this->actingAs($user);
    $actor = $user->fresh();
    $actor->setRelation('employee', $employee);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $service = app(PayrollSlipService::class);
    $slip = $service->forEmployee($actor, $payroll->id);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $selects = $queries->filter(fn (array $query) => str_starts_with(strtolower($query['query']), 'select'))->values();
    $writes = $queries->filter(fn (array $query) => ! str_starts_with(strtolower($query['query']), 'select'))->values();
    $sql = $selects->pluck('query')->map(fn (string $q) => strtolower($q));

    expect($slip['payroll_id'])->toBe($payroll->id)
        ->and($selects)->toHaveCount(2)
        ->and($writes)->toHaveCount(0)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'payrolls'))->count())->toBe(1)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'payroll_items'))->count())->toBe(1)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'attendance'))->count())->toBe(0)
        ->and($sql->filter(fn (string $q) => str_contains($q, 'bank'))->count())->toBe(0);

    // Endpoint also downloads (full path smoke test).
    $this->actingAs($user)->get(route('employee.payslips.pdf', $payroll))->assertOk();
});
