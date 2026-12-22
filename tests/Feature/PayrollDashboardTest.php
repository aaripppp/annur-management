<?php

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-04-10 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function payrollDashboardActor(string $role): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);
}

function payrollDashboardPayroll(SchoolUnit $unit, int $year, int $month, array $overrides = []): Payroll
{
    $periodEnd = CarbonImmutable::create($year, $month, 25, timezone: 'Asia/Jakarta');

    return Payroll::factory()->create(array_merge([
        'period_year' => $year,
        'period_month' => $month,
        'period_start_date' => $periodEnd->subMonthNoOverflow()->day(26),
        'period_end_date' => $periodEnd,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'net_amount' => '0.00',
    ], $overrides));
}

it('allows payroll administrators and exposes the dashboard as the first payroll menu', function () {
    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_PAYROLL] as $role) {
        $this->actingAs(payrollDashboardActor($role))
            ->get(route('payroll-dashboard.index'))
            ->assertOk()
            ->assertSee('Dashboard Payroll')
            ->assertSeeInOrder([
                'Dashboard Payroll',
                'Master Komponen Gaji',
                'Konfigurasi Payroll Pegawai',
                'Input Data Payroll',
                'Penggajian Bulanan',
                'Laporan Payroll',
            ]);
    }

    $this->actingAs(payrollDashboardActor(User::ROLE_TU_UNIT))
        ->get(route('payroll-dashboard.index'))
        ->assertStatus(302);

    expect(fn () => app(PayrollDashboardService::class)->dashboard(
        payrollDashboardActor(User::ROLE_TU_UNIT),
        2026,
        4,
        null,
    ))->toThrow(AuthorizationException::class);
});

it('aggregates selected-period statistics and yearly history without including draft nominal values', function () {
    $unitA = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD', 'sort_order' => 1]);
    $unitB = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP', 'sort_order' => 2]);

    payrollDashboardPayroll($unitA, 2026, 4, [
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '1000.00',
    ]);
    payrollDashboardPayroll($unitA, 2026, 4, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => '200.00',
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    payrollDashboardPayroll($unitA, 2026, 4, [
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'net_amount' => '300.00',
    ]);
    payrollDashboardPayroll($unitA, 2026, 5, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => '400.00',
    ]);
    payrollDashboardPayroll($unitB, 2026, 4, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => '500.00',
    ]);
    payrollDashboardPayroll($unitA, 2025, 4, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'net_amount' => '900.00',
    ]);

    $result = app(PayrollDashboardService::class)->dashboard(
        payrollDashboardActor(User::ROLE_ADMIN_PAYROLL),
        2026,
        4,
        $unitA->id,
    );

    expect($result['statistics'])->toBe([
        'employee_count' => 3,
        'total_net' => '500.00',
        'paid_net' => '200.00',
        'unpaid_net' => '300.00',
    ])->and($result['history']->pluck('month')->all())->toBe([5, 4])
        ->and($result['history'][0])->toBe([
            'month' => 5,
            'employee_count' => 1,
            'total_net' => '400.00',
            'paid_net' => '400.00',
            'unpaid_net' => '0.00',
        ])->and($result['history'][1])->toBe([
            'month' => 4,
            'employee_count' => 3,
            'total_net' => '500.00',
            'paid_net' => '200.00',
            'unpaid_net' => '300.00',
        ])->and($result['yearly_totals'])->toBe([
            'total_net' => '900.00',
            'paid_net' => '600.00',
            'unpaid_net' => '300.00',
        ]);
});
