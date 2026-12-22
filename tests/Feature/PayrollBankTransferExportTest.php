<?php

use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\SchoolLevel;
use App\Livewire\MonthlyPayrollManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollBankTransferExportService;
use App\Services\PayrollBankTransferSpreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-15 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function bankTransferUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $overrides));
}

function bankTransferUnit(): SchoolUnit
{
    return SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP Annur']);
}

function bankTransferEmployee(SchoolUnit $unit, string $number, array $overrides = []): Employee
{
    $employee = Employee::factory()->create(array_merge([
        'employee_number' => $number,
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

function bankTransferPayroll(User $actor, Employee $employee, SchoolUnit $unit, array $overrides = []): Payroll
{
    return Payroll::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'period_year' => 2026,
        'period_month' => 12,
        'period_start_date' => '2026-11-26',
        'period_end_date' => '2026-12-25',
        'employee_number' => $employee->employee_number,
        'employee_name' => $employee->name,
        'primary_unit_id' => $unit->id,
        'primary_unit_code' => $unit->code,
        'primary_unit_name' => $unit->name,
        'status' => PayrollStatus::Final,
        'payment_status' => PayrollPaymentStatus::Unpaid,
        'total_earnings' => '100000.00',
        'total_deductions' => '0.00',
        'net_amount' => '100000.00',
        'finalized_at' => now(),
        'finalized_by' => $actor->id,
        'bank_name' => 'BSI',
        'bank_account_number' => '001234567890123456',
        'bank_account_holder_name' => $employee->name,
        'bank_snapshot_at' => now(),
        'paid_at' => null,
        'paid_by' => null,
        'published_at' => null,
        'published_by' => null,
    ], $overrides));
}

/** @return array{sheet_name:string,rows:list<array<int,mixed>>,row_objects:list<Row>} */
function readBankTransferWorkbook(string $path): array
{
    $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));

    try {
        $reader->open($path);
        $sheet = $reader->getSheetIterator()->current();
        $rowObjects = array_values(iterator_to_array($sheet->getRowIterator()));

        return [
            'sheet_name' => $sheet->getName(),
            'rows' => array_map(fn ($row): array => $row->toArray(), $rowObjects),
            'row_objects' => $rowObjects,
        ];
    } finally {
        $reader->close();
    }
}

function bankTransferWorksheetXml(string $path): string
{
    $archive = new ZipArchive;

    if ($archive->open($path) !== true) {
        return '';
    }

    $xml = $archive->getFromName('xl/worksheets/sheet1.xml');
    $archive->close();

    return is_string($xml) ? $xml : '';
}

it('applies export eligibility and payment filters without exposing bank details in preview', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $unpaid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-UNPAID'), $unit);
    $paid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-PAID'), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);
    $draft = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-DRAFT'), $unit, ['status' => PayrollStatus::Draft]);
    $zero = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-ZERO'), $unit, ['net_amount' => '0.00']);
    $negative = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-NEGATIVE'), $unit, ['net_amount' => '-1.00']);
    $missingSnapshot = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-NO-BANK'), $unit, [
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    $ids = [$unpaid->id, $paid->id, $draft->id, $zero->id, $negative->id, $missingSnapshot->id];
    $service = app(PayrollBankTransferExportService::class);

    $unpaidPreview = $service->preview($actor, $ids, PayrollBankTransferExportService::FILTER_UNPAID);
    $paidPreview = $service->preview($actor, $ids, PayrollBankTransferExportService::FILTER_PAID);
    $allPreview = $service->preview($actor, $ids, PayrollBankTransferExportService::FILTER_ALL);

    expect($unpaidPreview['selected_count'])->toBe(6)
        ->and($unpaidPreview['export_count'])->toBe(1)
        ->and($unpaidPreview['total_net_amount'])->toBe('100000.00')
        ->and($paidPreview['export_count'])->toBe(1)
        ->and($paidPreview['includes_paid'])->toBeTrue()
        ->and($allPreview['export_count'])->toBe(2)
        ->and($allPreview['unpaid_count'])->toBe(1)
        ->and($allPreview['paid_count'])->toBe(1)
        ->and($allPreview['ineligible_count'])->toBe(4)
        ->and($allPreview['cash_skipped_count'])->toBe(1)
        ->and(json_encode($allPreview))->not->toContain('001234567890123456')
        ->and(json_encode($allPreview))->not->toContain((string) $unpaid->bank_account_holder_name);
});

it('exports only transfer payrolls from a mixed selection and clearly rejects an all-cash export', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $transfer = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-TRANSFER'), $unit);
    $cash = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-CASH'), $unit, [
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);
    $service = app(PayrollBankTransferExportService::class);
    $preview = $service->preview($actor, [$transfer->id, $cash->id], PayrollBankTransferExportService::FILTER_UNPAID);
    $export = $service->create($actor, [$transfer->id, $cash->id], PayrollBankTransferExportService::FILTER_UNPAID, $preview['versions']);

    try {
        $flat = collect(readBankTransferWorkbook($export['path'])['rows'])->flatten()->all();

        expect($preview['export_count'])->toBe(1)
            ->and($preview['cash_skipped_count'])->toBe(1)
            ->and($preview['ineligible_count'])->toBe(1)
            ->and($export['row_count'])->toBe(1)
            ->and($flat)->toContain('NIP-TRANSFER')
            ->and($flat)->not->toContain('NIP-CASH');
    } finally {
        @unlink($export['path']);
    }

    $cashPreview = $service->preview($actor, [$cash->id], PayrollBankTransferExportService::FILTER_UNPAID);

    expect(fn () => $service->create($actor, [$cash->id], PayrollBankTransferExportService::FILTER_UNPAID, $cashPreview['versions']))
        ->toThrow(ValidationException::class, 'Tidak ada payroll Transfer Bank untuk diexport. 1 payroll Tunai dilewati.');
});

it('never treats a partial bank snapshot as valid cash', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $partial = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-PARTIAL'), $unit, [
        'bank_name' => 'BSI',
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);

    $preview = app(PayrollBankTransferExportService::class)
        ->preview($actor, [$partial->id], PayrollBankTransferExportService::FILTER_UNPAID);

    expect($preview['export_count'])->toBe(0)
        ->and($preview['cash_skipped_count'])->toBe(0)
        ->and($preview['ineligible_reasons'][0]['reason'])->toBe('Snapshot metode pembayaran/rekening tidak valid.');
});

it('creates a safe and formatted xlsx from payroll snapshots while remaining read only', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $employee = bankTransferEmployee($unit, '=2+2', ['name' => '=HYPERLINK("bad")']);
    $payroll = bankTransferPayroll($actor, $employee, $unit, [
        'employee_number' => '=2+2',
        'employee_name' => '=HYPERLINK("bad")',
        'primary_unit_name' => '+Injected Unit',
        'bank_name' => '-Injected Bank',
        'bank_account_number' => '001234567890123456789',
        'bank_account_holder_name' => '@Injected Holder',
        'net_amount' => '125000.50',
        'total_earnings' => '125000.50',
    ]);
    $item = PayrollItem::factory()->create([
        'payroll_id' => $payroll->id,
        'component_type' => PayrollComponentType::Earning,
        'amount' => '125000.50',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'BANK MASTER BARU',
        'account_number' => '9876543210',
        'account_holder_name' => 'MASTER BARU',
        'is_active' => true,
    ]);
    $payrollBefore = $payroll->fresh()->getRawOriginal();
    $itemBefore = $item->fresh()->getRawOriginal();
    $service = app(PayrollBankTransferExportService::class);
    $preview = $service->preview($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID);
    $export = $service->create($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID, $preview['versions']);

    try {
        $workbook = readBankTransferWorkbook($export['path']);
        $rows = $workbook['rows'];
        $dataRow = $rows[PayrollBankTransferSpreadsheet::DATA_START_ROW - 1];
        $dataRowObject = $workbook['row_objects'][PayrollBankTransferSpreadsheet::DATA_START_ROW - 1];
        $xml = bankTransferWorksheetXml($export['path']);
        expect($export['filename'])->toBe('Transfer_Gaji_Desember_2026_Belum_Dibayar.xlsx')
            ->and($export['row_count'])->toBe(1)
            ->and($workbook['sheet_name'])->toBe('Transfer Gaji')
            ->and($rows[0][0])->toBe('DAFTAR TRANSFER GAJI')
            ->and($rows[1][0])->toBe('SIT ANNUR NURRAHIM')
            ->and($rows[2])->toContain('Desember 2026')
            ->and($rows[3])->toContain('26 November - 25 Desember 2026')
            ->and($rows[6])->toBe(['NO', 'NIP', 'NAMA PEGAWAI', 'UNIT', 'NAMA BANK', 'NOMOR REKENING', 'NAMA PEMILIK REKENING', 'NOMINAL TRANSFER', 'STATUS PEMBAYARAN'])
            ->and($dataRow[0])->toBe(1)
            ->and($dataRow[1])->toBe('=2+2')
            ->and($dataRow[2])->toBe('=HYPERLINK("bad")')
            ->and($dataRow[5])->toBe('001234567890123456789')
            ->and($dataRow[7])->toBe(125000.5)
            ->and($dataRow[8])->toBe('Belum Dibayar')
            ->and($dataRowObject->cells[5])->toBeInstanceOf(StringCell::class)
            ->and($dataRowObject->cells[7])->toBeInstanceOf(NumericCell::class)
            ->and($xml)->not->toContain('<f>')
            ->and($xml)->toMatch('/<c r="B8"[^>]*t="inlineStr"/')
            ->and($xml)->toMatch('/<c r="F8"[^>]*t="inlineStr"/')
            ->and($xml)->toContain('autoFilter')
            ->and($xml)->toContain('pane');
    } finally {
        @unlink($export['path']);
    }

    expect($payroll->fresh()->getRawOriginal())->toBe($payrollBefore)
        ->and($item->fresh()->getRawOriginal())->toBe($itemBefore);
});

it('exports paid and unpaid summary separately for the all filter and excludes outside selection', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $unpaid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-1'), $unit, ['net_amount' => '100000.00']);
    $paid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-2'), $unit, [
        'net_amount' => '200000.00',
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);
    $outside = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-OUTSIDE'), $unit, ['net_amount' => '900000.00']);
    $service = app(PayrollBankTransferExportService::class);
    $ids = [$unpaid->id, $paid->id];
    $preview = $service->preview($actor, $ids, PayrollBankTransferExportService::FILTER_ALL);
    $export = $service->create($actor, $ids, PayrollBankTransferExportService::FILTER_ALL, $preview['versions']);

    try {
        $rows = readBankTransferWorkbook($export['path'])['rows'];
        $flat = collect($rows)->flatten()->all();

        expect($export['row_count'])->toBe(2)
            ->and($export['total_net_amount'])->toBe('300000.00')
            ->and($export['filename'])->toBe('Transfer_Gaji_Desember_2026_Semua.xlsx')
            ->and($flat)->toContain('NIP-1', 'NIP-2', 'Jumlah belum dibayar', 'Total belum dibayar', 'Jumlah sudah dibayar', 'Total sudah dibayar')
            ->and($flat)->not->toContain('NIP-OUTSIDE');
    } finally {
        @unlink($export['path']);
    }

    expect($outside->fresh()->payment_status)->toBe(PayrollPaymentStatus::Unpaid);
});

it('freezes selection and rejects material changes after preview', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $payroll = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-STALE'), $unit);
    $service = app(PayrollBankTransferExportService::class);
    $preview = $service->preview($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID);

    bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-NEW-AFTER-PREVIEW'), $unit);
    $payroll->forceFill(['bank_account_number' => '009999999999'])->save();

    expect(fn () => $service->create($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID, $preview['versions']))
        ->toThrow(ValidationException::class, 'Data payroll berubah setelah preview');
});

it('authorizes export preview and generation through manage-payroll', function () {
    $superAdmin = bankTransferUser();
    $payrollAdmin = bankTransferUser(User::ROLE_ADMIN_PAYROLL);
    $unit = bankTransferUnit();
    $payroll = bankTransferPayroll($superAdmin, bankTransferEmployee($unit, 'NIP-AUTH'), $unit);
    $service = app(PayrollBankTransferExportService::class);

    expect($service->preview($superAdmin, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID)['export_count'])->toBe(1)
        ->and($service->preview($payrollAdmin, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID)['export_count'])->toBe(1);

    foreach ([User::ROLE_TU_UNIT, User::ROLE_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN, User::ROLE_EMPLOYEE] as $role) {
        $actor = bankTransferUser($role, $role === User::ROLE_TU_UNIT ? ['school_level' => SchoolLevel::SD] : []);

        expect(fn () => $service->preview($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID))
            ->toThrow(AuthorizationException::class);
        expect(fn () => $service->create($actor, [$payroll->id], PayrollBankTransferExportService::FILTER_UNPAID, []))
            ->toThrow(AuthorizationException::class);
    }
});

it('supports export dialog filters and preserves canonical selection after cancel and download', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $unpaid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-UI-UNPAID'), $unit);
    $paid = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-UI-PAID'), $unit, [
        'payment_status' => PayrollPaymentStatus::Paid,
        'paid_at' => now(),
        'paid_by' => $actor->id,
    ]);
    $selectedIds = [$unpaid->id, $paid->id];
    $component = Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->call('setPayrollSelection', $unpaid->id, true)
        ->call('setPayrollSelection', $paid->id, true)
        ->call('openBankTransferExport')
        ->assertSet('bankTransferPaymentFilter', PayrollBankTransferExportService::FILTER_UNPAID)
        ->assertSet('bankTransferExportPreview.export_count', 1)
        ->assertSee('Export tidak mengubah status pembayaran.');

    expect(json_encode($component->get('bankTransferExportPreview')))->not->toContain('001234567890123456');

    $component->call('setBankTransferPaymentFilter', PayrollBankTransferExportService::FILTER_ALL)
        ->assertSet('bankTransferExportPreview.export_count', 2)
        ->assertSee('Pastikan tidak melakukan transfer ulang')
        ->call('closeBankTransferExport')
        ->assertSet('selectedPayrollIds', $selectedIds)
        ->assertSet('isBankTransferExportOpen', false)
        ->call('openBankTransferExport')
        ->call('downloadBankTransferExport')
        ->assertFileDownloaded('Transfer_Gaji_Desember_2026_Belum_Dibayar.xlsx')
        ->assertSet('selectedPayrollIds', $selectedIds)
        ->assertSet('isBankTransferExportOpen', false);
});

it('shows an empty export preview when selected payrolls are not eligible', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $draft = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-UI-DRAFT'), $unit, [
        'status' => PayrollStatus::Draft,
    ]);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->call('setPayrollSelection', $draft->id, true)
        ->call('openBankTransferExport')
        ->assertSet('bankTransferExportPreview.export_count', 0)
        ->assertSet('bankTransferExportPreview.ineligible_count', 1)
        ->assertSee('Payroll masih Draft.')
        ->assertSeeHtml('data-testid="download-bank-transfer-export" disabled');
});

it('shows a clear disabled export state when the entire selection is cash', function () {
    $actor = bankTransferUser();
    $unit = bankTransferUnit();
    $cash = bankTransferPayroll($actor, bankTransferEmployee($unit, 'NIP-UI-CASH'), $unit, [
        'bank_name' => null,
        'bank_account_number' => null,
        'bank_account_holder_name' => null,
        'bank_snapshot_at' => null,
    ]);

    Livewire::actingAs($actor)
        ->test(MonthlyPayrollManagement::class)
        ->set('month', 12)
        ->set('year', 2026)
        ->call('setPayrollSelection', $cash->id, true)
        ->call('openBankTransferExport')
        ->assertSet('bankTransferExportPreview.export_count', 0)
        ->assertSet('bankTransferExportPreview.cash_skipped_count', 1)
        ->assertSee('Metode pembayaran Tunai. Payroll dilewati dari export transfer bank.')
        ->assertSeeHtml('data-testid="download-bank-transfer-export" disabled');
});

it('rejects forged export actions from unauthorized Livewire actors', function () {
    $tu = bankTransferUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    Livewire::actingAs($tu)
        ->test(MonthlyPayrollManagement::class)
        ->assertForbidden();
});
