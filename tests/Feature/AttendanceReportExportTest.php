<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Http\Controllers\AttendanceReportExportController;
use App\Livewire\AttendanceReport;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceRecapService;
use App\Services\AttendanceRecapSpreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');
    $this->actingAs(attendanceExportUser());
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function attendanceExportUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    return $user;
}

function attendanceExportEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

function attendanceExportAssignUnit(Employee $employee, SchoolUnit $unit): EmployeeUnit
{
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
}

function attendanceExportSecurityGroup(): AttendanceGroup
{
    return AttendanceGroup::factory()->shift()->create([
        'code' => AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function attendanceExportAssignGroup(Employee $employee, AttendanceGroup $group): EmployeeAttendanceGroupAssignment
{
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
}

function attendanceExportAttendance(
    Employee $employee,
    string $workDate,
    ?string $checkInAt,
    ?string $checkOutAt,
    ?WorkShift $shift = null,
): EmployeeAttendance {
    $factory = $shift instanceof WorkShift
        ? EmployeeAttendance::factory()->selectedShift($shift, $workDate)
        : EmployeeAttendance::factory();

    return $factory->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => $shift instanceof WorkShift
            ? EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift)
            : EmployeeAttendance::regularOccurrenceKey($workDate),
        'scheduled_start_at' => $workDate.' 07:00:00',
        'scheduled_end_at' => $workDate.' 16:00:00',
        'check_in_at' => $checkInAt,
        'check_out_at' => $checkOutAt,
    ]);
}

function attendanceExportDecision(Employee $employee, string $date, AdministrativeAttendanceStatus $status): void
{
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $date,
        'administrative_status' => $status,
        'reason' => 'Keputusan final untuk pengujian export XLSX.',
    ]);
}

function attendanceExportCorrection(
    Employee $employee,
    EmployeeAttendance $attendance,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $attendance->work_shift_id,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => 'Koreksi sesi untuk pengujian XLSX.',
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
    ]);
}

function attendanceExportVirtualCorrection(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
        'administrative_status' => $status,
        'reason' => 'Koreksi virtual untuk pengujian XLSX.',
        'scheduled_start_at' => "{$workDate} {$shift->start_time}",
        'scheduled_end_at' => "{$workDate} {$shift->end_time}",
    ]);
}

function attendanceExportResponse(array $query = []): TestResponse
{
    return test()->get(route('attendance-report.export', array_merge([
        'period' => '2026-12',
    ], $query)));
}

function attendanceExportPath(TestResponse $response): string
{
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);

    return $response->baseResponse->getFile()->getPathname();
}

/** @return array<string, list<array<int, mixed>>> */
function attendanceExportWorkbook(string $path): array
{
    $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));
    $sheets = [];

    try {
        $reader->open($path);

        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = collect(iterator_to_array($sheet->getRowIterator()))
                ->map(fn ($row): array => $row->toArray())
                ->all();
        }
    } finally {
        $reader->close();
    }

    return $sheets;
}

/** @param list<array<int, mixed>> $rows */
function attendanceExportDataRows(array $rows): array
{
    return array_values(array_filter($rows, fn (array $row): bool => is_numeric($row[0] ?? null)));
}

/** @param list<array<int, mixed>> $rows */
function attendanceExportRowByName(array $rows, string $name): array
{
    foreach (attendanceExportDataRows($rows) as $row) {
        $value = (string) ($row[1] ?? '');

        if ($value === $name || str_starts_with($value, $name)) {
            return $row;
        }
    }

    throw new RuntimeException("Baris pegawai {$name} tidak ditemukan pada workbook.");
}

function attendanceExportWorksheetXml(string $path, int $sheetNumber = 1): string
{
    $archive = new ZipArchive;

    if ($archive->open($path) !== true) {
        return '';
    }

    $xml = $archive->getFromName("xl/worksheets/sheet{$sheetNumber}.xml");
    $archive->close();

    return is_string($xml) ? $xml : '';
}

/**
 * @return list<array{width:float,custom_width:bool,best_fit:bool}>
 */
function attendanceExportDateColumnSettings(string $path, int $sheetNumber, int $dateCount): array
{
    $sheet = simplexml_load_string(attendanceExportWorksheetXml($path, $sheetNumber));

    if ($sheet === false) {
        return [];
    }

    $definitions = [];

    foreach ($sheet->cols->col as $column) {
        $definitions[] = [
            'min' => (int) $column['min'],
            'max' => (int) $column['max'],
            'width' => (float) $column['width'],
            'custom_width' => in_array((string) $column['customWidth'], ['1', 'true'], true),
            'best_fit' => isset($column['bestFit']) && ! in_array((string) $column['bestFit'], ['0', 'false'], true),
        ];
    }

    return collect(range(4, 3 + $dateCount))
        ->map(function (int $columnIndex) use ($definitions): array {
            $definition = collect($definitions)->first(
                fn (array $candidate): bool => $columnIndex >= $candidate['min'] && $columnIndex <= $candidate['max'],
            );

            if (! is_array($definition)) {
                throw new RuntimeException("Pengaturan lebar kolom tanggal {$columnIndex} tidak ditemukan.");
            }

            return [
                'width' => $definition['width'],
                'custom_width' => $definition['custom_width'],
                'best_fit' => $definition['best_fit'],
            ];
        })
        ->all();
}

function attendanceExportStylesXml(string $path): string
{
    $archive = new ZipArchive;

    if ($archive->open($path) !== true) {
        return '';
    }

    $xml = $archive->getFromName('xl/styles.xml');
    $archive->close();

    return is_string($xml) ? $xml : '';
}

function attendanceExportColumnLetters(int $index): string
{
    $letters = '';
    $index++;

    while ($index > 0) {
        $letters = chr(65 + (($index - 1) % 26)).$letters;
        $index = intdiv($index - 1, 26);
    }

    return $letters;
}

function attendanceExportDateIndex(string $date): int
{
    return (int) CarbonImmutable::parse('2026-11-26', 'Asia/Jakarta')
        ->diffInDays(CarbonImmutable::parse($date, 'Asia/Jakarta'));
}

function attendanceExportDateColumn(string $date): int
{
    return 3 + attendanceExportDateIndex($date);
}

function attendanceExportCellRef(string $date, int $row = 9): string
{
    return attendanceExportColumnLetters(attendanceExportDateColumn($date)).$row;
}

/** @return list<string> */
function attendanceExportTimeLines(mixed $value): array
{
    if (! is_string($value) || $value === '') {
        return [];
    }

    return explode("\n", $value);
}

function attendanceExportCellFill(string $path, string $cellRef, int $sheetNumber = 1): ?string
{
    $sheet = simplexml_load_string(attendanceExportWorksheetXml($path, $sheetNumber));
    $styles = simplexml_load_string(attendanceExportStylesXml($path));

    if ($sheet === false || $styles === false) {
        return null;
    }

    foreach ($sheet->sheetData->row as $row) {
        foreach ($row->c as $cell) {
            if ((string) $cell['r'] !== $cellRef) {
                continue;
            }

            $styleIndex = (int) $cell['s'];
            $fillId = (int) $styles->cellXfs->xf[$styleIndex]['fillId'];

            return (string) ($styles->fills->fill[$fillId]->patternFill->fgColor['rgb'] ?? '');
        }
    }

    return null;
}

function attendanceExportDeleteResponse(TestResponse $response): void
{
    $path = attendanceExportPath($response);

    if (is_file($path)) {
        @unlink($path);
    }
}

it('registers the export route inside the private kepegawaian area', function () {
    $route = Route::getRoutes()->getByName('attendance-report.export');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('kepegawaian/laporan-absensi/export')
        ->and(route('attendance-report.export', absolute: false))->toBe('/kepegawaian/laporan-absensi/export')
        ->and($route->getActionName())->toBe(AttendanceReportExportController::class)
        ->and($route->gatherMiddleware())->toContain('auth', 'can:'.AttendanceRecapService::ABILITY);

    auth()->logout();

    $this->get(route('attendance-report.export', ['period' => '2026-12']))
        ->assertRedirect(route('login'));
});

it('downloads a valid private workbook for every authorized role', function (string $role, ?SchoolLevel $level) {
    if ($level !== null) {
        SchoolUnit::factory()->create(['code' => $level->value]);
    }

    $response = $this->actingAs(attendanceExportUser($role, ['school_level' => $level]))
        ->get(route('attendance-report.export', ['period' => '2026-12']))
        ->assertOk();

    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);

    expect(array_keys($sheets))->toBe([AttendanceRecapSpreadsheet::GENERAL_SHEET, AttendanceRecapSpreadsheet::SECURITY_SHEET])
        ->and($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toContain('laporan-absensi-2026-12.xlsx')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->baseResponse->shouldDeleteFileAfterSend())->toBeTrue()
        ->and(is_file($path))->toBeTrue();

    attendanceExportDeleteResponse($response);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, null],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD],
]);

it('rejects guests, ordinary admins, employees and inactive users from exporting', function (string $role, bool $isActive, string $outcome) {
    if ($role === User::ROLE_TU_UNIT) {
        SchoolUnit::factory()->create(['code' => SchoolLevel::SD->value]);
    }

    $response = $this->actingAs(attendanceExportUser($role, [
        'is_active' => $isActive,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]))->get(route('attendance-report.export', ['period' => '2026-12']));

    if ($outcome === 'employee-home') {
        $response->assertRedirect(route('employee.home'));

        return;
    }

    if ($outcome === 'login') {
        $response->assertRedirect(route('login'));

        return;
    }

    $response->assertForbidden();
})->with([
    'ordinary admin' => [User::ROLE_ADMIN, true, 'forbidden'],
    'employee' => [User::ROLE_EMPLOYEE, true, 'employee-home'],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false, 'login'],
]);

it('writes the institutional header, canonical period, one-column date headers and print setup', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $general = attendanceExportEmployee([
        'name' => 'Guru Header',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendanceExportAssignUnit($general, $unit);
    $satpam = attendanceExportEmployee(['name' => 'Satpam Header']);
    attendanceExportAssignUnit($satpam, $unit);
    attendanceExportAssignGroup($satpam, attendanceExportSecurityGroup());

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $generalRows = $sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $securityRows = $sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET];
    $generalXml = attendanceExportWorksheetXml($path, 1);
    $securityXml = attendanceExportWorksheetXml($path, 2);
    $generalDateSettings = attendanceExportDateColumnSettings($path, 1, 30);
    $securityDateSettings = attendanceExportDateColumnSettings($path, 2, 30);
    $generalDateHeaders = array_slice($generalRows[7], 3, 30);
    $securityDateHeaders = array_slice($securityRows[7], 3, 30);
    $totalStart = 3 + attendanceExportDateIndex('2026-12-25') + 1;

    expect($generalRows[1][0])->toBe('SIT ANNUR NURRAHIM')
        ->and($generalRows[2][0])->toBe('REKAP ABSENSI PEGAWAI')
        ->and($generalRows[3][0])->toBe('Kategori: Guru & Karyawan')
        ->and($generalRows[4][0])->toBe('Periode: 26 Nov 2026 – 25 Des 2026')
        ->and($generalRows[5][0])->toBe('Unit: Semua Unit')
        ->and($generalRows[7][0])->toBe('NO')
        ->and($generalRows[7][1])->toBe('NAMA')
        ->and($generalRows[7][2])->toBe('UNIT')
        ->and($generalRows[7][3])->toBe("KAMIS\n26 NOV")
        ->and($generalRows[7][attendanceExportDateColumn('2026-12-25')])->toBe("JUMAT\n25 DES")
        ->and(array_filter($generalDateHeaders, fn (mixed $header): bool => is_string($header) && $header !== ''))->toHaveCount(30)
        ->and(array_filter($securityDateHeaders, fn (mixed $header): bool => is_string($header) && $header !== ''))->toHaveCount(30)
        ->and($generalRows[8][3])->toBe('')
        ->and($generalRows[8][4])->toBe('')
        ->and($generalRows[7][$totalStart])->toBe('TOTAL')
        ->and($generalRows[8][$totalStart])->toBe('H')
        ->and($generalRows[8][$totalStart + 3])->toBe('A')
        ->and($securityRows[3][0])->toBe('Kategori: Satpam')
        ->and($securityRows[7][3])->toBe("KAMIS\n26 NOV")
        ->and($securityRows[8][3])->toBe('')
        ->and($generalXml)->toContain('<mergeCell ref="A7:A8"/>')
        ->and($generalXml)->toContain('<mergeCell ref="B7:B8"/>')
        ->and($generalXml)->toContain('<mergeCell ref="C7:C8"/>')
        ->and($generalXml)->toContain('<mergeCell ref="D7:D8"/>')
        ->and($generalXml)->not->toContain('<mergeCell ref="D7:E7"/>')
        ->and($generalXml)->toContain('orientation="landscape"')
        ->and($generalXml)->toContain('paperSize="14"')
        ->and($generalXml)->toContain('fitToWidth="1"')
        ->and($generalXml)->toContain('fitToHeight="0"')
        ->and($securityXml)->toContain('orientation="landscape"')
        ->and($securityXml)->toContain('paperSize="14"')
        ->and($securityXml)->toContain('fitToWidth="1"')
        ->and($securityXml)->toContain('fitToHeight="0"')
        ->and($generalXml)->toContain('<pane')
        ->and($securityXml)->toContain('<pane')
        ->and($securityXml)->toContain('<mergeCell ref="D7:D8"/>')
        ->and($securityXml)->not->toContain('IN 1')
        ->and($securityXml)->not->toContain('OUT 2')
        ->and(collect($generalDateSettings)->pluck('width')->unique()->values()->all())->toBe([9.0])
        ->and(collect($securityDateSettings)->pluck('width')->unique()->values()->all())->toBe([9.0])
        ->and(collect($generalDateSettings)->every('custom_width', true))->toBeTrue()
        ->and(collect($securityDateSettings)->every('custom_width', true))->toBeTrue()
        ->and(collect($generalDateSettings)->contains('best_fit', true))->toBeFalse()
        ->and(collect($securityDateSettings)->contains('best_fit', true))->toBeFalse()
        ->and($generalXml)->not->toContain('bestFit=')
        ->and($securityXml)->not->toContain('bestFit=');

    attendanceExportDeleteResponse($response);
});

it('keeps all thirty one date columns identical on both workbook sheets', function () {
    attendanceExportEmployee(['name' => 'Guru Lebar 31']);
    $satpam = attendanceExportEmployee(['name' => 'Satpam Lebar 31']);
    attendanceExportAssignGroup($satpam, attendanceExportSecurityGroup());

    $response = attendanceExportResponse(['period' => '2026-01']);
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $generalRows = $sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $securityRows = $sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET];

    foreach ([1, 2] as $sheetNumber) {
        $settings = attendanceExportDateColumnSettings($path, $sheetNumber, 31);
        $xml = attendanceExportWorksheetXml($path, $sheetNumber);

        expect($settings)->toHaveCount(31)
            ->and(collect($settings)->pluck('width')->unique()->values()->all())->toBe([9.0])
            ->and(collect($settings)->every('custom_width', true))->toBeTrue()
            ->and(collect($settings)->contains('best_fit', true))->toBeFalse()
            ->and($xml)->not->toContain('bestFit=')
            ->and($xml)->toContain(
                'orientation="landscape"',
                'paperSize="14"',
                'fitToWidth="1"',
                'fitToHeight="0"',
            );
    }

    expect(array_filter(array_slice($generalRows[7], 3, 31), fn (mixed $header): bool => is_string($header) && $header !== ''))->toHaveCount(31)
        ->and(array_filter(array_slice($securityRows[7], 3, 31), fn (mixed $header): bool => is_string($header) && $header !== ''))->toHaveCount(31)
        ->and($generalRows[7][3])->toBe("JUMAT\n26 DES")
        ->and($generalRows[7][33])->toBe("MINGGU\n25 JAN")
        ->and($securityRows[7][3])->toBe("JUMAT\n26 DES")
        ->and($securityRows[7][33])->toBe("MINGGU\n25 JAN");

    attendanceExportDeleteResponse($response);
});

it('exports every filtered employee beyond the web page size with per-sheet numbering and canonical sorting', function () {
    $generalEmployees = collect(range(1, 17))->map(function (int $index): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 08:00:00 Asia/Jakarta");

        return attendanceExportEmployee([
            'name' => 'Export General '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
    });
    $satpamGroup = attendanceExportSecurityGroup();
    $securityEmployees = collect(range(1, 4))->map(function (int $index) use ($satpamGroup): Employee {
        CarbonImmutable::setTestNow("2026-11-{$index} 09:00:00 Asia/Jakarta");
        $employee = attendanceExportEmployee([
            'name' => 'Export Satpam '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
        attendanceExportAssignGroup($employee, $satpamGroup);

        return $employee;
    });
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $generalRows = attendanceExportDataRows($sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET]);
    $securityRows = attendanceExportDataRows($sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET]);

    expect($generalRows)->toHaveCount(17)
        ->and($securityRows)->toHaveCount(4)
        ->and(array_map(fn (array $row): int => (int) $row[0], $generalRows))->toBe(range(1, 17))
        ->and(array_map(fn (array $row): int => (int) $row[0], $securityRows))->toBe(range(1, 4))
        ->and($generalRows[0][1])->toStartWith($generalEmployees->last()->name)
        ->and($generalRows[16][1])->toStartWith($generalEmployees->first()->name)
        ->and($securityRows[0][1])->toStartWith($securityEmployees->last()->name);

    attendanceExportDeleteResponse($response);
});

it('applies period unit employment type and name or NIP search filters on the server', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $match = attendanceExportEmployee([
        'name' => 'Guru Filter Cocok',
        'employee_number' => 'NIP-FILTER-COCOK',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $wrongType = attendanceExportEmployee([
        'name' => 'Guru Filter Staff',
        'employee_number' => 'NIP-FILTER-STAFF',
        'employment_type' => EmploymentType::Staff,
    ]);
    $wrongUnit = attendanceExportEmployee([
        'name' => 'Guru Filter SMP',
        'employee_number' => 'NIP-FILTER-SMP',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendanceExportAssignUnit($match, $sd);
    attendanceExportAssignUnit($wrongType, $sd);
    attendanceExportAssignUnit($wrongUnit, $smp);

    $response = attendanceExportResponse([
        'unit' => $sd->id,
        'employment_type' => EmploymentType::Teacher->value,
        'search' => 'NIP-FILTER',
    ]);
    $path = attendanceExportPath($response);
    $generalRows = attendanceExportDataRows(attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET]);
    attendanceExportDeleteResponse($response);

    expect($generalRows)->toHaveCount(1)
        ->and($generalRows[0][1])->toStartWith($match->name);

    $response = attendanceExportResponse(['search' => 'Filter Staff']);
    $path = attendanceExportPath($response);
    $generalRows = attendanceExportDataRows(attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET]);
    attendanceExportDeleteResponse($response);

    expect($generalRows)->toHaveCount(1)
        ->and($generalRows[0][1])->toStartWith($wrongType->name);
});

it('keeps the canonical 26-25 period and uses the filtered month in the filename', function () {
    $response = attendanceExportResponse(['period' => '2027-01']);
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $rows = $sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $lastDateIndex = (int) CarbonImmutable::parse('2026-12-26')->diffInDays(CarbonImmutable::parse('2027-01-25'));
    $totalStart = 3 + $lastDateIndex + 1;

    expect($response->headers->get('Content-Disposition'))->toContain('laporan-absensi-2027-01.xlsx')
        ->and($rows[4][0])->toBe('Periode: 26 Des 2026 – 25 Jan 2027')
        ->and($rows[7][3])->toBe("SABTU\n26 DES")
        ->and($rows[7][3 + $lastDateIndex])->toBe("SENIN\n25 JAN")
        ->and($rows[7][$totalStart])->toBe('TOTAL')
        ->and($rows[8][$totalStart])->toBe('H')
        ->and($rows[8][$totalStart + 3])->toBe('A');

    attendanceExportDeleteResponse($response);
});

it('scopes TU unit exports to its own unit and blocks URL unit tampering', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $sdEmployee = attendanceExportEmployee(['name' => 'Export TU SD']);
    $smpEmployee = attendanceExportEmployee(['name' => 'Export TU SMP']);
    attendanceExportAssignUnit($sdEmployee, $sd);
    attendanceExportAssignUnit($smpEmployee, $smp);
    $actor = attendanceExportUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $response = $this->actingAs($actor)
        ->get(route('attendance-report.export', ['period' => '2026-12']))
        ->assertOk();
    $path = attendanceExportPath($response);
    $rows = attendanceExportDataRows(attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET]);
    attendanceExportDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][1])->toStartWith($sdEmployee->name)
        ->and($rows[0][1])->not->toContain($smpEmployee->name);

    $this->actingAs($actor)
        ->get(route('attendance-report.export', ['period' => '2026-12', 'unit' => $smp->id]))
        ->assertForbidden();
});

it('renders dynamic general sessions stacked in one date column and preserves missing checkout', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendanceExportEmployee(['name' => 'Guru Multi Sesi']);
    attendanceExportAssignUnit($employee, $unit);
    $first = WorkShift::factory()->create([
        'school_unit_id' => $unit->id,
        'code' => 'PAGI',
        'start_time' => '07:00:00',
        'end_time' => '12:00:00',
        'ends_next_day' => false,
    ]);
    $second = WorkShift::factory()->create([
        'school_unit_id' => $unit->id,
        'code' => 'SIANG',
        'start_time' => '13:00:00',
        'end_time' => '18:00:00',
        'ends_next_day' => false,
    ]);
    attendanceExportAttendance($employee, '2026-12-25', '2026-12-25 06:55:00', '2026-12-25 12:02:00', $first);
    attendanceExportAttendance($employee, '2026-12-25', '2026-12-25 12:55:00', null, $second);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $row = attendanceExportRowByName($rows, $employee->name);
    $dateColumn = attendanceExportDateColumn('2026-12-25');
    $xml = attendanceExportWorksheetXml($path);

    expect($rows[7][$dateColumn])->toBe("JUMAT\n25 DES")
        ->and($rows[8][$dateColumn])->toBe('')
        ->and(attendanceExportTimeLines($row[$dateColumn]))->toBe(['06:55', '12:02', '12:55', '-'])
        ->and($row[count($row) - 5])->toBe(1)
        ->and($xml)->not->toContain('IN 1')
        ->and($xml)->not->toContain('OUT 1');

    attendanceExportDeleteResponse($response);
});

it('keeps satpam sessions stacked in one date column and preserves overnight checkout on work_date', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $satpamGroup = attendanceExportSecurityGroup();
    $employee = attendanceExportEmployee(['name' => 'Satpam Tiga Sesi']);
    attendanceExportAssignUnit($employee, $unit);
    attendanceExportAssignGroup($employee, $satpamGroup);
    $shifts = collect([
        ['code' => 'PAGI', 'start_time' => '07:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'SORE', 'start_time' => '13:00:00', 'end_time' => '18:00:00', 'ends_next_day' => false],
        ['code' => 'MALAM', 'start_time' => '23:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create([
        ...$attributes,
        'school_unit_id' => $unit->id,
    ]));
    attendanceExportAttendance($employee, '2026-12-25', '2026-12-25 06:55:00', '2026-12-25 12:02:00', $shifts[0]);
    attendanceExportAttendance($employee, '2026-12-25', '2026-12-25 12:55:00', null, $shifts[1]);
    attendanceExportAttendance($employee, '2026-12-25', '2026-12-25 22:55:00', '2026-12-26 07:02:00', $shifts[2]);
    $twoSession = attendanceExportEmployee(['name' => 'Satpam Dua Sesi']);
    attendanceExportAssignGroup($twoSession, $satpamGroup);
    attendanceExportAttendance($twoSession, '2026-12-24', '2026-12-24 06:50:00', '2026-12-24 11:58:00', $shifts[0]);
    attendanceExportAttendance($twoSession, '2026-12-24', '2026-12-24 12:50:00', '2026-12-24 17:58:00', $shifts[1]);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::SECURITY_SHEET];
    $row = attendanceExportRowByName($rows, $employee->name);
    $twoRow = attendanceExportRowByName($rows, $twoSession->name);
    $dateColumn = attendanceExportDateColumn('2026-12-25');
    $twoDateColumn = attendanceExportDateColumn('2026-12-24');
    $xml = attendanceExportWorksheetXml($path, 2);

    expect($rows[7][$dateColumn])->toBe("JUMAT\n25 DES")
        ->and($rows[8][$dateColumn])->toBe('')
        ->and(attendanceExportTimeLines($row[$dateColumn]))->toBe(['06:55', '12:02', '12:55', '-', '22:55', '07:02'])
        ->and(attendanceExportTimeLines($twoRow[$twoDateColumn]))->toBe(['06:50', '11:58', '12:50', '17:58'])
        ->and($row[count($row) - 5])->toBe(3)
        ->and($twoRow[count($twoRow) - 5])->toBe(2)
        ->and($xml)->not->toContain('IN 1')
        ->and($xml)->not->toContain('OUT 3')
        ->and($xml)->not->toContain('<mergeCell ref="D7:I7"/>');

    attendanceExportDeleteResponse($response);
});

it('exports mixed and virtual Satpam corrections from canonical session display lines', function () {
    $group = attendanceExportSecurityGroup();
    $ali = attendanceExportEmployee(['name' => 'Satpam Ali XLSX Mixed']);
    $other = attendanceExportEmployee(['name' => 'Satpam Izin Alfa XLSX']);
    $virtual = attendanceExportEmployee(['name' => 'Satpam Virtual XLSX']);
    attendanceExportAssignGroup($ali, $group);
    attendanceExportAssignGroup($other, $group);
    attendanceExportAssignGroup($virtual, $group);
    $morning = WorkShift::factory()->create([
        'code' => 'XLSX-MIXED-PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'ends_next_day' => false,
    ]);
    $evening = WorkShift::factory()->create([
        'code' => 'XLSX-MIXED-SORE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'ends_next_day' => false,
    ]);
    attendanceExportAttendance($ali, '2026-12-18', '2026-12-18 06:00:00', '2026-12-18 14:00:00', $morning);
    $corrected = attendanceExportAttendance($ali, '2026-12-18', '2026-12-18 16:00:00', '2026-12-18 22:00:00', $evening);
    attendanceExportCorrection($ali, $corrected, AdministrativeAttendanceStatus::Sick);

    foreach ([
        '2026-12-20' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-21' => AdministrativeAttendanceStatus::Absent,
    ] as $date => $status) {
        attendanceExportAttendance($other, $date, "{$date} 06:00:00", "{$date} 14:00:00", $morning);
        $corrected = attendanceExportAttendance($other, $date, "{$date} 16:00:00", "{$date} 22:00:00", $evening);
        attendanceExportCorrection($other, $corrected, $status);
    }

    foreach (AdministrativeAttendanceStatus::cases() as $index => $status) {
        $shift = WorkShift::factory()->create([
            'code' => 'XLSX-VIRTUAL-'.$index,
            'start_time' => str_pad((string) (6 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'end_time' => str_pad((string) (8 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'ends_next_day' => false,
        ]);
        attendanceExportVirtualCorrection($virtual, $shift, '2026-12-19', $status);
    }

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::SECURITY_SHEET];
    $aliRow = attendanceExportRowByName($rows, $ali->name);
    $otherRow = attendanceExportRowByName($rows, $other->name);
    $virtualRow = attendanceExportRowByName($rows, $virtual->name);
    $totalsStart = count($aliRow) - 5;

    expect(attendanceExportTimeLines($aliRow[attendanceExportDateColumn('2026-12-18')]))
        ->toBe(['06:00', '14:00', 'SAKIT'])
        ->and($aliRow[attendanceExportDateColumn('2026-12-18')])->not->toContain('16:00', '22:00')
        ->and(array_slice($aliRow, $totalsStart, 4))->toBe([1, 0, 1, 0])
        ->and(attendanceExportTimeLines($otherRow[attendanceExportDateColumn('2026-12-20')]))
        ->toBe(['06:00', '14:00', 'IZIN'])
        ->and($otherRow[attendanceExportDateColumn('2026-12-20')])->not->toContain('16:00', '22:00')
        ->and(attendanceExportTimeLines($otherRow[attendanceExportDateColumn('2026-12-21')]))
        ->toBe(['06:00', '14:00', 'ALFA'])
        ->and($otherRow[attendanceExportDateColumn('2026-12-21')])->not->toContain('16:00', '22:00')
        ->and(array_slice($otherRow, $totalsStart, 4))->toBe([2, 1, 0, 1])
        ->and(attendanceExportTimeLines($virtualRow[attendanceExportDateColumn('2026-12-19')]))
        ->toBe(['HADIR', 'IZIN', 'SAKIT', 'ALFA'])
        ->and(array_slice($virtualRow, $totalsStart, 4))->toBe([1, 1, 1, 1])
        ->and(attendanceExportWorksheetXml($path, 2))->toContain(
            'orientation="landscape"',
            'paperSize="14"',
            'fitToWidth="1"',
            'fitToHeight="0"',
        );

    attendanceExportDeleteResponse($response);
});

it('renders administrative HADIR without fake times and keeps I S A as final statuses only', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendanceExportEmployee([
        'name' => 'Guru Status Final',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendanceExportAssignUnit($employee, $unit);
    attendanceExportDecision($employee, '2026-12-06', AdministrativeAttendanceStatus::Present);
    attendanceExportDecision($employee, '2026-12-07', AdministrativeAttendanceStatus::Permitted);
    attendanceExportDecision($employee, '2026-12-08', AdministrativeAttendanceStatus::Sick);
    attendanceExportDecision($employee, '2026-12-09', AdministrativeAttendanceStatus::Absent);
    attendanceExportAttendance($employee, '2026-12-10', '2026-12-10 06:55:00', '2026-12-10 15:05:00');

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $row = attendanceExportRowByName($rows, $employee->name);
    $xml = attendanceExportWorksheetXml($path);
    $hadirRef = attendanceExportCellRef('2026-12-06');
    $izinRef = attendanceExportCellRef('2026-12-07');
    $sakitRef = attendanceExportCellRef('2026-12-08');
    $alfaRef = attendanceExportCellRef('2026-12-09');

    expect($row[1])->toBe('Guru Status Final')
        ->and($row[attendanceExportDateColumn('2026-12-06')])->toBe('HADIR')
        ->and($row[attendanceExportDateColumn('2026-12-07')])->toBe('IZIN')
        ->and($row[attendanceExportDateColumn('2026-12-08')])->toBe('SAKIT')
        ->and($row[attendanceExportDateColumn('2026-12-09')])->toBe('ALFA')
        ->and(attendanceExportTimeLines($row[attendanceExportDateColumn('2026-12-10')]))->toBe(['06:55', '15:05'])
        ->and($xml)->not->toContain('<mergeCell ref="'.attendanceExportColumnLetters(attendanceExportDateColumn('2026-12-06')).'9:'.attendanceExportColumnLetters(attendanceExportDateColumn('2026-12-06') + 1).'9"/>')
        ->and(attendanceExportCellFill($path, $izinRef))->toBe('DBEAFE')
        ->and(attendanceExportCellFill($path, $sakitRef))->toBe('FEF3C7')
        ->and(attendanceExportCellFill($path, $alfaRef))->toBe('FFE4E6')
        ->and(attendanceExportCellFill($path, $hadirRef))->toBe('D1FAE5');

    attendanceExportDeleteResponse($response);
});

it('keeps B question mark and dash canonical and calculates H I S A totals without counting sessions', function () {
    CarbonImmutable::setTestNow('2026-11-01 08:00:00 Asia/Jakarta');
    $older = attendanceExportEmployee(['name' => 'Pegawai Lama']);
    CarbonImmutable::setTestNow('2026-11-02 08:00:00 Asia/Jakarta');
    $newer = attendanceExportEmployee(['name' => 'Pegawai Baru']);
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');
    $shift = WorkShift::factory()->create();
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $newer->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
    $shiftGroup = AttendanceGroup::factory()->shift()->create([
        'code' => 'shift_general',
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    attendanceExportAssignGroup($older, $shiftGroup);
    attendanceExportAttendance($newer, '2026-12-06', '2026-12-06 06:55:00', '2026-12-06 15:05:00');
    attendanceExportDecision($newer, '2026-12-07', AdministrativeAttendanceStatus::Permitted);
    attendanceExportDecision($newer, '2026-12-08', AdministrativeAttendanceStatus::Sick);
    attendanceExportDecision($newer, '2026-12-09', AdministrativeAttendanceStatus::Absent);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $newerRow = attendanceExportRowByName($rows, $newer->name);
    $olderRow = attendanceExportRowByName($rows, $older->name);
    $totalsStart = count($newerRow) - 5;

    expect($newerRow[0])->toBe(1)
        ->and($olderRow[0])->toBe(2)
        ->and($newerRow[1])->toBe($newer->name)
        ->and($newerRow[$totalsStart])->toBe(1)
        ->and($newerRow[$totalsStart + 1])->toBe(1)
        ->and($newerRow[$totalsStart + 2])->toBe(1)
        ->and($newerRow[$totalsStart + 3])->toBe(1)
        ->and($olderRow[$totalsStart])->toBe(0)
        ->and($olderRow[$totalsStart + 3])->toBe(0)
        ->and($newerRow[attendanceExportDateColumn('2026-12-13')])->toBe('B')
        ->and($newerRow[attendanceExportDateColumn('2026-12-14')])->toBe('—')
        ->and($olderRow[attendanceExportDateColumn('2026-12-07')])->toBe('?');

    attendanceExportDeleteResponse($response);
});

it('creates both sheets with an explicit empty state when one or both categories have no employees', function () {
    attendanceExportEmployee(['name' => 'Hanya General']);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $securityRows = $sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET];
    attendanceExportDeleteResponse($response);

    expect(attendanceExportDataRows($securityRows))->toBeEmpty()
        ->and($securityRows[9][0])->toBe('Tidak ada pegawai yang sesuai dengan filter.');

    EmployeeUnit::query()->delete();
    Employee::query()->delete();

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    attendanceExportDeleteResponse($response);

    expect(array_keys($sheets))->toBe([AttendanceRecapSpreadsheet::GENERAL_SHEET, AttendanceRecapSpreadsheet::SECURITY_SHEET])
        ->and($sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET][9][0])->toBe('Tidak ada pegawai yang sesuai dengan filter.')
        ->and($sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET][9][0])->toBe('Tidak ada pegawai yang sesuai dengan filter.');
});

it('stores dangerous leading characters as literal strings instead of formulas', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendanceExportEmployee([
        'name' => '=HYPERLINK("http://example.com")',
        'employee_number' => '+NIP-FORMULA',
    ]);
    attendanceExportAssignUnit($employee, $unit);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $rows = attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET];
    $row = attendanceExportRowByName($rows, '=');
    $xml = attendanceExportWorksheetXml($path);

    expect($row[1])->toStartWith('=HYPERLINK("http://example.com")')
        ->and($xml)->not->toContain('<f>')
        ->and($xml)->not->toMatch('/<c[^>]*t="(?:str|e|b)"[^>]*>\s*=/');

    attendanceExportDeleteResponse($response);
});

it('does not write to the database while exporting and deletes temporary spools', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendanceExportEmployee(['name' => 'Guru Tanpa Tulis']);
    attendanceExportAssignUnit($employee, $unit);
    $spoolPattern = sys_get_temp_dir().'/'.AttendanceRecapSpreadsheet::TEMP_PREFIX.'spool-*';
    foreach (glob($spoolPattern) ?: [] as $existing) {
        @unlink($existing);
    }
    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = attendanceExportResponse();

    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $path = attendanceExportPath($response);

    expect(collect($queries)->pluck('query')->filter(
        fn (string $query): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/i', ltrim($query)) === 1,
    ))->toBeEmpty()
        ->and(glob($spoolPattern) ?: [])->toBe([])
        ->and(is_file($path))->toBeTrue();

    ob_start();
    $response->baseResponse->sendContent();
    ob_end_clean();

    expect(is_file($path))->toBeFalse();
});

it('keeps export queries and memory bounded for a realistic volume', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    collect(range(1, 24))->each(function (int $index) use ($unit): void {
        $employee = attendanceExportEmployee([
            'name' => 'Volume '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
        attendanceExportAssignUnit($employee, $unit);
        attendanceExportAttendance($employee, '2026-12-01', '2026-12-01 06:55:00', '2026-12-01 15:05:00');
    });
    memory_reset_peak_usage();
    $before = memory_get_peak_usage(true);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = attendanceExportResponse(['unit' => $unit->id]);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $peakDelta = memory_get_peak_usage(true) - $before;
    $path = attendanceExportPath($response);
    $rows = attendanceExportDataRows(attendanceExportWorkbook($path)[AttendanceRecapSpreadsheet::GENERAL_SHEET]);
    attendanceExportDeleteResponse($response);

    expect($rows)->toHaveCount(24)
        ->and(count($queries))->toBeLessThan(400)
        ->and($peakDelta)->toBeLessThan(128 * 1024 * 1024);
});

it('renders one export button that preserves the active filters without pagination state', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $html = Livewire::actingAs(attendanceExportUser())
        ->test(AttendanceReport::class)
        ->set('generalPage', 2)
        ->set('securityPage', 3)
        ->set('periodMonth', '2027-01')
        ->set('unitFilter', (string) $unit->id)
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('search', 'Nama & NIP')
        ->html();

    preg_match('/href="([^"]+)" data-testid="attendance-report-export"/', $html, $matches);
    $href = html_entity_decode($matches[1] ?? '', ENT_QUOTES);
    parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

    expect(substr_count($html, 'data-testid="attendance-report-export"'))->toBe(1)
        ->and($href)->toContain(route('attendance-report.export', absolute: false))
        ->and($query)->toMatchArray([
            'period' => '2027-01',
            'unit' => (string) $unit->id,
            'employment_type' => EmploymentType::Teacher->value,
            'search' => 'Nama & NIP',
        ])
        ->and($query)->not->toHaveKey('generalPage')
        ->and($query)->not->toHaveKey('securityPage')
        ->and($query)->not->toHaveKey('page');
});

it('applies the late cell style and appends the T total in the exported workbook', function () {
    $general = attendanceExportEmployee(['name' => 'Guru XLSX Telat']);
    attendanceExportAttendance($general, '2026-12-10', '2026-12-10 07:01:00', '2026-12-10 16:00:00');

    $satpam = attendanceExportEmployee(['name' => 'Satpam XLSX Telat']);
    attendanceExportAssignGroup($satpam, attendanceExportSecurityGroup());
    $lateShift = WorkShift::factory()->create([
        'code' => 'XLSX-LATE',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    attendanceExportAttendance($satpam, '2026-12-10', '2026-12-10 07:16:00', '2026-12-10 15:00:00', $lateShift);

    $response = attendanceExportResponse();
    $path = attendanceExportPath($response);
    $sheets = attendanceExportWorkbook($path);
    $generalRow = attendanceExportRowByName($sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET], $general->name);
    $securityRow = attendanceExportRowByName($sheets[AttendanceRecapSpreadsheet::SECURITY_SHEET], $satpam->name);
    $lateRef = attendanceExportCellRef('2026-12-10');

    expect(attendanceExportCellFill($path, $lateRef))->toBe('FECDD3')
        ->and(attendanceExportTimeLines($generalRow[attendanceExportDateColumn('2026-12-10')]))->toBe(['07:01', '16:00'])
        ->and($generalRow[count($generalRow) - 1])->toBe(1)
        ->and($securityRow[count($securityRow) - 1])->toBe(1)
        ->and($sheets[AttendanceRecapSpreadsheet::GENERAL_SHEET][8][count($generalRow) - 1])->toBe('T');

    attendanceExportDeleteResponse($response);
});
