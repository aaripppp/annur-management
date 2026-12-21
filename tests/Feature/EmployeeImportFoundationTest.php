<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeImport;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeImportPreviewService;
use App\Services\EmployeeImportSpreadsheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    Date::setTestNow('2026-11-25 08:00:00');
    Storage::fake('local');

    $this->primaryUnit = SchoolUnit::factory()->create([
        'code' => 'SD',
        'name' => 'SD',
        'is_active' => true,
    ]);
    $this->additionalUnit = SchoolUnit::factory()->create([
        'code' => 'SMP',
        'name' => 'SMP',
        'is_active' => true,
    ]);
    $this->attendanceGroup = AttendanceGroup::factory()->create([
        'code' => 'guru',
        'name' => 'Guru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
});

afterEach(function () {
    Date::setTestNow();
});

function i2ImportUser(string $role, bool $active = true): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => $active,
    ]);
}

/** @return list<string> */
function i2ValidImportValues(array $overrides = []): array
{
    return array_values(array_replace([
        '00123',
        'Pegawai Baru',
        EmploymentType::Teacher->value,
        'Guru Kelas',
        '2026-01-01',
        '',
        'SD',
        'SMP',
        'guru',
    ], $overrides));
}

/**
 * @param  list<array<int, mixed>|Row>  $rows
 * @param  list<string>  $headers
 */
function i2EmployeeWorkbook(array $rows, array $headers = EmployeeImportSpreadsheet::HEADERS, string $sheetName = 'DATA PEGAWAI'): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i2-import-test-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName($sheetName);
    $writer->addRow(Row::fromValues($headers));

    foreach ($rows as $row) {
        $writer->addRow($row instanceof Row ? $row : Row::fromValues($row));
    }

    $writer->close();

    return $path;
}

function i2UploadedWorkbook(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('pegawai.xlsx', file_get_contents($path));
}

/** @return array<string, mixed> */
function i2ParsedImportRow(array $values): array
{
    $path = i2EmployeeWorkbook([$values]);

    try {
        return app(EmployeeImportSpreadsheet::class)->read($path)[0];
    } finally {
        @unlink($path);
    }
}

it('authorizes only active super admin and admin kepegawaian for the import page', function (string $role, bool $allowed) {
    $response = $this->actingAs(i2ImportUser($role))->get(route('employees.import'));

    if ($allowed) {
        $response->assertOk()->assertSee('Import &amp; Update Pegawai', false);
    } else {
        $response->assertForbidden();
    }
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, true],
    'admin biasa' => [User::ROLE_ADMIN, false],
    'TU unit' => [User::ROLE_TU_UNIT, false],
    'employee' => [User::ROLE_EMPLOYEE, false],
]);

it('redirects guests to login and keeps the import route isolated from employee PWA', function () {
    $this->get(route('employees.import'))->assertRedirect(route('login'));

    expect(route('employees.import', absolute: false))->toBe('/kepegawaian/pegawai/import')
        ->and(route('employee.home', absolute: false))->toBe('/pegawai/beranda')
        ->and(route('employee.pwa.manifest', absolute: false))->toBe('/pegawai/manifest.webmanifest');
});

it('denies inactive privileged users in the import policy', function (string $role) {
    $user = i2ImportUser($role, false);

    expect(Gate::forUser($user)->allows('import', Employee::class))->toBeFalse();
})->with([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN]);

it('allows admin kepegawaian through the exact route and livewire allowlists', function () {
    $actor = i2ImportUser(User::ROLE_ADMIN_KEPEGAWAIAN);

    $this->actingAs($actor)->get(route('employees.import'))->assertOk();

    Livewire::actingAs($actor)
        ->test(EmployeeImport::class)
        ->call('backToUpload')
        ->assertOk();
});

it('blocks direct livewire mounting for an unauthorized admin', function () {
    Livewire::actingAs(i2ImportUser(User::ROLE_ADMIN))
        ->test(EmployeeImport::class)
        ->assertForbidden();
});

it('creates a valid four-sheet template with headers references guide and text formatted NIP cells', function () {
    $path = app(EmployeeImportSpreadsheet::class)->createTemplate();
    $reader = new Reader;
    $reader->open($path);
    $sheets = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = collect(iterator_to_array($sheet->getRowIterator()))
                ->map(fn (Row $row): array => $row->toArray())
                ->values()
                ->all();
        }

        $archive = new ZipArchive;
        expect($archive->open($path))->toBeTrue();
        $styles = $archive->getFromName('xl/styles.xml');
        $archive->close();
    } finally {
        $reader->close();
        @unlink($path);
    }

    expect(array_keys($sheets))->toBe(['DATA PEGAWAI', 'REFERENSI UNIT', 'REFERENSI KELOMPOK', 'PANDUAN'])
        ->and($sheets['DATA PEGAWAI'][0])->toBe(EmployeeImportSpreadsheet::HEADERS)
        ->and(EmployeeImportSpreadsheet::HEADERS)->toHaveCount(9)
        ->and(EmployeeImportSpreadsheet::HEADERS)->not->toContain('Tanggal Mulai Penempatan')
        ->and(collect($sheets['REFERENSI UNIT'])->flatten()->all())->toContain('SD', 'SMP')
        ->and(collect($sheets['REFERENSI KELOMPOK'])->flatten()->all())->toContain('guru', 'Guru')
        ->and(collect($sheets['PANDUAN'])->flatten()->implode(' '))->toContain('00123', 'Guru / Karyawan')
        ->and($styles)->toContain('numFmtId="49"');
});

it('downloads the template only for an authorized actor', function () {
    Livewire::actingAs(i2ImportUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeImport::class)
        ->call('downloadTemplate')
        ->assertFileDownloaded('template-import-pegawai.xlsx');
});

it('preserves a text NIP with leading zero and normalizes safe codes', function () {
    $path = i2EmployeeWorkbook([i2ValidImportValues()]);

    try {
        $rows = app(EmployeeImportSpreadsheet::class)->read($path);
        $preview = app(EmployeeImportPreviewService::class)->preview($rows, i2ImportUser(User::ROLE_SUPER_ADMIN));
    } finally {
        @unlink($path);
    }

    expect($rows[0]['employee_number'])->toBe('00123')
        ->and($rows[0]['row_number'])->toBe(2)
        ->and($preview['summary'])->toBe(['total' => 1, 'create' => 1, 'update' => 0, 'unchanged' => 0, 'error' => 0]);
});

it('normalizes Staff and legacy aliases to the internal staff value', function (string $label) {
    $row = i2ParsedImportRow(i2ValidImportValues([2 => $label]));
    $preview = app(EmployeeImportPreviewService::class)->preview([$row], i2ImportUser(User::ROLE_SUPER_ADMIN));

    expect($row['employment_type'])->toBe(EmploymentType::Staff->value)
        ->and(EmploymentType::Staff->label())->toBe('Karyawan')
        ->and($preview['summary'])->toBe(['total' => 1, 'create' => 1, 'update' => 0, 'unchanged' => 0, 'error' => 0]);
})->with(['Staff', 'Pegawai', 'Karyawan']);

it('rejects numeric NIP and formula cells without evaluating them', function () {
    $numericPath = i2EmployeeWorkbook([
        new Row([
            new NumericCell(123),
            ...array_map(fn (string $value): StringCell => new StringCell($value), array_slice(i2ValidImportValues(), 1)),
        ]),
    ]);
    $formulaValues = i2ValidImportValues();
    $formulaPath = i2EmployeeWorkbook([
        new Row([
            new StringCell($formulaValues[0]),
            new FormulaCell('=1+1'),
            ...array_map(fn (string $value): StringCell => new StringCell($value), array_slice($formulaValues, 2)),
        ]),
    ]);

    try {
        $actor = i2ImportUser(User::ROLE_SUPER_ADMIN);
        $numericPreview = app(EmployeeImportPreviewService::class)->preview(app(EmployeeImportSpreadsheet::class)->read($numericPath), $actor);
        $formulaPreview = app(EmployeeImportPreviewService::class)->preview(app(EmployeeImportSpreadsheet::class)->read($formulaPath), $actor);
    } finally {
        @unlink($numericPath);
        @unlink($formulaPath);
    }

    expect($numericPreview['rows'][0]['errors'])->toContain('NIP wajib disimpan sebagai TEXT agar seluruh digit dan leading zero tetap utuh.')
        ->and($formulaPreview['rows'][0]['errors'])->toContain('Nama tidak boleh berisi formula.')
        ->and($numericPreview['summary']['error'])->toBe(1)
        ->and($formulaPreview['summary']['error'])->toBe(1);
});

it('blocks duplicate NIP in file while classifying an existing NIP for update', function () {
    Employee::factory()->create(['employee_number' => 'EXISTING-001']);
    $rows = [
        i2ParsedImportRow(i2ValidImportValues([0 => 'DUP-001'])),
        i2ParsedImportRow(i2ValidImportValues([0 => 'DUP-001'])),
        i2ParsedImportRow(i2ValidImportValues([0 => 'EXISTING-001', 4 => '', 6 => '', 7 => '', 8 => ''])),
    ];

    $preview = app(EmployeeImportPreviewService::class)->preview($rows, i2ImportUser(User::ROLE_SUPER_ADMIN));

    expect($preview['summary']['error'])->toBe(2)
        ->and($preview['summary']['update'])->toBe(1)
        ->and($preview['rows'][0]['errors'])->toContain('NIP DUP-001 muncul lebih dari sekali dalam file.')
        ->and($preview['rows'][1]['errors'])->toContain('NIP DUP-001 muncul lebih dari sekali dalam file.')
        ->and($preview['rows'][2]['status'])->toBe('update');
});

it('reports required enum date unit group and additional unit errors per row', function () {
    $rows = [
        i2ValidImportValues([0 => '', 1 => '', 2 => 'ob']),
        i2ValidImportValues([0 => 'BAD-DATE', 4 => '25-11-2026', 5 => '2025-01-01']),
        i2ValidImportValues([0 => 'BAD-REF', 6 => 'UNKNOWN', 7 => 'SMP,SMP', 8 => 'unknown']),
        i2ValidImportValues([0 => 'SAME-UNIT', 7 => 'SD']),
    ];
    $path = i2EmployeeWorkbook($rows);

    try {
        $preview = app(EmployeeImportPreviewService::class)->preview(app(EmployeeImportSpreadsheet::class)->read($path), i2ImportUser(User::ROLE_SUPER_ADMIN));
    } finally {
        @unlink($path);
    }

    expect($preview['summary']['error'])->toBe(4)
        ->and(implode(' ', $preview['rows'][0]['errors']))->toContain('NIP wajib diisi.', 'Nama Lengkap wajib diisi untuk pegawai baru.', 'Guru atau Karyawan')
        ->and(implode(' ', $preview['rows'][1]['errors']))->toContain('tidak valid')
        ->and(implode(' ', $preview['rows'][2]['errors']))
        ->toContain('Unit Utama tidak terdaftar.', 'Unit Tambahan tidak boleh duplikat.', 'Kelompok Absensi tidak terdaftar.')
        ->and(implode(' ', $preview['rows'][3]['errors']))->toContain('Unit Tambahan tidak boleh sama');
});

it('rejects dangerous text prefixes duplicate headers missing data sheet and empty data', function () {
    $dangerousPath = i2EmployeeWorkbook([i2ValidImportValues([1 => '@Pegawai'])]);
    $duplicateHeaders = EmployeeImportSpreadsheet::HEADERS;
    $duplicateHeaders[1] = 'NIP';
    $duplicateHeaderPath = i2EmployeeWorkbook([], $duplicateHeaders);
    $wrongSheetPath = i2EmployeeWorkbook([], EmployeeImportSpreadsheet::HEADERS, 'LAINNYA');
    $emptyPath = i2EmployeeWorkbook([]);

    try {
        $dangerousPreview = app(EmployeeImportPreviewService::class)->preview(app(EmployeeImportSpreadsheet::class)->read($dangerousPath), i2ImportUser(User::ROLE_SUPER_ADMIN));
        expect(fn () => app(EmployeeImportSpreadsheet::class)->read($duplicateHeaderPath))->toThrow(RuntimeException::class, 'duplikat')
            ->and(fn () => app(EmployeeImportSpreadsheet::class)->read($wrongSheetPath))->toThrow(RuntimeException::class, 'DATA PEGAWAI')
            ->and(app(EmployeeImportSpreadsheet::class)->read($emptyPath))->toBe([]);
    } finally {
        @unlink($dangerousPath);
        @unlink($duplicateHeaderPath);
        @unlink($wrongSheetPath);
        @unlink($emptyPath);
    }

    expect($dangerousPreview['rows'][0]['errors'])->toContain('Nama tidak boleh diawali karakter formula (=, +, -, @).');
});

it('rejects the outdated ten column template with a clear message', function () {
    $oldHeaders = [
        'NIP',
        'Nama',
        'Jenis Kepegawaian',
        'Jabatan',
        'Tanggal Bergabung',
        'Tanggal Berakhir',
        'Kode Unit Utama',
        'Kode Unit Tambahan',
        'Tanggal Mulai Penempatan',
        'Kelompok Absensi',
    ];
    $path = i2EmployeeWorkbook([], $oldHeaders);

    try {
        expect(fn () => app(EmployeeImportSpreadsheet::class)->read($path))
            ->toThrow(RuntimeException::class, 'Template Import Pegawai sudah diperbarui. Silakan unduh template terbaru.');
    } finally {
        @unlink($path);
    }
});

it('rejects more than two thousand data rows', function () {
    $rows = array_fill(0, EmployeeImportSpreadsheet::MAX_ROWS + 1, i2ValidImportValues());
    $path = i2EmployeeWorkbook($rows);

    try {
        expect(fn () => app(EmployeeImportSpreadsheet::class)->read($path))
            ->toThrow(RuntimeException::class, '2.000');
    } finally {
        @unlink($path);
    }
});

it('rejects uploads larger than twelve megabytes', function () {
    config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:13000']]);

    Livewire::actingAs(i2ImportUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeImport::class)
        ->set('file', UploadedFile::fake()->create('pegawai.xlsx', 12289, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'))
        ->call('previewImport')
        ->assertHasErrors(['file' => 'max']);
});

it('rejects a non xlsx upload', function () {
    Livewire::actingAs(i2ImportUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeImport::class)
        ->set('file', UploadedFile::fake()->createWithContent('pegawai.txt', 'bukan workbook'))
        ->call('previewImport')
        ->assertHasErrors(['file' => 'mimes']);
});

it('previews through livewire without mutating employee account or assignment tables', function () {
    $path = i2EmployeeWorkbook([i2ValidImportValues()]);
    $actor = i2ImportUser(User::ROLE_ADMIN_KEPEGAWAIAN);
    $before = [
        Employee::query()->count(),
        User::query()->count(),
        EmployeeUnit::query()->count(),
        EmployeeAttendanceGroupAssignment::query()->count(),
    ];

    try {
        Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i2UploadedWorkbook($path))
            ->call('previewImport')
            ->assertHasNoErrors()
            ->assertSet('step', 2)
            ->assertSee('Data belum disimpan. File akan divalidasi ulang saat konfirmasi.')
            ->assertSee('00123')
            ->assertSee('Konfirmasi Import');
    } finally {
        @unlink($path);
    }

    expect([
        Employee::query()->count(),
        User::query()->count(),
        EmployeeUnit::query()->count(),
        EmployeeAttendanceGroupAssignment::query()->count(),
    ])->toBe($before);
});
