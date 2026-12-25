<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollSlipService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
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

function slipUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $overrides));
}

function slipUnit(): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP Snapshot']);
}

function slipEmployee(SchoolUnit $unit, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'employee_number' => '46768909',
        'name' => 'Nama Master',
        'position' => 'Guru Master',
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

function slipPayroll(User $actor, Employee $employee, SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'employee_number' => '46768909',
        'employee_name' => 'Nama Snapshot',
        'position' => 'Guru Snapshot',
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => 'SMP-SNAPSHOT',
        'primary_unit_name' => 'Unit Snapshot',
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '500000.00',
        'total_deductions' => '100000.00',
        'net_amount' => '400000.00',
        'finalized_at' => now(),
        'finalized_by' => $actor->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '001234567890',
        'bank_account_holder_name' => 'RAHASIA',
        'bank_snapshot_at' => now(),
        'paid_at' => null,
        'paid_by' => null,
        'published_at' => null,
        'published_by' => null,
    ], $overrides));
}

function slipItem(Payroll $payroll, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'component_name' => 'Komponen Snapshot',
        'component_type' => PayrollComponentType::Earning,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'sort_order' => 1,
        'quantity' => null,
        'rate' => null,
        'amount' => '100000.00',
    ], $overrides));
}

it('enforces slip eligibility for draft, final unpaid, final paid, and published payrolls', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $employee = slipEmployee($unit);
    $draft = slipPayroll($actor, $employee, $unit, ['status' => PayrollStatus::Draft]);
    $unpaid = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768910']), $unit);
    $paid = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768911']), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => '2026-12-15 09:00:00',
        'paid_by' => $actor->id,
    ]);
    $published = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768912']), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => '2026-12-15 09:00:00',
        'paid_by' => $actor->id,
        'published_at' => now(),
        'published_by' => $actor->id,
    ]);
    $service = app(PayrollSlipService::class);

    expect(fn () => $service->preview($actor, $draft->id))->toThrow(ValidationException::class)
        ->and(fn () => $service->official($actor, $draft->id))->toThrow(ValidationException::class)
        ->and($service->preview($actor, $unpaid->id)['can_print'])->toBeTrue()
        ->and($service->official($actor, $unpaid->id)['can_print'])->toBeTrue()
        ->and($service->preview($actor, $paid->id)['can_print'])->toBeTrue()
        ->and($service->official($actor, $paid->id)['can_print'])->toBeTrue()
        ->and($service->official($actor, $published->id)['can_print'])->toBeTrue();
});

it('builds projection from every payroll item snapshot with stable order and existing totals', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $employee = slipEmployee($unit);
    $payroll = slipPayroll($actor, $employee, $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => '2026-12-15 09:30:00',
        'paid_by' => $actor->id,
    ]);
    $component = PayrollComponent::factory()->create(['name' => 'Nama Master Lama']);
    $second = slipItem($payroll, [
        'payroll_component_id' => $component->id,
        'component_name' => 'Transport Snapshot',
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'quantity' => '2.75',
        'rate' => '50000.00',
        'amount' => '140000.00',
        'sort_order' => 2,
    ]);
    $first = slipItem($payroll, ['component_name' => 'Gaji Pokok Snapshot', 'sort_order' => 1, 'amount' => '360000.00']);
    $sameSort = slipItem($payroll, [
        'component_name' => 'Potongan Snapshot',
        'component_type' => PayrollComponentType::Deduction,
        'sort_order' => 2,
        'amount' => '-100000.00',
    ]);
    $zero = slipItem($payroll, [
        'component_name' => 'Komponen Nol',
        'calculation_method' => PayrollCalculationMethod::ManualQuantityXRate,
        'sort_order' => 0,
        'quantity' => '1.50',
        'rate' => '62500.50',
        'amount' => '0.00',
    ]);
    $fractional = slipItem($payroll, ['component_name' => 'Nominal Pecahan', 'sort_order' => 3, 'amount' => '62500.50']);

    $employee->update(['name' => 'Nama Master Berubah', 'position' => 'Jabatan Master Berubah']);
    $unit->update(['name' => 'Unit Master Berubah']);
    $component->update(['name' => 'Nama Komponen Master Berubah']);

    $projection = app(PayrollSlipService::class)->preview($actor, $payroll->id);

    expect($projection['employee'])->toBe([
        'name' => 'Nama Snapshot',
        'number' => '46768909',
        'position' => 'Guru Snapshot',
        'unit' => 'Unit Snapshot',
    ])->and($projection['period'])->toBe([
        'label' => 'Desember 2026',
        'date_label' => '26 November - 25 Desember 2026',
    ])->and(collect($projection['earnings'])->pluck('id')->all())->toBe([$zero->id, $first->id, $second->id, $fractional->id])
        ->and($projection['deductions'][0]['id'])->toBe($sameSort->id)
        ->and(collect([...$projection['earnings'], ...$projection['deductions']])->pluck('name'))->toContain('Komponen Nol')
        ->and(collect([...$projection['earnings'], ...$projection['deductions']])->pluck('name'))->not->toContain('Nama Komponen Master Berubah')
        ->and($projection['earnings'][0]['amount_formatted'])->toBe('Rp 0')
        ->and($projection['earnings'][0]['calculation_label'])->toBe('1,5 x Rp 62.500,50')
        ->and($projection['earnings'][2]['calculation_label'])->toBe('2,75 x Rp 50.000')
        ->and($projection['earnings'][2]['amount'])->toBe('140000.00')
        ->and($projection['earnings'][2]['is_adjusted'])->toBeTrue()
        ->and($projection['earnings'][3]['amount_formatted'])->toBe('Rp 62.500,50')
        ->and($projection['deductions'][0]['amount'])->toBe('-100000.00')
        ->and($projection['totals']['net_formatted'])->toBe('Rp 400.000')
        ->and($projection['payment']['paid_at_label'])->toBe('15 Desember 2026, 09:30')
        ->and(json_encode($projection))->not->toContain('001234567890', 'RAHASIA');
});

it('renders valid private PDF responses for paid payroll without exposing bank accounts', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $payroll = slipPayroll($actor, slipEmployee($unit), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);
    slipItem($payroll, ['component_name' => 'Gaji Pokok Snapshot', 'amount' => '500000.00']);
    slipItem($payroll, ['component_name' => 'Potongan Snapshot', 'component_type' => PayrollComponentType::Deduction, 'amount' => '100000.00']);
    $slip = app(PayrollSlipService::class)->official($actor, $payroll->id);
    $html = view('reports.payroll-slip-pdf', compact('slip'))->render();

    expect($html)->toContain('SIT ANNUR NURRAHIM', 'SLIP GAJI', 'Nama Snapshot', 'Gaji Pokok Snapshot', 'Rp 400.000')
        ->not->toContain('001234567890', 'RAHASIA');

    $printResponse = $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', ['payroll' => $payroll, 'mode' => 'print']));
    $downloadResponse = $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', ['payroll' => $payroll, 'mode' => 'download']));

    $printResponse->assertOk()->assertHeader('content-type', 'application/pdf');
    $downloadResponse->assertOk()->assertHeader('content-type', 'application/pdf');

    expect($printResponse->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($printResponse->baseResponse->getContent())->toStartWith('%PDF-')
        ->and($downloadResponse->headers->get('content-disposition'))->toContain('attachment', 'Slip_Gaji_46768909_Desember_2026.pdf');
});

it('renders and downloads a paid cash payroll slip without bank information', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $payroll = slipPayroll($actor, slipEmployee($unit), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    slipItem($payroll, ['component_name' => 'Gaji Tunai', 'amount' => '400000.00']);

    $slip = app(PayrollSlipService::class)->official($actor, $payroll->id);
    $html = view('reports.payroll-slip-pdf', compact('slip'))->render();
    $response = $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', [
        'payroll' => $payroll,
        'mode' => 'download',
    ]));

    expect($html)->toContain('SLIP GAJI', 'Gaji Tunai')
        ->not->toContain('Nomor Rekening', 'Nama Bank');
    $response->assertOk()->assertDownload('Slip_Gaji_46768909_Desember_2026.pdf');
});

it('rejects direct PDF access for draft payroll, unauthorized roles, and guests', function () {
    $admin = slipUser();
    $unit = slipUnit();
    $draft = slipPayroll($admin, slipEmployee($unit), $unit, ['status' => PayrollStatus::Draft]);
    slipItem($draft);
    $paid = slipPayroll($admin, slipEmployee($unit, ['employee_number' => '46768910']), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $admin->id,
    ]);

    $this->get(route('monthly-payroll.slip-pdf', ['payroll' => $paid]))->assertRedirect();

    foreach ([User::ROLE_TU_UNIT, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        $actor = slipUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);
        $response = $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', ['payroll' => $paid]));
        expect($response->getStatusCode())->not->toBe(200);
    }

    $draftResponse = $this->actingAs($admin)->get(route('monthly-payroll.slip-pdf', ['payroll' => $draft]));
    expect($draftResponse->getStatusCode())->toBe(403);
});

it('authorizes slip service for payroll admins and rejects other roles', function () {
    $superAdmin = slipUser();
    $payrollAdmin = slipUser(User::ROLE_ADMIN_PAYROLL);
    $unit = slipUnit();
    $payroll = slipPayroll($superAdmin, slipEmployee($unit), $unit);
    $service = app(PayrollSlipService::class);

    expect($service->preview($superAdmin, $payroll->id)['payroll_id'])->toBe($payroll->id)
        ->and($service->preview($payrollAdmin, $payroll->id)['payroll_id'])->toBe($payroll->id);

    foreach ([User::ROLE_TU_UNIT, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        $actor = slipUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);
        expect(fn () => $service->preview($actor, $payroll->id))->toThrow(AuthorizationException::class);
    }
});

it('keeps preview and PDF generation read only', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $payroll = slipPayroll($actor, slipEmployee($unit), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
        'published_at' => now(),
        'published_by' => $actor->id,
    ]);
    $item = slipItem($payroll);
    $payrollBefore = $payroll->fresh()->getRawOriginal();
    $itemBefore = $item->fresh()->getRawOriginal();

    app(PayrollSlipService::class)->preview($actor, $payroll->id);
    $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', ['payroll' => $payroll, 'mode' => 'download']))->assertOk();

    expect($payroll->fresh()->getRawOriginal())->toBe($payrollBefore)
        ->and($item->fresh()->getRawOriginal())->toBe($itemBefore);
});

it('renders all 31 snapshot components on one actual PDF page with two projection selects', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $many = slipPayroll($actor, slipEmployee($unit), $unit, [
        'employee_name' => 'Nama Penerima Snapshot Panjang untuk Verifikasi Slip Gaji',
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);

    foreach (range(1, 31) as $index) {
        slipItem($many, [
            'component_name' => $index % 10 === 0
                ? 'Komponen Snapshot Panjang '.$index.' untuk Slip Gaji Pegawai'
                : 'Komponen Snapshot '.$index,
            'component_type' => $index <= 20 ? PayrollComponentType::Earning : PayrollComponentType::Deduction,
            'calculation_method' => $index % 3 === 0
                ? PayrollCalculationMethod::ManualQuantityXRate
                : PayrollCalculationMethod::FixedMonthly,
            'sort_order' => $index,
            'quantity' => $index % 3 === 0 ? ($index % 4 === 0 ? '0.00' : '2.00') : null,
            'rate' => $index % 3 === 0 ? '5000.00' : null,
            'amount' => $index % 4 === 0 ? '0.00' : ($index === 3 ? '9000.00' : '10000.00'),
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $slip = app(PayrollSlipService::class)->official($actor, $many->id);
    $projectionQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $pdf = Pdf::loadView('reports.payroll-slip-pdf', ['slip' => $slip])
        ->setOption([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])
        ->setPaper('a4', 'portrait');
    $pdf->render();
    $output = $pdf->output();
    $html = view('reports.payroll-slip-pdf', compact('slip'))->render();

    expect($projectionQueries)->toHaveCount(2)
        ->and(collect($projectionQueries)->filter(fn (array $query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select')))->toHaveCount(2)
        ->and($slip['earnings'])->toHaveCount(20)
        ->and($slip['deductions'])->toHaveCount(11)
        ->and(collect([...$slip['earnings'], ...$slip['deductions']])->where('amount', '0.00'))->toHaveCount(7)
        ->and($html)->toContain(
            'Komponen Snapshot 1',
            'Komponen Snapshot 31',
            'Komponen Snapshot Panjang 30',
            'SIT ANNUR NURRAHIM',
            'Bendahara',
            'Penerima Gaji',
            '( ................................ )',
            '( Nama Penerima Snapshot Panjang untuk Verifikasi Slip Gaji )',
            'width: 50%',
            'height: 18mm',
        )
        ->and($html)->not->toContain(
            'Status pembayaran',
            'Sudah Dibayar',
            'Belum Dibayar',
            'Tanggal pembayaran',
            'Dokumen ini dihasilkan melalui sistem penggajian SIT ANNUR NURRAHIM.',
            'payroll-slip-footer',
        )
        ->and($output)->toStartWith('%PDF-')
        ->and($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(1);
});

it('renders PDF when every snapshot item has zero amount', function () {
    $actor = slipUser();
    $unit = slipUnit();

    $zero = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768910']), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
        'total_earnings' => '0.00',
        'total_deductions' => '0.00',
        'net_amount' => '0.00',
    ]);
    slipItem($zero, ['amount' => '0.00']);
    $zeroResponse = $this->actingAs($actor)->get(route('monthly-payroll.slip-pdf', ['payroll' => $zero]));

    $zeroResponse->assertOk();
    expect($zeroResponse->baseResponse->getContent())->toStartWith('%PDF-');
});

it('shows slip action and preview according to payroll status without changing selection', function () {
    $actor = slipUser();
    $unit = slipUnit();
    $draft = slipPayroll($actor, slipEmployee($unit), $unit, ['status' => PayrollStatus::Draft]);
    $unpaid = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768910']), $unit);
    $paid = slipPayroll($actor, slipEmployee($unit, ['employee_number' => '46768911']), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);
    slipItem($unpaid);
    slipItem($paid);
    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->assertDontSeeHtml('data-testid="payroll-slip-action-'.$draft->id.'"')
        ->assertSeeHtml('data-testid="payroll-slip-action-'.$unpaid->id.'"')
        ->assertSeeHtml('data-testid="payroll-slip-action-'.$paid->id.'"')
        ->call('setPayrollSelection', $paid->id, true)
        ->call('openPayrollSlipPreview', $unpaid->id)
        ->assertSet('isPayrollSlipPreviewOpen', true)
        ->assertSet('payrollSlipPreview.can_print', true)
        ->assertSee('Bendahara')
        ->assertSee('Penerima Gaji')
        ->assertSee('( Nama Snapshot )')
        ->assertSeeHtml('data-testid="print-payroll-slip"')
        ->assertSeeHtml('data-testid="download-payroll-slip"')
        ->assertSet('selectedPayrollIds', [$paid->id])
        ->call('closePayrollSlipPreview')
        ->assertSet('selectedPayrollIds', [$paid->id])
        ->call('openPayrollSlipPreview', $paid->id)
        ->assertSet('payrollSlipPreview.can_print', true)
        ->assertSeeHtml('data-testid="download-payroll-slip"')
        ->assertSet('selectedPayrollIds', [$paid->id]);

    expect(json_encode($component->get('payrollSlipPreview')))->not->toContain('001234567890', 'RAHASIA');
});

it('rejects forged Livewire preview actions for draft and unauthorized actors', function () {
    $admin = slipUser();
    $unit = slipUnit();
    $draft = slipPayroll($admin, slipEmployee($unit), $unit, ['status' => PayrollStatus::Draft]);

    Livewire::actingAs($admin)
        ->test(MonthlyPayrollManagement::class)
        ->call('openPayrollSlipPreview', $draft->id)
        ->assertHasErrors('payrollSlip');

    $tu = slipUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);
    Livewire::actingAs($tu)->test(MonthlyPayrollManagement::class)->assertForbidden();
});
