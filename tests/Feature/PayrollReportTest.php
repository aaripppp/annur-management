<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollReportService;
use OpenSpout\Reader\XLSX\Reader;

function prActor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);
}

function prPayroll(SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'period_year' => 2026,
        'period_month' => 4,
        'period_start_date' => '2026-03-26',
        'period_end_date' => '2026-04-25',
    ], $overrides));
}

function prComponent(string $name, PayrollComponentType $type, int $order = 1): PayrollComponent
{
    return PayrollComponent::factory()->create([
        'name' => $name,
        'type' => $type,
        'calculation_method' => PayrollCalculationMethod::FixedMonthly,
        'tu_can_input_quantity' => false,
        'is_active' => true,
        'sort_order' => $order,
    ]);
}

function prItem(Payroll $payroll, PayrollComponent $component, string $amount, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_id' => $payroll->id,
        'payroll_component_id' => $component->id,
        'component_code' => $component->code,
        'component_name' => $component->name,
        'component_type' => $component->type,
        'calculation_method' => $component->calculation_method,
        'sort_order' => $component->sort_order,
        'quantity' => 1,
        'rate' => $amount,
        'amount' => $amount,
    ], $overrides));
}

function prReadExport(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    $sheetNames = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        $sheetNames[] = $sheet->getName();
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_map(static function (mixed $value): mixed {
                return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
            }, $row->toArray());
        }
    }

    $reader->close();

    return ['sheets' => $sheetNames, 'rows' => $rows];
}

it('authorizes payroll report page and export for super admin and admin payroll only', function () {
    $this->actingAs(prActor(User::ROLE_SUPER_ADMIN))
        ->get(route('payroll-report.index'))
        ->assertOk();

    $this->actingAs(prActor(User::ROLE_ADMIN_PAYROLL))
        ->get(route('payroll-report.index'))
        ->assertOk();

    $tu = prActor(User::ROLE_TU_UNIT);
    $this->actingAs($tu)
        ->get(route('payroll-report.index'))
        ->assertStatus(302); // Redirected by role access middleware before/around payroll gate.

    $this->actingAs($tu)
        ->get(route('payroll-report.export', ['period' => '2026-04']))
        ->assertStatus(302);
});

it('filters, orders units, keeps row numbers continuous, and separates dynamic snapshot components', function () {
    $sma = SchoolUnit::factory()->create(['name' => 'SMA', 'sort_order' => 6]);
    $tk = SchoolUnit::factory()->create(['name' => 'TK', 'sort_order' => 3]);

    $earning = prComponent('Tunjangan Tetap', PayrollComponentType::Earning, 10);
    $deduction = prComponent('Potongan Koperasi', PayrollComponentType::Deduction, 20);
    $conflict = prComponent('Komponen Dinamis', PayrollComponentType::Earning, 30);

    $tkPayroll = prPayroll($tk, [
        'employee_name' => 'Budi TK',
        'employee_number' => 'NIP-TK-1',
        'position' => 'Guru TK',
        'employee_joined_at' => '2020-03-01',
        'total_earnings' => '100.00',
        'total_deductions' => '10.00',
        'net_amount' => '90.00',
    ]);
    $smaPayroll = prPayroll($sma, [
        'employee_name' => 'Andi SMA',
        'employee_number' => 'NIP-SMA-1',
        'position' => 'Guru SMA',
        'employee_joined_at' => '2021-01-15',
        'total_earnings' => '200.00',
        'total_deductions' => '23.00',
        'net_amount' => '177.00',
    ]);
    $draftPayroll = prPayroll($tk, [
        'employee_name' => 'Caca Draft',
        'employee_number' => 'NIP-DRAFT',
        'status' => PayrollStatus::Draft,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '50.00',
        'total_deductions' => '0.00',
        'net_amount' => '50.00',
    ]);
    $otherMonth = prPayroll($tk, [
        'employee_name' => 'Zed Bulan Lain',
        'employee_number' => 'NIP-OTHER',
        'period_month' => 5,
        'period_start_date' => '2026-04-26',
        'period_end_date' => '2026-05-25',
    ]);

    prItem($tkPayroll, $earning, '100.00');
    prItem($tkPayroll, $deduction, '10.00');
    prItem($tkPayroll, $conflict, '5.00', ['component_type' => PayrollComponentType::Earning, 'component_name' => 'Nama Lama']);

    prItem($smaPayroll, $earning, '200.00');
    prItem($smaPayroll, $deduction, '20.00');
    prItem($smaPayroll, $conflict, '3.00', ['component_type' => PayrollComponentType::Deduction, 'component_name' => 'Nama Lama Potongan']);

    prItem($draftPayroll, $earning, '50.00');
    prItem($draftPayroll, $deduction, '0.00');
    prItem($otherMonth, $earning, '999.00');

    $actor = prActor(User::ROLE_SUPER_ADMIN);

    $report = app(PayrollReportService::class)->report(
        $actor,
        2026,
        4,
        null,
        null,
        PayrollReportService::STATUS_FINAL,
        perPage: 1,
        page: 1,
    );

    expect(collect($report['rows'])->pluck('employee_name')->all())->toBe(['Budi TK']);
    expect($report['rows'][0]['number'])->toBe(1);
    expect($report['rows'][0]['tenure'])->toBe('6 tahun 1 bulan');
    expect($report['rows'][0]['components']['earning:'.$conflict->id])->toBe('5.00');
    expect($report['rows'][0]['components']['deduction:'.$conflict->id])->toBe('0.00');

    $reportPage2 = app(PayrollReportService::class)->report($actor, 2026, 4, null, null, PayrollReportService::STATUS_FINAL, perPage: 1, page: 2);
    expect(collect($reportPage2['rows'])->pluck('employee_name')->all())->toBe(['Andi SMA']);
    expect($reportPage2['rows'][0]['number'])->toBe(2);

    $draftOnly = app(PayrollReportService::class)->report($actor, 2026, 4, null, 'Caca', PayrollReportService::STATUS_DRAFT);
    expect(collect($draftOnly['rows'])->pluck('employee_name')->all())->toBe(['Caca Draft']);

    $allStatus = app(PayrollReportService::class)->report($actor, 2026, 4, null, null, PayrollReportService::STATUS_ALL);
    expect($allStatus['show_status'])->toBeTrue();
    expect(collect($allStatus['rows'])->pluck('status_label'))->toContain('Draft');
});

it('aggregates totals across the full filtered result and keeps web/export consistent', function () {
    $unit = SchoolUnit::factory()->create(['name' => 'Yayasan', 'sort_order' => 1]);
    $earning = prComponent('Gaji Pokok', PayrollComponentType::Earning, 1);
    $deduction = prComponent('Potongan Absen', PayrollComponentType::Deduction, 1);

    $p1 = prPayroll($unit, ['employee_name' => 'A', 'employee_number' => 'NIP-A', 'employee_joined_at' => null, 'total_earnings' => '1000.00', 'total_deductions' => '100.00', 'net_amount' => '900.00', 'bank_name' => null, 'bank_account_number' => null, 'bank_account_holder_name' => null, 'bank_snapshot_at' => null]);
    $p2 = prPayroll($unit, ['employee_name' => 'B', 'employee_number' => 'NIP-B', 'employee_joined_at' => '2024-04-01', 'total_earnings' => '2000.00', 'total_deductions' => '50.00', 'net_amount' => '1950.00']);
    $p3 = prPayroll($unit, ['employee_name' => 'C', 'employee_number' => 'NIP-C', 'status' => PayrollStatus::Draft, 'total_earnings' => '999.00', 'total_deductions' => '0.00', 'net_amount' => '999.00']);

    prItem($p1, $earning, '1000.00');
    prItem($p1, $deduction, '100.00');
    prItem($p2, $earning, '2000.00');
    prItem($p2, $deduction, '50.00');
    prItem($p3, $earning, '999.00');
    prItem($p3, $deduction, '0.00');

    $actor = prActor(User::ROLE_ADMIN_PAYROLL);
    $service = app(PayrollReportService::class);

    $page1 = $service->report($actor, 2026, 4, null, null, PayrollReportService::STATUS_FINAL, perPage: 1, page: 1);
    expect($page1['totals']['total_earnings'])->toBe('3000.00');
    expect($page1['totals']['total_deductions'])->toBe('150.00');
    expect($page1['totals']['net_amount'])->toBe('2850.00');
    expect($page1['totals']['components']['earning:'.$earning->id])->toBe('3000.00');
    expect($page1['totals']['components']['deduction:'.$deduction->id])->toBe('150.00');
    expect($page1['rows'][0]['joined_at_label'])->toBe('-');
    expect($page1['rows'][0]['tenure'])->toBe('-');

    $exportData = $service->exportData($actor, 2026, 4, null, null, PayrollReportService::STATUS_FINAL);
    $exportRows = collect(iterator_to_array($exportData['rows']));
    expect($exportRows)->toHaveCount(2);
    expect($exportRows->pluck('number')->all())->toBe([1, 2]);
    expect($exportData['totals'])->toBe($page1['totals']);
});

it('exports a single-sheet xlsx with headers, totals, and numeric money cells', function () {
    $unit = SchoolUnit::factory()->create(['name' => 'SMP', 'sort_order' => 5]);
    $earning = prComponent('Gaji Pokok', PayrollComponentType::Earning, 1);
    $deduction = prComponent('Potongan', PayrollComponentType::Deduction, 1);

    $payroll = prPayroll($unit, [
        'employee_name' => 'Rina',
        'employee_number' => 'NIP-RINA',
        'position' => 'Guru',
        'employee_joined_at' => '2022-01-10',
        'total_earnings' => '1500000.00',
        'total_deductions' => '250000.00',
        'net_amount' => '1250000.00',
    ]);

    prItem($payroll, $earning, '1500000.00');
    prItem($payroll, $deduction, '250000.00');

    $response = $this->actingAs(prActor(User::ROLE_SUPER_ADMIN))
        ->get(route('payroll-report.export', ['period' => '2026-04', 'status' => 'final']));

    $response->assertOk();
    $response->assertDownload('Laporan-Payroll-2026-04.xlsx');

    $file = $response->baseResponse->getFile();
    $path = $file->getPathname();
    $copied = tempnam(sys_get_temp_dir(), 'payroll-report-test-').'.xlsx';
    copy($path, $copied);

    $export = prReadExport($copied);
    @unlink($copied);

    expect($export['sheets'])->toBe(['Laporan Payroll']);

    $rows = $export['rows'];
    $allValues = collect($rows)->flatten()->filter(fn ($v) => $v !== null && $v !== '')->values()->all();
    expect($allValues)->toContain('Pendapatan');
    expect($allValues)->toContain('Potongan');
    expect($allValues)->toContain('Nama Pegawai');
    expect($allValues)->toContain('Gaji Pokok');
    expect($allValues)->toContain('Gaji Bersih');

    $dataRow = collect($rows)->first(fn (array $row): bool => ($row[1] ?? null) === 'Rina');
    expect($dataRow)->not->toBeNull();
    expect($dataRow[3])->toBe('2022-01-10'); // TMT date cell formatted by reader helper
    $dataValues = array_map(fn ($v) => is_numeric($v) ? (float) $v : $v, $dataRow);
    expect($dataValues)->toContain(1500000.0);
    expect($dataValues)->toContain(250000.0);
    expect($dataValues)->toContain(1250000.0);

    $totalRow = collect($rows)->first(fn (array $row): bool => ($row[1] ?? null) === 'TOTAL');
    expect($totalRow)->not->toBeNull();
    $totalValues = array_map(fn ($v) => is_numeric($v) ? (float) $v : $v, $totalRow);
    expect($totalValues)->toContain(1500000.0);
    expect($totalValues)->toContain(1250000.0);
});
