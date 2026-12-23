<?php

use App\Enums\BillFrequency;
use App\Enums\SchoolLevel;
use App\Enums\StudentStatus;
use App\Http\Controllers\StudentExamEligibilityExportController;
use App\Http\Middleware\AddPrivateResponseHeaders;
use App\Livewire\StudentExamEligibility;
use App\Models\AcademicYear;
use App\Models\PaymentType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentAcademicEnrollment;
use App\Models\StudentBill;
use App\Models\StudentCategory;
use App\Models\StudentEligibilityConfig;
use App\Models\StudentExamRequirement;
use App\Models\User;
use App\Services\StudentExamEligibilityReportService;
use App\Services\StudentExamEligibilityReportSpreadsheet;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OpenSpout\Reader\SheetWithMergeCellsInterface;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

function exportEligibilityType(
    Student $student,
    string $name,
    SchoolLevel $level,
    int $classLevel,
    BillFrequency $frequency = BillFrequency::Yearly,
): PaymentType {
    $type = makeBillType($name);
    makeLevelDefault($type, $level);
    makeBillRate($type, $classLevel, 100_000, ['billing_frequency' => $frequency]);
    makeActiveSetting($student, $type);

    return $type;
}

function exportEligibilityRequirement(
    StudentEligibilityConfig $config,
    PaymentType $type,
    SchoolLevel $level,
    BillFrequency $frequency,
    float $percentage,
    ?string $startMonth = null,
    ?string $endMonth = null,
): StudentExamRequirement {
    return StudentExamRequirement::query()->create([
        'student_exam_id' => null,
        'student_eligibility_config_id' => $config->id,
        'school_level' => $level,
        'payment_type_id' => $type->id,
        'billing_frequency' => $frequency,
        'start_month' => $startMonth,
        'end_month' => $endMonth,
        'required_percentage' => $percentage,
        'is_active' => true,
    ]);
}

function exportEligibilityAdmin(string $role = User::ROLE_ADMIN, array $overrides = []): User
{
    return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $overrides));
}

/**
 * Buat siswa terdaftar pada kelas spesifik (nama + level) pada tahun ajaran aktif.
 *
 * @return array{0: Student, 1: SchoolClass, 2: AcademicYear}
 */
function exportEligibilityClassStudent(string $className, int $classLevel, string $studentName): array
{
    $academicYear = AcademicYear::query()->firstOrCreate(
        ['year' => '2026/2027'],
        ['is_active' => true, 'start_date' => '2026-07-01', 'end_date' => '2027-06-30'],
    );
    $class = SchoolClass::query()->firstOrCreate(['name' => $className], ['level' => $classLevel]);
    $student = Student::factory()->create(['class_id' => $class->id, 'nama_lengkap' => $studentName]);
    StudentAcademicEnrollment::query()->create([
        'student_id' => $student->id,
        'academic_year_id' => $academicYear->id,
        'school_class_id' => $class->id,
        'status' => 'active',
    ]);

    return [$student, $class, $academicYear];
}

function exportEligibilityPath(TestResponse $response): string
{
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);

    return $response->baseResponse->getFile()->getPathname();
}

/** @return array<string, array{rows: list<array<int, mixed>>, merge_cells: list<string>}> */
function exportEligibilityWorkbook(string $path): array
{
    $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true, SHOULD_LOAD_MERGE_CELLS: true));
    $sheets = [];

    try {
        $reader->open($path);

        foreach ($reader->getSheetIterator() as $sheet) {
            $mergeCells = $sheet instanceof SheetWithMergeCellsInterface ? $sheet->getMergeCells() : [];

            $sheets[$sheet->getName()] = [
                'rows' => collect(iterator_to_array($sheet->getRowIterator()))
                    ->map(fn ($row): array => $row->toArray())
                    ->all(),
                'merge_cells' => $mergeCells,
            ];
        }
    } finally {
        $reader->close();
    }

    return $sheets;
}

/** @param list<array<int, mixed>> $rows */
function exportEligibilityDataRows(array $rows): array
{
    return array_values(array_filter($rows, fn (array $row): bool => is_numeric($row[0] ?? null)));
}

function exportEligibilityWorksheetXml(string $path, int $sheetNumber = 1): string
{
    $archive = new ZipArchive;

    if ($archive->open($path) !== true) {
        return '';
    }

    $xml = $archive->getFromName("xl/worksheets/sheet{$sheetNumber}.xml");
    $archive->close();

    return is_string($xml) ? $xml : '';
}

function exportEligibilityDeleteResponse(TestResponse $response): void
{
    $path = exportEligibilityPath($response);

    if (is_file($path)) {
        @unlink($path);
    }
}

it('registers the private export route and rejects guests', function () {
    $route = Route::getRoutes()->getByName('siswa.exam-eligibility.export');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('siswa/kelayakan-kartu-ujian/export')
        ->and(route('siswa.exam-eligibility.export', absolute: false))->toBe('/siswa/kelayakan-kartu-ujian/export')
        ->and($route->getActionName())->toBe(StudentExamEligibilityExportController::class)
        ->and($route->gatherMiddleware())->toContain('auth', AddPrivateResponseHeaders::class);

    auth()->logout();

    $this->get(route('siswa.exam-eligibility.export'))->assertRedirect(route('login'));
});

it('downloads a valid private workbook with the canonical header and filename', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student, $class] = makeEnrolledStudent(SchoolLevel::SMP);
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($student, 'SPP Dasar', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    makeYearlyBill($student, $type, 1_000_000);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];

    expect(array_keys(exportEligibilityWorkbook($path)))->toBe([StudentExamEligibilityReportSpreadsheet::SHEET_NAME])
        ->and($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toContain('laporan-kelayakan-ujian-2026-2027.xlsx')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->baseResponse->shouldDeleteFileAfterSend())->toBeTrue()
        ->and($rows[1][0])->toBe('LAPORAN KELAYAKAN UJIAN')
        ->and($rows[2][0])->toBe('Tahun Ajaran: 2026/2027')
        ->and($rows[2][2])->toBe('Jenjang: Semua Jenjang')
        ->and($rows[3][0])->toBe('Status Kelayakan: Semua Status')
        ->and($rows[4])->toBe(['NO', 'NAMA SISWA', 'KELAS', 'KATEGORI', 'TAGIHAN', 'PERIODE', 'SISA TAGIHAN', 'TOTAL'])
        ->and($sheet['merge_cells'])->toContain('A1:H1', 'A2:B2', 'C2:D2', 'E2:F2', 'G2:H2', 'A3:D3', 'E3:H3');

    $dataRows = exportEligibilityDataRows($rows);

    expect($dataRows)->toHaveCount(1)
        ->and($dataRows[0][1])->toBe($student->nama_lengkap)
        ->and($dataRows[0][4])->toBe('SPP Dasar')
        ->and($dataRows[0][5])->toBe('Tahun Ajaran 2026/2027')
        ->and($dataRows[0][6])->toBe(1_000_000)
        ->and($dataRows[0][7])->toBe(1_000_000);

    expect($rows[6][0])->toBe('GRAND TOTAL')
        ->and($rows[6][7])->toBe(1_000_000)
        ->and($sheet['merge_cells'])->toContain('A6:G6');

    exportEligibilityDeleteResponse($response);
});

it('exports the aggregated threshold shortfall for all last-year arrears bills', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student, , $academicYear] = exportEligibilityClassStudent('SMP 8 Export Arrears', 8, 'Siswa Arrears Export');
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = makeBillType('Tagihan Tahun Lalu');
    $type->update(['system_key' => PaymentType::SYSTEM_KEY_LAST_YEAR_ARREARS]);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::OneTime, 50);
    $firstBill = makeOneTimeBill($student, $type, 1_000_000, '2024/2025');
    $secondBill = makeOneTimeBill($student, $type, 500_000, '2025/2026');

    $response = $this->get(route('siswa.exam-eligibility.export', ['tahun' => $academicYear->id]))
        ->assertOk();
    $path = exportEligibilityPath($response);

    try {
        $rows = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows'];
        $dataRows = exportEligibilityDataRows($rows);

        expect($dataRows)->toHaveCount(1)
            ->and($dataRows[0][4])->toBe('Tagihan Tahun Lalu')
            ->and($dataRows[0][6])->toBe(750_000)
            ->and($dataRows[0][7])->toBe(750_000);
    } finally {
        @unlink($path);
    }
});

it('blocks TU unit from exporting through the boundary', function () {
    $this->actingAs(exportEligibilityAdmin(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SMP]))
        ->get(route('siswa.exam-eligibility.export'))
        ->assertRedirect(route('tu.pending'));
});

it('uses the same active-year student population as the eligibility page', function () {
    $admin = exportEligibilityAdmin();
    [$activeStudent, $class, $activeYear] = exportEligibilityClassStudent('SMP 8 Export Status', 8, 'Siswa Aktif Export');
    $transferredStudent = Student::factory()->create([
        'class_id' => $class->id,
        'status' => StudentStatus::Transferred->value,
        'nama_lengkap' => 'Siswa Pindah Export',
    ]);
    $graduatedStudent = Student::factory()->create([
        'class_id' => $class->id,
        'status' => StudentStatus::Graduated->value,
        'nama_lengkap' => 'Siswa Lulus Export',
    ]);

    foreach ([$transferredStudent, $graduatedStudent] as $student) {
        StudentAcademicEnrollment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $activeYear->id,
            'school_class_id' => $class->id,
            'status' => 'active',
        ]);
    }

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($activeStudent, 'Status Export SPP', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    makeYearlyBill($activeStudent, $type, 100_000);

    $report = app(StudentExamEligibilityReportService::class)->generate(
        $admin,
        '',
        SchoolLevel::SMP->value,
        null,
        '',
        '',
        $activeYear->id,
    );

    expect(collect($report['rows'])->pluck('name')->all())
        ->toBe([$activeStudent->nama_lengkap])
        ->not->toContain($transferredStudent->nama_lengkap)
        ->not->toContain($graduatedStudent->nama_lengkap);
});

it('scopes a TU unit report to its own jenjang at the service boundary', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$sdStudent] = makeEnrolledStudent(SchoolLevel::SD);
    [$smpStudent] = makeEnrolledStudent(SchoolLevel::SMP);

    $sdConfig = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SD]);
    $smpConfig = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $sdType = exportEligibilityType($sdStudent, 'SPP SD Scope', SchoolLevel::SD, 5);
    $smpType = exportEligibilityType($smpStudent, 'SPP SMP Scope', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($sdConfig, $sdType, SchoolLevel::SD, BillFrequency::Yearly, 100);
    exportEligibilityRequirement($smpConfig, $smpType, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    makeYearlyBill($sdStudent, $sdType, 500_000);
    makeYearlyBill($smpStudent, $smpType, 700_000);

    $tu = exportEligibilityAdmin(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $report = app(StudentExamEligibilityReportService::class)->generate(
        $tu,
        '',
        '',
        null,
        '',
        '',
        null,
    );

    expect(collect($report['rows'])->pluck('name')->all())->toBe([$sdStudent->nama_lengkap])
        ->and(collect($report['rows'])->pluck('name')->all())->not->toContain($smpStudent->nama_lengkap);
});

it('exports every filtered student beyond the fifteen row page with continuous numbering', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$first] = makeEnrolledStudent(SchoolLevel::SMP);
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($first, 'SPP Massal', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);

    $names = [];

    foreach (range(1, 17) as $index) {
        $name = 'SISWA EXPORT '.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        $names[] = $name;

        if ($index === 1) {
            $student = $first;
        } else {
            [$student] = makeEnrolledStudent(SchoolLevel::SMP);
        }

        $student->forceFill(['nama_lengkap' => $name])->save();
        makeYearlyBill($student, $type, 1_000_000);
    }

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(17)
        ->and(array_map(fn (array $row): int => (int) $row[0], $rows))->toBe(range(1, 17))
        ->and(collect($rows)->pluck('1')->sort()->values()->all())->toBe(collect($names)->sort()->values()->all());
});

it('applies jenjang and kelas filters on the server', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$sdStudent, $sdClass] = makeEnrolledStudent(SchoolLevel::SD);
    [$smpStudent, $smpClass] = makeEnrolledStudent(SchoolLevel::SMP);

    $sdConfig = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SD]);
    $smpConfig = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $sdType = exportEligibilityType($sdStudent, 'SPP SD Filter', SchoolLevel::SD, 5);
    $smpType = exportEligibilityType($smpStudent, 'SPP SMP Filter', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($sdConfig, $sdType, SchoolLevel::SD, BillFrequency::Yearly, 100);
    exportEligibilityRequirement($smpConfig, $smpType, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    makeYearlyBill($sdStudent, $sdType, 500_000);
    makeYearlyBill($smpStudent, $smpType, 700_000);

    $response = $this->get(route('siswa.exam-eligibility.export', ['jenjang' => SchoolLevel::SMP->value]))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe([$smpStudent->nama_lengkap]);

    $response = $this->get(route('siswa.exam-eligibility.export', ['jenjang' => SchoolLevel::SMP->value, 'kelas' => $smpClass->id]))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe([$smpStudent->nama_lengkap]);
});

it('applies kategori and search filters on the server', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$categorized] = makeEnrolledStudent(SchoolLevel::SMP);
    [$normal] = makeEnrolledStudent(SchoolLevel::SMP);
    $categorized->forceFill(['nama_lengkap' => 'ANAK GURU EXPORT'])->save();
    $normal->forceFill(['nama_lengkap' => 'SISWA REGULER EXPORT'])->save();

    $category = StudentCategory::query()->firstOrCreate(
        ['code' => 'anak_guru_export'],
        ['name' => 'Anak Guru Export', 'is_active' => true],
    );
    $categorized->categories()->attach($category->id);

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($categorized, 'SPP Kategori', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    makeYearlyBill($categorized, $type, 500_000);
    makeYearlyBill($normal, $type, 700_000);

    $response = $this->get(route('siswa.exam-eligibility.export', ['kategori' => 'anak_guru_export']))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['ANAK GURU EXPORT'])
        ->and($rows[0][3])->toBe('Anak Guru Export');

    $response = $this->get(route('siswa.exam-eligibility.export', ['kategori' => 'normal']))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['SISWA REGULER EXPORT'])
        ->and($rows[0][3])->toBe('Siswa Normal');

    $response = $this->get(route('siswa.exam-eligibility.export', ['search' => 'Anak Guru']))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['ANAK GURU EXPORT']);
});

it('applies the status filter and evaluates the selected academic year', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$eligible] = makeEnrolledStudent(SchoolLevel::SMP);
    [$notEligible] = makeEnrolledStudent(SchoolLevel::SMP);
    $eligible->forceFill(['nama_lengkap' => 'LUNAS EXPORT'])->save();
    $notEligible->forceFill(['nama_lengkap' => 'NUNGGAK EXPORT'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($eligible, 'SPP Status', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    payActiveBill(makeYearlyBill($eligible, $type, 1_000_000), 1_000_000);
    makeYearlyBill($notEligible, $type, 1_000_000);

    $response = $this->get(route('siswa.exam-eligibility.export', ['status' => 'eligible']))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['LUNAS EXPORT'])
        ->and($rows[0][4])->toBe('Tidak ada tagihan belum terpenuhi')
        ->and($rows[0][6])->toBe(0);

    $response = $this->get(route('siswa.exam-eligibility.export', ['status' => 'not_eligible']))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['NUNGGAK EXPORT']);

    $otherYear = AcademicYear::query()->create([
        'year' => '2027/2028',
        'is_active' => false,
        'start_date' => '2027-07-01',
        'end_date' => '2028-06-30',
    ]);

    $response = $this->get(route('siswa.exam-eligibility.export', ['tahun' => $otherYear->id]))->assertOk();
    $sheet = exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    exportEligibilityDeleteResponse($response);

    expect(exportEligibilityDataRows($sheet['rows']))->toBe([])
        ->and($sheet['rows'][5][0])->toBe('GRAND TOTAL')
        ->and($sheet['rows'][5][7])->toBe(0);
});

it('merges student identity cells vertically for multi-row students', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student, $class] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($student, 'SPP Multi Bulan', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-09-01');
    makeMonthlyBill($student, $type, 100_000, 8, 2026);
    makeMonthlyBill($student, $type, 120_000, 9, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];
    exportEligibilityDeleteResponse($response);

    expect($sheet['merge_cells'])->toContain('A5:A6', 'B5:B6', 'C5:C6', 'D5:D6', 'H5:H6')
        ->and($sheet['merge_cells'])->not->toContain('E5:E6')
        ->and($rows[5][0])->toBe(1)
        ->and($rows[5][1])->toBe($student->nama_lengkap)
        ->and($rows[5][4])->toBe('SPP Multi Bulan')
        ->and($rows[5][5])->toBe('Agustus 2026')
        ->and($rows[5][6])->toBe(100_000)
        ->and($rows[5][7])->toBe(220_000)
        ->and($rows[6][0])->toBe('')
        ->and($rows[6][5])->toBe('September 2026')
        ->and($rows[6][6])->toBe(120_000)
        ->and($rows[6][7])->toBe('')
        ->and($sheet['merge_cells'])->toContain('A7:G7')
        ->and($rows[7][0])->toBe('GRAND TOTAL')
        ->and($rows[7][7])->toBe(220_000);
});

it('writes native numeric cells with whole and fractional amounts', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$whole] = makeEnrolledStudent(SchoolLevel::SMP);
    [$fractional] = makeEnrolledStudent(SchoolLevel::SMP);
    $whole->forceFill(['nama_lengkap' => 'BULAT EXPORT'])->save();
    $fractional->forceFill(['nama_lengkap' => 'PECAHAN EXPORT'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($whole, 'SPP Numerik', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);

    StudentBill::query()->create([
        'student_id' => $whole->id,
        'payment_type_id' => $type->id,
        'amount' => 1_000_000,
        'academic_year' => '2026/2027',
        'billing_frequency' => 'yearly',
    ]);
    StudentBill::query()->create([
        'student_id' => $fractional->id,
        'payment_type_id' => $type->id,
        'amount' => 1_234_567.89,
        'academic_year' => '2026/2027',
        'billing_frequency' => 'yearly',
    ]);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    $xml = exportEligibilityWorksheetXml($path);
    exportEligibilityDeleteResponse($response);

    $byName = collect($rows)->keyBy(fn (array $row): string => (string) $row[1]);

    expect($byName['BULAT EXPORT'][6])->toBe(1_000_000)
        ->and(is_int($byName['BULAT EXPORT'][6]))->toBeTrue()
        ->and($byName['PECAHAN EXPORT'][6])->toBe(1_234_567.89)
        ->and(is_float($byName['PECAHAN EXPORT'][6]))->toBeTrue()
        ->and($xml)->toContain('<v>1234567.89</v>');
});

it('excludes fully paid bills and lists only the remaining unpaid bill', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($student, 'SPP Sebagian', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-09-01');
    payActiveBill(makeMonthlyBill($student, $type, 100_000, 8, 2026), 100_000);
    makeMonthlyBill($student, $type, 100_000, 9, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][5])->toBe('September 2026')
        ->and($rows[0][6])->toBe(100_000)
        ->and($rows[0][7])->toBe(100_000);
});

it('reports a pooled shortfall relative to the minimum instead of summing member arrears', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $book = exportEligibilityType($student, 'Uang Buku', SchoolLevel::SMP, 8);
    $activity = exportEligibilityType($student, 'Uang Kegiatan', SchoolLevel::SMP, 8);
    $pooled = exportEligibilityRequirement($config, $book, SchoolLevel::SMP, BillFrequency::Yearly, 50);
    $pooled->pooledPaymentTypes()->attach([$book->id, $activity->id]);
    payActiveBill(makeYearlyBill($student, $book, 1_000_000), 600_000);
    makeYearlyBill($student, $activity, 1_000_000);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][4])->toBe('Uang Buku + Uang Kegiatan')
        ->and($rows[0][6])->toBe(400_000)
        ->and($rows[0][6])->not->toBe(1_400_000);
});

it('ignores pooled members without bills when calculating the existing-bill shortfall', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $book = exportEligibilityType($student, 'Uang Buku', SchoolLevel::SMP, 8);
    $activity = exportEligibilityType($student, 'Uang Kegiatan', SchoolLevel::SMP, 8);
    $pooled = exportEligibilityRequirement($config, $book, SchoolLevel::SMP, BillFrequency::Yearly, 50);
    $pooled->pooledPaymentTypes()->attach([$book->id, $activity->id]);
    makeYearlyBill($student, $book, 1_000_000);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][4])->toBe('Uang Buku + Uang Kegiatan')
        ->and($rows[0][6])->toBe(500_000)
        ->and($rows[0][7])->toBe(500_000);
});

it('exports only the neutral fallback when a non-pooled bill is missing', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = exportEligibilityType($student, 'SPP Tanpa Tagihan', SchoolLevel::SMP, 8);
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook(exportEligibilityPath($response))[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][4])->toBe('Tidak ada tagihan belum terpenuhi')
        ->and($rows[0][6])->toBe(0);
});

it('renders one export button preserving the active filters', function () {
    $this->actingAs(exportEligibilityAdmin());
    makeEnrolledStudent(SchoolLevel::SMP);

    $html = Livewire::test(StudentExamEligibility::class)
        ->set('search', 'cari & NIS')
        ->set('filterLevel', SchoolLevel::SMP->value)
        ->set('filterCategory', 'normal')
        ->set('filterStatus', 'not_eligible')
        ->html();

    preg_match('/href="([^"]+)" data-testid="exam-eligibility-export"/', $html, $matches);
    $href = html_entity_decode($matches[1] ?? '', ENT_QUOTES);
    parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

    expect(substr_count($html, 'data-testid="exam-eligibility-export"'))->toBe(1)
        ->and($href)->toContain(route('siswa.exam-eligibility.export', absolute: false))
        ->and($query)->toMatchArray([
            'search' => 'cari & NIS',
            'jenjang' => SchoolLevel::SMP->value,
            'kategori' => 'normal',
            'status' => 'not_eligible',
        ])
        ->and($query)->not->toHaveKey('page');
});

it('groups SPP Ekskul and OSIS monthly components into one SPP row', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $ekskul = exportEligibilityType($student, 'Ekskul', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $osis = exportEligibilityType($student, 'OSIS', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $ekskul, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $osis, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    makeMonthlyBill($student, $spp, 970_000, 8, 2026);
    makeMonthlyBill($student, $ekskul, 53_000, 8, 2026);
    makeMonthlyBill($student, $osis, 5_000, 8, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];
    exportEligibilityDeleteResponse($response);

    expect(exportEligibilityDataRows($rows))->toHaveCount(1)
        ->and($rows[5][4])->toBe('SPP')
        ->and($rows[5][5])->toBe('Agustus 2026')
        ->and($rows[5][6])->toBe(1_028_000)
        ->and($rows[5][7])->toBe(1_028_000)
        ->and($rows[6][0])->toBe('GRAND TOTAL')
        ->and($rows[6][7])->toBe(1_028_000)
        ->and($sheet['merge_cells'])->not->toContain('A5:A6');
});

it('labels the grouped monthly row as SPP when only Ekskul has a balance', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $ekskul = exportEligibilityType($student, 'Ekskul', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $osis = exportEligibilityType($student, 'OSIS', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $ekskul, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $osis, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    payActiveBill(makeMonthlyBill($student, $spp, 970_000, 8, 2026), 970_000);
    makeMonthlyBill($student, $ekskul, 53_000, 8, 2026);
    payActiveBill(makeMonthlyBill($student, $osis, 5_000, 8, 2026), 5_000);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][4])->toBe('SPP')
        ->and($rows[0][6])->toBe(53_000);
});

it('labels the grouped monthly row as SPP when only OSIS has a balance', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $ekskul = exportEligibilityType($student, 'Ekskul', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $osis = exportEligibilityType($student, 'OSIS', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $ekskul, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $osis, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    payActiveBill(makeMonthlyBill($student, $spp, 970_000, 8, 2026), 970_000);
    payActiveBill(makeMonthlyBill($student, $ekskul, 53_000, 8, 2026), 53_000);
    makeMonthlyBill($student, $osis, 5_000, 8, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect($rows)->toHaveCount(1)
        ->and($rows[0][4])->toBe('SPP')
        ->and($rows[0][6])->toBe(5_000);
});

it('keeps SPP monthly rows chronological and does not merge different months', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $ekskul = exportEligibilityType($student, 'Ekskul', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-10-01', '2026-12-01');
    exportEligibilityRequirement($config, $ekskul, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-10-01', '2026-12-01');

    foreach ([10, 11, 12] as $month) {
        makeMonthlyBill($student, $spp, 970_000, $month, 2026);
        makeMonthlyBill($student, $ekskul, 53_000, $month, 2026);
    }

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];
    exportEligibilityDeleteResponse($response);

    expect($sheet['merge_cells'])->toContain('A5:A7')
        ->and($rows[5][4])->toBe('SPP')
        ->and($rows[5][5])->toBe('Oktober 2026')
        ->and($rows[5][6])->toBe(1_023_000)
        ->and($rows[6][5])->toBe('November 2026')
        ->and($rows[6][6])->toBe(1_023_000)
        ->and($rows[7][5])->toBe('Desember 2026')
        ->and($rows[7][6])->toBe(1_023_000)
        ->and($rows[8][0])->toBe('GRAND TOTAL')
        ->and($rows[8][7])->toBe(3_069_000);
});

it('keeps non SPP monthly and yearly bills separate and after the SPP group', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $buku = exportEligibilityType($student, 'Uang Buku', SchoolLevel::SMP, 8, BillFrequency::Yearly);
    $jemputan = exportEligibilityType($student, 'Jemputan', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $buku, SchoolLevel::SMP, BillFrequency::Yearly, 100);
    exportEligibilityRequirement($config, $jemputan, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    makeMonthlyBill($student, $spp, 970_000, 8, 2026);
    makeYearlyBill($student, $buku, 1_000_000);
    makeMonthlyBill($student, $jemputan, 500_000, 8, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];
    exportEligibilityDeleteResponse($response);

    expect($rows[5][4])->toBe('SPP')
        ->and($rows[5][6])->toBe(970_000)
        ->and($rows[6][4])->toBe('Uang Buku')
        ->and($rows[6][6])->toBe(1_000_000)
        ->and($rows[7][4])->toBe('Jemputan')
        ->and($rows[7][6])->toBe(500_000)
        ->and($rows[8][0])->toBe('GRAND TOTAL')
        ->and($rows[8][7])->toBe(2_470_000)
        ->and($sheet['merge_cells'])->toContain('A5:A7');
});

it('does not export a missing monthly SPP component', function () {
    $this->actingAs(exportEligibilityAdmin());
    [$student] = makeEnrolledStudent(SchoolLevel::SMP);
    $student->forceFill(['entry_date' => '2026-07-01', 'created_at' => '2026-07-01 00:00:00'])->save();

    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $spp = exportEligibilityType($student, 'SPP', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    $ekskul = exportEligibilityType($student, 'Ekskul', SchoolLevel::SMP, 8, BillFrequency::Monthly);
    exportEligibilityRequirement($config, $spp, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    exportEligibilityRequirement($config, $ekskul, SchoolLevel::SMP, BillFrequency::Monthly, 100, '2026-08-01', '2026-08-01');
    makeMonthlyBill($student, $spp, 970_000, 8, 2026);

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $sheet = exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME];
    $rows = $sheet['rows'];
    exportEligibilityDeleteResponse($response);

    expect($rows[5][4])->toBe('SPP')
        ->and($rows[5][6])->toBe(970_000)
        ->and($rows[6][0])->toBe('GRAND TOTAL')
        ->and($rows[6][7])->toBe(970_000)
        ->and(collect($rows)->pluck(4)->doesntContain('Ekskul'));
});

it('orders students by jenjang then class level then name in the export', function () {
    $this->actingAs(exportEligibilityAdmin());
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = makeBillType('SPP Urut');
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);

    exportEligibilityClassStudent('XII IPA-A', 12, 'SMA DUA BELAS');
    exportEligibilityClassStudent('X A', 10, 'SMA SEPULUH');
    exportEligibilityClassStudent('IX A', 9, 'SMP SEMBILAN');
    exportEligibilityClassStudent('VIII A', 8, 'SMP DELAPAN');
    exportEligibilityClassStudent('VII B', 7, 'SMP TUJUH B');
    exportEligibilityClassStudent('VII A', 7, 'ZULU');
    exportEligibilityClassStudent('VII A', 7, 'ALPHA');
    exportEligibilityClassStudent('VI E', 6, 'SD ENAM');
    exportEligibilityClassStudent('I A', 1, 'SD SATU');
    exportEligibilityClassStudent('B-1', -1, 'TKB ANAK');
    exportEligibilityClassStudent('A-1', -2, 'TKA ANAK');
    exportEligibilityClassStudent('KB', -3, 'KB ANAK');

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe([
        'KB ANAK',
        'TKA ANAK',
        'TKB ANAK',
        'SD SATU',
        'SD ENAM',
        'ALPHA',
        'ZULU',
        'SMP TUJUH B',
        'SMP DELAPAN',
        'SMP SEMBILAN',
        'SMA SEPULUH',
        'SMA DUA BELAS',
    ])
        ->and(collect($rows)->pluck('0')->all())->toBe(range(1, 12));
});

it('orders students alphabetically within the same class', function () {
    $this->actingAs(exportEligibilityAdmin());
    $config = StudentEligibilityConfig::query()->firstOrCreate(['school_level' => SchoolLevel::SMP]);
    $type = makeBillType('SPP Abjad');
    exportEligibilityRequirement($config, $type, SchoolLevel::SMP, BillFrequency::Yearly, 100);

    exportEligibilityClassStudent('VII A', 7, 'ZAHRA');
    exportEligibilityClassStudent('VII A', 7, 'BUDI');
    exportEligibilityClassStudent('VII A', 7, 'ANDI');
    exportEligibilityClassStudent('VII B', 7, 'CITRA');

    $response = $this->get(route('siswa.exam-eligibility.export'))->assertOk();
    $path = exportEligibilityPath($response);
    $rows = exportEligibilityDataRows(exportEligibilityWorkbook($path)[StudentExamEligibilityReportSpreadsheet::SHEET_NAME]['rows']);
    exportEligibilityDeleteResponse($response);

    expect(collect($rows)->pluck('1')->all())->toBe(['ANDI', 'BUDI', 'ZAHRA', 'CITRA'])
        ->and(collect($rows)->pluck('0')->all())->toBe([1, 2, 3, 4]);
});
