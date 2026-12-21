<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeImport;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\Payroll;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeImportPreviewService;
use App\Services\EmployeeImportService;
use App\Services\EmployeeImportSpreadsheet;
use App\Services\EmployeeUnifiedTemplateSpreadsheet;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    Date::setTestNow('2026-12-17 08:00:00');
    Storage::fake('local');

    $this->sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD', 'is_active' => true]);
    $this->smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP', 'is_active' => true]);
    $this->group = AttendanceGroup::factory()->create([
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

function e7Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

/** @return list<mixed> */
function e7Row(string $number, array $overrides = []): array
{
    return array_values(array_replace([
        $number,
        'Nama '.$number,
        'Guru',
        'Guru Kelas',
        'Aktif',
        '01/07/2024',
        'SD',
        '',
        'Guru',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
    ], $overrides));
}

/**
 * @param  list<list<mixed>|Row>  $rows
 * @param  list<mixed>  $numbers
 */
function e7Workbook(array $rows, array $numbers = []): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-e7-unified-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName(EmployeeUnifiedTemplateSpreadsheet::DATA_SHEET);
    $writer->addRow(Row::fromValues(EmployeeUnifiedTemplateSpreadsheet::HEADERS));

    foreach ($rows as $index => $row) {
        $number = $numbers[$index] ?? $index + 1;
        $numberCell = match (true) {
            $number instanceof Cell => $number,
            $number === '' => new EmptyCell(''),
            is_int($number), is_float($number) => new NumericCell($number),
            default => new StringCell((string) $number),
        };
        $dataRow = $row instanceof Row ? $row : Row::fromValues($row);
        $writer->addRow(new Row([$numberCell, ...$dataRow->cells]));
    }

    $writer->close();

    return $path;
}

/** @param list<list<mixed>> $rows */
function e7LegacyUnifiedWorkbook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-e7-unified-legacy-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName(EmployeeUnifiedTemplateSpreadsheet::DATA_SHEET);
    $writer->addRow(Row::fromValues(EmployeeUnifiedTemplateSpreadsheet::HEADERS_WITHOUT_NUMBER));

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    return $path;
}

function e7Upload(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('pegawai-terpadu.xlsx', file_get_contents($path));
}

function e7Assign(Employee $employee, SchoolUnit $primary, ?SchoolUnit $additional, AttendanceGroup $group): void
{
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primary->id,
        'is_primary' => true,
        'effective_from' => '2026-01-01',
    ]);

    if ($additional !== null) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $additional->id,
            'is_primary' => false,
            'effective_from' => '2026-01-01',
        ]);
    }

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);
}

it('parses the unified worksheet dates and text identifiers while ignoring hidden references', function () {
    $employee = Employee::factory()->create([
        'employee_number' => '001.002',
        'name' => 'Pegawai Template',
        'joined_at' => '2024-07-01',
    ]);
    e7Assign($employee, $this->sd, null, $this->group);
    $templatePath = app(EmployeeUnifiedTemplateSpreadsheet::class)->createFilled(e7Actor());
    $nativeDatePath = e7Workbook([
        new Row([
            new StringCell('000.123'),
            new StringCell('Tanggal Native'),
            new StringCell('Staff'),
            new StringCell('Administrasi'),
            new StringCell('Aktif'),
            new DateTimeCell(new DateTimeImmutable('2025-02-03'), new Style(format: 'dd/mm/yyyy')),
            ...array_map(fn (mixed $value) => new StringCell((string) $value), array_slice(e7Row('IGNORED'), 6)),
        ]),
    ]);
    $legacyPath = e7LegacyUnifiedWorkbook([e7Row('LEGACY-29')]);
    $visualNumberPath = e7Workbook([
        e7Row('NO-BLANK'),
        e7Row('NO-DUPLICATE-A'),
        e7Row('NO-DUPLICATE-B'),
        e7Row('NO-FORMULA'),
    ], ['', 99, 99, new FormulaCell('=1+1')]);

    try {
        $templateRows = app(EmployeeImportSpreadsheet::class)->read($templatePath);
        $nativeRows = app(EmployeeImportSpreadsheet::class)->read($nativeDatePath);
        $legacyRows = app(EmployeeImportSpreadsheet::class)->read($legacyPath);
        $visualNumberRows = app(EmployeeImportSpreadsheet::class)->read($visualNumberPath);
    } finally {
        @unlink($templatePath);
        @unlink($nativeDatePath);
        @unlink($legacyPath);
        @unlink($visualNumberPath);
    }

    expect($templateRows)->toHaveCount(1)
        ->and($templateRows[0]['employee_number'])->toBe('001.002')
        ->and($nativeRows[0]['employee_number'])->toBe('000.123')
        ->and($nativeRows[0]['joined_at'])->toBe('2025-02-03')
        ->and($nativeRows[0]['employment_type'])->toBe(EmploymentType::Staff->value)
        ->and($legacyRows[0]['employee_number'])->toBe('LEGACY-29')
        ->and(array_column($visualNumberRows, 'employee_number'))->toBe(['NO-BLANK', 'NO-DUPLICATE-A', 'NO-DUPLICATE-B', 'NO-FORMULA'])
        ->and(collect($visualNumberRows)->pluck('cell_errors')->flatten()->all())->toBe([]);
});

it('imports a mixed create update and unchanged batch atomically', function () {
    $existingUser = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Lama',
        'password' => 'existing-password',
    ]);
    $updated = Employee::factory()->create([
        'user_id' => $existingUser->id,
        'employee_number' => 'UPD-001',
        'name' => 'Nama Lama',
        'employment_type' => EmploymentType::Staff,
        'position' => 'Posisi Tetap',
        'joined_at' => '2024-07-01',
        'is_active' => false,
        'national_id_number' => '3273010101010001',
        'children_count' => 2,
        'personal_phone' => '0811111111',
    ]);
    e7Assign($updated, $this->sd, $this->smp, $this->group);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $updated->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '001111',
        'account_holder_name' => 'Nama Lama',
        'is_active' => true,
    ]);
    $unchanged = Employee::factory()->create([
        'employee_number' => 'KEEP-001',
        'name' => 'Tetap Sama',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru',
        'joined_at' => '2024-07-01',
        'is_active' => true,
    ]);
    e7Assign($unchanged, $this->sd, null, $this->group);
    $unchangedTimestamp = $unchanged->updated_at;
    $passwordHash = $existingUser->password;
    $payrollCount = Payroll::query()->count();
    $path = e7Workbook([
        e7Row('NEW-001', [
            1 => 'Pegawai Baru Lengkap',
            2 => 'Staff',
            7 => 'SMP',
            9 => '3273010101010002',
            10 => 'Perempuan',
            11 => 'Bandung',
            12 => '02/03/1995',
            13 => 'Kontrak',
            14 => 'S1',
            16 => 'Belum Menikah',
            18 => 0,
            19 => '081234567890',
            20 => 'baru@example.test',
            25 => 'Bank Baru',
            26 => '00012345',
            27 => 'Pegawai Baru Lengkap',
            28 => 'Aktif',
        ]),
        e7Row('UPD-001', [
            1 => 'Nama Diperbarui',
            2 => 'Staff',
            3 => '',
            4 => 'Nonaktif',
            7 => 'SMP',
            9 => '',
            18 => 0,
            19 => '',
            25 => 'Bank Baru Update',
            26 => '000999',
            27 => 'Nama Diperbarui',
            28 => 'Nonaktif',
        ]),
        e7Row('KEEP-001', [1 => 'Tetap Sama', 2 => 'Guru', 3 => 'Guru']),
    ]);

    try {
        $result = app(EmployeeImportService::class)->import($path, e7Actor());
    } finally {
        @unlink($path);
    }

    $created = Employee::query()->where('employee_number', 'NEW-001')->firstOrFail();
    $updated->refresh();
    $updatedBank = $updated->bankAccount()->firstOrFail();

    expect($result)->toMatchArray(['created' => 1, 'updated' => 1, 'unchanged' => 1, 'accounts' => 1, 'bank_accounts' => 2])
        ->and($created->employment_type)->toBe(EmploymentType::Staff)
        ->and($created->national_id_number)->toBe('3273010101010002')
        ->and($created->children_count)->toBe(0)
        ->and($created->user)->not->toBeNull()
        ->and($created->unitAssignments)->toHaveCount(2)
        ->and($updated->name)->toBe('Nama Diperbarui')
        ->and($updated->position)->toBe('Posisi Tetap')
        ->and($updated->national_id_number)->toBe('3273010101010001')
        ->and($updated->personal_phone)->toBe('0811111111')
        ->and($updated->children_count)->toBe(0)
        ->and($updated->is_active)->toBeFalse()
        ->and($existingUser->refresh()->password)->toBe($passwordHash)
        ->and($existingUser->name)->toBe('Nama Diperbarui')
        ->and($updatedBank->bank_name)->toBe('Bank Baru Update')
        ->and($updatedBank->account_number)->toBe('000999')
        ->and($updatedBank->is_active)->toBeFalse()
        ->and($unchanged->refresh()->updated_at->equalTo($unchangedTimestamp))->toBeTrue()
        ->and(Payroll::query()->count())->toBe($payrollCount);
});

it('blocks protected assignment identity and bank violations before confirmation', function () {
    $existing = Employee::factory()->create([
        'employee_number' => 'PROTECTED-001',
        'joined_at' => '2024-07-01',
        'is_active' => true,
        'national_id_number' => '3273010101010003',
    ]);
    e7Assign($existing, $this->sd, null, $this->group);
    $other = Employee::factory()->create(['national_id_number' => '3273010101010004']);
    $path = e7Workbook([
        e7Row('PROTECTED-001', [4 => 'Nonaktif', 5 => '01/08/2024', 6 => 'SMP', 9 => '3273010101010004']),
        e7Row('DUP-NIK-1', [9 => '3273010101010005', 25 => 'Bank Parsial']),
        e7Row('DUP-NIK-2', [9 => '3273010101010005']),
    ]);

    try {
        $preview = app(EmployeeImportPreviewService::class)->preview(
            app(EmployeeImportSpreadsheet::class)->read($path),
            e7Actor(),
        );
    } finally {
        @unlink($path);
    }

    expect($preview['summary']['error'])->toBe(3)
        ->and(implode(' ', $preview['rows'][0]['errors']))
        ->toContain('Perubahan TMT', 'Perubahan Status Keaktifan', 'Perubahan Unit Utama', 'NIK sudah digunakan')
        ->and(implode(' ', $preview['rows'][1]['errors']))->toContain('NIK muncul lebih dari sekali', 'Data rekening belum lengkap')
        ->and($other->exists)->toBeTrue();
});

it('lets admin kepegawaian preview and confirm a bank account update with one batch lookup', function () {
    $employee = Employee::factory()->create([
        'employee_number' => 'HR-001',
        'name' => 'Pegawai HR',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru Kelas',
        'joined_at' => '2024-07-01',
        'is_active' => true,
    ]);
    e7Assign($employee, $this->sd, null, $this->group);
    $account = EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank Lama',
        'account_number' => '0001',
        'account_holder_name' => 'Pegawai HR',
        'is_active' => true,
    ]);
    $path = e7Workbook([e7Row('HR-001', [1 => 'Pegawai HR', 25 => 'Bank Baru', 26 => '0002', 27 => 'Pegawai HR', 28 => 'Nonaktif'])]);
    $actor = e7Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $queries = [];
    $previewBankQueries = collect();
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', e7Upload($path))
            ->call('previewImport')
            ->assertSet('preview.summary.update', 1)
            ->assertSet('preview.has_errors', false);
        $previewBankQueries = collect($queries)->filter(
            fn (string $query): bool => str_starts_with(ltrim($query), 'select')
                && str_contains($query, 'employee_bank_accounts'),
        );

        $component->call('confirmImport')
            ->assertHasNoErrors()
            ->assertSet('step', 3);
    } finally {
        @unlink($path);
    }

    expect($account->refresh())
        ->bank_name->toBe('Bank Baru')
        ->account_number->toBe('0002')
        ->is_active->toBeFalse()
        ->and($previewBankQueries)->toHaveCount(1);
});

it('keeps sensitive unified payload out of livewire state and encrypted artifacts', function () {
    $path = e7Workbook([e7Row('PRIVATE-001', [
        9 => '3273010101010099',
        26 => '0000009999',
        27 => 'Pemilik Rahasia',
        25 => 'Bank Rahasia',
    ])]);

    try {
        $component = Livewire::actingAs(e7Actor())
            ->test(EmployeeImport::class)
            ->set('file', e7Upload($path))
            ->call('previewImport')
            ->assertSet('step', 2)
            ->call('openConfirmation')
            ->assertSet('isConfirmationOpen', true);
        $token = session('employee_import_artifact_token');
        $publicState = json_encode($component->get('preview'));
        $encryptedArtifact = Storage::disk('local')->get("employee-imports/{$token}.bin");

        expect($publicState)->not->toContain('3273010101010099', '0000009999', 'Pemilik Rahasia', 'Bank Rahasia')
            ->and($encryptedArtifact)->not->toContain('3273010101010099', '0000009999', 'Pemilik Rahasia');
    } finally {
        @unlink($path);
    }
});

it('rejects formula and numeric identifier cells with column-specific errors', function () {
    $values = e7Row('FORMULA-001');
    $cells = array_map(fn (mixed $value) => new StringCell((string) $value), $values);
    $cells[1] = new FormulaCell('=1+1');
    $cells[9] = new NumericCell(3273010101010001);
    $cells[26] = new NumericCell(12345);
    $path = e7Workbook([new Row($cells)]);

    try {
        $preview = app(EmployeeImportPreviewService::class)->preview(
            app(EmployeeImportSpreadsheet::class)->read($path),
            e7Actor(),
        );
    } finally {
        @unlink($path);
    }

    expect(implode(' ', $preview['rows'][0]['errors']))
        ->toContain('Nama Lengkap tidak boleh berisi formula', 'NIK wajib disimpan sebagai TEXT', 'Nomor Rekening wajib disimpan sebagai TEXT');
});

it('rolls back mixed create and update writes when account creation fails', function () {
    $existing = Employee::factory()->create([
        'employee_number' => 'ROLLBACK-UPD',
        'name' => 'Sebelum Rollback',
        'joined_at' => '2024-07-01',
    ]);
    e7Assign($existing, $this->sd, null, $this->group);
    $mock = Mockery::mock(EmployeeAccountService::class)->makePartial();
    $mock->shouldReceive('createAutomaticAccount')->once()->andThrow(new RuntimeException('Simulasi gagal akun.'));
    app()->instance(EmployeeAccountService::class, $mock);
    $path = e7Workbook([
        e7Row('ROLLBACK-UPD', [1 => 'Sesudah Rollback']),
        e7Row('ROLLBACK-NEW'),
    ]);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, e7Actor()))
            ->toThrow(RuntimeException::class, 'Simulasi gagal akun.');
    } finally {
        @unlink($path);
    }

    expect($existing->refresh()->name)->toBe('Sebelum Rollback')
        ->and(Employee::query()->where('employee_number', 'ROLLBACK-NEW')->exists())->toBeFalse();
});

it('keeps preview validation queries bounded as row count grows', function (int $size) {
    $rows = [];
    for ($index = 1; $index <= $size; $index++) {
        $rows[] = [
            'row_number' => $index + 1,
            'employee_number' => 'BENCH-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
            'name' => 'Benchmark '.$index,
            'employment_type' => EmploymentType::Staff->value,
            'position' => '',
            'joined_at' => '2024-07-01',
            'ended_at' => '',
            'primary_unit_code' => 'SD',
            'additional_unit_codes' => [],
            'attendance_group_code' => 'guru',
            'source_format' => 'legacy',
            'cell_errors' => [],
        ];
    }
    $actor = e7Actor();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $startedAt = hrtime(true);
    $memoryBefore = memory_get_usage(true);
    $preview = app(EmployeeImportPreviewService::class)->preview($rows, $actor);
    $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
    $memoryMb = (memory_get_peak_usage(true) - $memoryBefore) / 1024 / 1024;

    expect($preview['summary']['create'])->toBe($size)
        ->and(count($queries))->toBeLessThanOrEqual(7)
        ->and($durationMs)->toBeLessThan(15000)
        ->and($memoryMb)->toBeLessThan(256);
})->with([
    '10 pegawai' => 10,
    '100 pegawai' => 100,
    '500 pegawai' => 500,
    '2000 pegawai' => 2000,
]);
