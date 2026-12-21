<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeImport;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeImportSpreadsheet;
use App\Services\EmployeeUnifiedTemplateSpreadsheet;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    Date::setTestNow('2026-12-17 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function e6Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);
}

/** @return array{rows: list<Row>, sheet_names: list<string>} */
function e6Workbook(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    $sheetNames = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheetNames[] = $sheet->getName();
            $rows = array_values(iterator_to_array($sheet->getRowIterator()));
        }
    } finally {
        $reader->close();
    }

    return ['rows' => $rows, 'sheet_names' => $sheetNames];
}

/** @return array{sheet: string, styles: string, workbook: string} */
function e6ArchiveParts(string $path): array
{
    $archive = new ZipArchive;
    expect($archive->open($path))->toBeTrue();

    try {
        return [
            'sheet' => (string) $archive->getFromName('xl/worksheets/sheet1.xml'),
            'styles' => (string) $archive->getFromName('xl/styles.xml'),
            'workbook' => (string) $archive->getFromName('xl/workbook.xml'),
        ];
    } finally {
        $archive->close();
    }
}

function e6ActiveReferences(): array
{
    $unit = SchoolUnit::factory()->create([
        'code' => 'YAYASAN',
        'name' => 'Yayasan, Pusat & Layanan',
        'is_active' => true,
    ]);
    $group = AttendanceGroup::factory()->create([
        'code' => 'guru-khusus',
        'name' => 'Guru, Khusus & Pendamping',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => true,
    ]);

    return [$unit, $group];
}

it('creates empty and filled templates with one identical 30-column worksheet', function () {
    e6ActiveReferences();
    $actor = e6Actor();
    $service = app(EmployeeUnifiedTemplateSpreadsheet::class);
    $emptyPath = $service->createEmpty($actor);
    $filledPath = $service->createFilled($actor);

    try {
        $empty = e6Workbook($emptyPath);
        $filled = e6Workbook($filledPath);
        $emptyXml = e6ArchiveParts($emptyPath);
        $document = new DOMDocument;
        $document->loadXML($emptyXml['sheet']);
        $xpath = new DOMXPath($document);
        $dataRows = $xpath->query('//*[local-name()="row" and number(@r) >= 2 and number(@r) <= 2001]');
        $dataTexts = $xpath->query('//*[local-name()="row" and number(@r) >= 2 and number(@r) <= 2001]//*[local-name()="t" and string-length(.) > 0]');

        expect($empty['sheet_names'])->toBe([EmployeeUnifiedTemplateSpreadsheet::DATA_SHEET])
            ->and($filled['sheet_names'])->toBe([EmployeeUnifiedTemplateSpreadsheet::DATA_SHEET])
            ->and($empty['rows'][0]->toArray())->toBe(EmployeeUnifiedTemplateSpreadsheet::HEADERS)
            ->and($filled['rows'][0]->toArray())->toBe(EmployeeUnifiedTemplateSpreadsheet::HEADERS)
            ->and(EmployeeUnifiedTemplateSpreadsheet::HEADERS)->toHaveCount(30)
            ->and($dataRows?->length)->toBe(EmployeeUnifiedTemplateSpreadsheet::MAX_ROWS)
            ->and($dataTexts?->length)->toBe(0)
            ->and($emptyXml['workbook'])->toContain('sheet name="DATA PEGAWAI"')
            ->and(substr_count($emptyXml['workbook'], '<sheet '))->toBe(1);
    } finally {
        @unlink($emptyPath);
        @unlink($filledPath);
    }
});

it('adds native dropdowns frozen panes autofilter text formats and hidden dynamic references', function () {
    e6ActiveReferences();
    SchoolUnit::factory()->create(['code' => 'INACTIVE', 'name' => 'Unit Nonaktif', 'is_active' => false]);
    AttendanceGroup::factory()->create(['code' => 'inactive', 'name' => 'Kelompok Nonaktif', 'is_active' => false]);
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createEmpty(e6Actor());

    try {
        $parts = e6ArchiveParts($path);

        expect($parts['sheet'])->toContain(
            '<dataValidations count="9">',
            'sqref="D2:D2001"',
            'sqref="H2:H2001"',
            'sqref="J2:J2001"',
            '<formula1>$A$2003:$A$2003</formula1>',
            '<formula1>$B$2003:$B$2003</formula1>',
            'Yayasan, Pusat &amp; Layanan',
            'Guru, Khusus &amp; Pendamping',
            '<autoFilter ref="A1:AD2001"/>',
            'xSplit="3"',
            'ySplit="1"',
            'topLeftCell="D2"',
            '<row r="2003" hidden="1"',
            '<formula1>"Guru,Karyawan"</formula1>',
        )->not->toContain('Unit Nonaktif', 'Kelompok Nonaktif', 'Staff')
            ->and($parts['styles'])->toContain('numFmtId="49"', 'formatCode="dd/mm/yyyy"');
    } finally {
        @unlink($path);
    }
});

it('exports current assignments biodata and bank data with lossless cell types for a super admin', function () {
    [$activeUnit, $activeGroup] = e6ActiveReferences();
    $inactivePrimary = SchoolUnit::factory()->create([
        'code' => 'OLD-PRIMARY',
        'name' => 'Unit Lama Nonaktif',
        'is_active' => false,
    ]);
    $historicalUnit = SchoolUnit::factory()->create([
        'code' => 'HISTORY',
        'name' => 'Riwayat Lama',
        'is_active' => true,
    ]);
    $inactiveCurrentGroup = AttendanceGroup::factory()->create([
        'code' => 'old-group',
        'name' => 'Kelompok Existing Nonaktif',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_active' => false,
    ]);
    $employee = Employee::factory()->create([
        'employee_number' => '001.002.003',
        'name' => 'Pegawai Lengkap',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru Kelas',
        'is_active' => true,
        'joined_at' => '2026-01-09',
        'national_id_number' => '0012345678901234',
        'gender' => EmployeeGender::Male,
        'birth_place' => 'Bekasi',
        'birth_date' => '2004-03-15',
        'employment_status' => EmployeeEmploymentStatus::Contract,
        'education_level' => EmployeeEducationLevel::S1,
        'education_major' => 'Pendidikan',
        'marital_status' => EmployeeMaritalStatus::Married,
        'spouse_name' => 'Pasangan Pegawai',
        'children_count' => 0,
        'personal_phone' => '081200000001',
        'personal_email' => 'pribadi@example.test',
        'domicile_address' => 'Jalan Contoh 1',
        'emergency_contact_name' => 'Kontak Darurat',
        'emergency_contact_relationship' => 'Saudara',
        'emergency_phone' => '080000000002',
        'created_at' => '2026-12-16 10:00:00',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $inactivePrimary->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $activeUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => false,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $historicalUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => '2026-01-01',
        'is_primary' => false,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $inactiveCurrentGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $activeGroup->id,
        'effective_from' => '2025-01-01',
        'effective_until' => '2026-01-01',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Syariah Indonesia',
        'account_number' => '001234567890',
        'account_holder_name' => 'Pegawai Lengkap',
        'is_active' => true,
    ]);
    $actor = e6Actor();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createFilled($actor);

    try {
        $row = e6Workbook($path)['rows'][1];
        $values = $row->toArray();

        expect($values)->toMatchArray([
            0 => 1,
            1 => '001.002.003',
            2 => 'Pegawai Lengkap',
            3 => 'Guru',
            5 => 'Aktif',
            7 => 'Unit Lama Nonaktif',
            8 => 'Yayasan, Pusat & Layanan',
            9 => 'Kelompok Existing Nonaktif',
            10 => '0012345678901234',
            11 => 'Laki-laki',
            14 => 'Kontrak',
            15 => 'S1',
            17 => 'Menikah',
            19 => 0,
            20 => '081200000001',
            25 => '080000000002',
            26 => 'Bank Syariah Indonesia',
            27 => '001234567890',
            28 => 'Pegawai Lengkap',
            29 => 'Aktif',
        ])->not->toContain('Riwayat Lama')
            ->and($row->cells[0])->toBeInstanceOf(NumericCell::class)
            ->and($row->cells[1])->toBeInstanceOf(StringCell::class)
            ->and($row->cells[6])->toBeInstanceOf(DateTimeCell::class)
            ->and($row->cells[10])->toBeInstanceOf(StringCell::class)
            ->and($row->cells[13])->toBeInstanceOf(DateTimeCell::class)
            ->and($row->cells[19])->toBeInstanceOf(NumericCell::class)
            ->and($row->cells[20])->toBeInstanceOf(StringCell::class)
            ->and($row->cells[25])->toBeInstanceOf(StringCell::class)
            ->and($row->cells[27])->toBeInstanceOf(StringCell::class)
            ->and($queries)->toHaveCount(6)
            ->and(collect($queries)->filter(fn (string $sql): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/', ltrim($sql)) === 1))->toBeEmpty();
    } finally {
        @unlink($path);
    }
});

it('exports complete bank cells for admin kepegawaian using one batch query', function () {
    e6ActiveReferences();
    $employee = Employee::factory()->create([
        'employee_number' => '0007',
        'name' => 'Pegawai Rahasia Bank',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank HR',
        'account_number' => '00009999',
        'account_holder_name' => 'Rahasia',
        'is_active' => false,
    ]);
    $actor = e6Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });
    $before = [
        Employee::query()->count(),
        EmployeeUnit::query()->count(),
        EmployeeAttendanceGroupAssignment::query()->count(),
        EmployeeBankAccount::query()->count(),
    ];
    $queryStart = count($queries);
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createFilled($actor);
    $exportQueries = array_slice($queries, $queryStart);

    try {
        $values = e6Workbook($path)['rows'][1]->toArray();

        expect(array_slice($values, 26, 4))->toBe(['Bank HR', '00009999', 'Rahasia', 'Nonaktif'])
            ->and(collect($exportQueries)->filter(fn (string $sql): bool => str_contains($sql, 'employee_bank_accounts')))->toHaveCount(1)
            ->and(collect($exportQueries)->filter(fn (string $sql): bool => preg_match('/^(insert|update|delete|replace|alter|create|drop)\b/', ltrim($sql)) === 1))->toBeEmpty()
            ->and($exportQueries)->toHaveCount(6)
            ->and([
                Employee::query()->count(),
                EmployeeUnit::query()->count(),
                EmployeeAttendanceGroupAssignment::query()->count(),
                EmployeeBankAccount::query()->count(),
            ])->toBe($before);
    } finally {
        @unlink($path);
    }
});

it('matches the website order using active status created_at and id descending', function () {
    e6ActiveReferences();
    Employee::factory()->create(['employee_number' => 'A-OLD', 'name' => 'Aktif Lama', 'is_active' => true, 'created_at' => '2026-01-01 00:00:00']);
    Employee::factory()->create(['employee_number' => 'N-NEW', 'name' => 'Nonaktif Baru', 'is_active' => false, 'created_at' => '2026-12-01 00:00:00']);
    Employee::factory()->create(['employee_number' => 'A-NEW', 'name' => 'Aktif Baru', 'is_active' => true, 'created_at' => '2026-12-01 00:00:00']);
    $actor = e6Actor();
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createFilled($actor);

    try {
        $rows = e6Workbook($path)['rows'];
        $websiteHtml = Livewire::actingAs($actor)->test(EmployeeManagement::class)->html();

        expect([$rows[1]->toArray()[1], $rows[2]->toArray()[1], $rows[3]->toArray()[1]])
            ->toBe(['A-NEW', 'A-OLD', 'N-NEW'])
            ->and(strpos($websiteHtml, 'A-NEW'))->toBeLessThan(strpos($websiteHtml, 'A-OLD'))
            ->and(strpos($websiteHtml, 'A-OLD'))->toBeLessThan(strpos($websiteHtml, 'N-NEW'));
    } finally {
        @unlink($path);
    }
});

it('filters the spreadsheet by current primary unit without duplicates or changing the website unit semantics', function () {
    e6ActiveReferences();
    $smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP', 'is_active' => true]);
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD', 'is_active' => true]);
    $activePrimary = Employee::factory()->create([
        'employee_number' => 'PRIMARY-ACTIVE',
        'name' => 'Primary SMP Aktif',
        'is_active' => true,
        'created_at' => '2026-01-01 00:00:00',
    ]);
    $inactivePrimary = Employee::factory()->create([
        'employee_number' => 'PRIMARY-INACTIVE',
        'name' => 'Primary SMP Nonaktif',
        'is_active' => false,
        'created_at' => '2026-12-01 00:00:00',
    ]);
    $additionalOnly = Employee::factory()->create([
        'employee_number' => 'ADDITIONAL-ONLY',
        'name' => 'Tambahan SMP',
        'is_active' => true,
    ]);
    $historicalPrimary = Employee::factory()->create([
        'employee_number' => 'HISTORICAL-PRIMARY',
        'name' => 'Riwayat SMP',
        'is_active' => true,
    ]);

    foreach ([$activePrimary, $inactivePrimary] as $employee) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $smp->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'is_primary' => true,
        ]);
    }

    EmployeeUnit::factory()->create([
        'employee_id' => $additionalOnly->id,
        'school_unit_id' => $sd->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $additionalOnly->id,
        'school_unit_id' => $smp->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => false,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $historicalPrimary->id,
        'school_unit_id' => $smp->id,
        'effective_from' => '2025-01-01',
        'effective_until' => '2026-01-01',
        'is_primary' => true,
    ]);
    $actor = e6Actor();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createFilled($actor, $smp);
    $exportQueryCount = count($queries);

    try {
        $rows = e6Workbook($path)['rows'];
        $numbers = [$rows[1]->toArray()[1], $rows[2]->toArray()[1]];
        $website = Livewire::actingAs($actor)
            ->test(EmployeeManagement::class)
            ->set('unitFilter', (string) $smp->id);

        expect($numbers)->toBe(['PRIMARY-ACTIVE', 'PRIMARY-INACTIVE'])
            ->and($numbers)->not->toContain('ADDITIONAL-ONLY', 'HISTORICAL-PRIMARY')
            ->and(array_count_values($numbers))->toBe(['PRIMARY-ACTIVE' => 1, 'PRIMARY-INACTIVE' => 1])
            ->and($exportQueryCount)->toBe(6)
            ->and($website->html())->toContain('PRIMARY-ACTIVE', 'PRIMARY-INACTIVE', 'ADDITIONAL-ONLY')
            ->not->toContain('HISTORICAL-PRIMARY');
    } finally {
        @unlink($path);
    }
});

it('downloads both templates with private filenames and lets the importer read the unified structure', function () {
    e6ActiveReferences();
    $actor = e6Actor();

    Livewire::actingAs($actor)
        ->test(EmployeeImport::class)
        ->set('templateUnitFilter', '999999')
        ->call('downloadEmptyTemplate')
        ->assertHasNoErrors()
        ->assertFileDownloaded('template-pegawai-terpadu-kosong.xlsx');

    Livewire::actingAs($actor)
        ->test(EmployeeImport::class)
        ->call('downloadFilledTemplate')
        ->assertFileDownloaded('Template-Pegawai-Semua-Unit.xlsx');

    $smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP', 'is_active' => true]);

    Livewire::actingAs($actor)
        ->test(EmployeeImport::class)
        ->set('templateUnitFilter', (string) $smp->id)
        ->call('downloadFilledTemplate')
        ->assertHasNoErrors()
        ->assertFileDownloaded('Template-Pegawai-SMP.xlsx');

    Livewire::actingAs($actor)
        ->test(EmployeeImport::class)
        ->set('templateUnitFilter', '999999')
        ->call('downloadFilledTemplate')
        ->assertHasErrors(['templateUnitFilter']);

    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createEmpty($actor);

    try {
        expect(app(EmployeeImportSpreadsheet::class)->read($path))->toBe([]);
    } finally {
        @unlink($path);
    }
});
