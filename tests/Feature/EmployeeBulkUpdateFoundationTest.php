<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeBulkUpdate;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeBulkUpdateArtifactService;
use App\Services\EmployeeBulkUpdatePreviewService;
use App\Services\EmployeeBulkUpdateSpreadsheet;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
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

    $this->primaryUnit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD']);
    $this->additionalUnit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP']);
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

function i4Actor(string $role = User::ROLE_SUPER_ADMIN, bool $active = true): User
{
    return User::factory()->create(['role' => $role, 'is_active' => $active]);
}

function i4Employee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_replace([
        'employee_number' => '00123',
        'name' => 'Ahmad Fauzi',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru Matematika',
        'joined_at' => '2024-07-01',
        'ended_at' => null,
        'is_active' => true,
    ], $attributes));
}

function i4AssignReferences(Employee $employee, SchoolUnit $primary, ?SchoolUnit $additional, AttendanceGroup $group): void
{
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primary->id,
        'effective_from' => '2025-01-01',
        'is_primary' => true,
    ]);

    if ($additional !== null) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $additional->id,
            'effective_from' => '2025-01-01',
            'is_primary' => false,
        ]);
    }

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
}

/** @return list<mixed> */
function i4Row(Employee $employee, array $overrides = []): array
{
    $spreadsheet = app(EmployeeBulkUpdateSpreadsheet::class);
    $fresh = $spreadsheet->employeesForIds([$employee->id])->get($employee->id);
    $references = $spreadsheet->referenceSnapshot($fresh);

    return array_values(array_replace([
        $fresh->id,
        $spreadsheet->integrityToken($fresh, $references),
        $fresh->employee_number,
        $fresh->name,
        $fresh->employment_type->value,
        $fresh->position ?? '',
        $fresh->joined_at->toDateString(),
        $fresh->ended_at?->toDateString() ?? '',
        $fresh->is_active ? 'Aktif' : 'Nonaktif',
        $references['primary_unit'],
        $references['additional_units'],
        $references['attendance_group'],
    ], $overrides));
}

/** @param list<array<int, mixed>|Row> $rows */
function i4Workbook(array $rows, array $headers = EmployeeBulkUpdateSpreadsheet::HEADERS): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i4-bulk-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName(EmployeeBulkUpdateSpreadsheet::DATA_SHEET);
    $writer->addRow(Row::fromValues($headers));

    foreach ($rows as $row) {
        $writer->addRow($row instanceof Row ? $row : Row::fromValues($row));
    }

    $writer->addNewSheetAndMakeItCurrent()->setName('PANDUAN');
    $writer->addRow(Row::fromValues(['Panduan test']));
    $writer->close();

    return $path;
}

function i4Upload(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('bulk-update-pegawai.xlsx', file_get_contents($path));
}

/** @return array<string, mixed> */
function i4Preview(array $rows, ?User $actor = null): array
{
    return app(EmployeeBulkUpdatePreviewService::class)->preview($rows, $actor ?? i4Actor());
}

it('authorizes only active super admin and admin kepegawaian for bulk update route', function (string $role, bool $allowed) {
    $response = $this->actingAs(i4Actor($role))->get(route('employees.bulk-update'));

    $allowed ? $response->assertOk() : $response->assertForbidden();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, true],
    'admin biasa' => [User::ROLE_ADMIN, false],
    'TU unit' => [User::ROLE_TU_UNIT, false],
    'employee' => [User::ROLE_EMPLOYEE, false],
]);

it('redirects guest denies inactive privileged users and keeps route separate from import and PWA', function () {
    $this->get(route('employees.bulk-update'))->assertRedirect(route('login'));

    foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_KEPEGAWAIAN] as $role) {
        expect(Gate::forUser(i4Actor($role, false))->allows('bulkUpdate', Employee::class))->toBeFalse();
    }

    expect(route('employees.bulk-update', absolute: false))->toBe('/kepegawaian/pegawai/bulk-update')
        ->and(route('employees.import', absolute: false))->toBe('/kepegawaian/pegawai/import')
        ->and(route('employee.home', absolute: false))->toBe('/pegawai/beranda');
});

it('authorizes spreadsheet and preview services independently', function () {
    $unauthorized = i4Actor(User::ROLE_ADMIN);

    expect(fn () => app(EmployeeBulkUpdateSpreadsheet::class)->create($unauthorized))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(EmployeeBulkUpdatePreviewService::class)->preview([], $unauthorized))
        ->toThrow(AuthorizationException::class);
});

it('exports valid two sheet xlsx with exact headers stable IDs text NIP and no credentials', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'email' => 'private-employee@accounts.invalid',
        'password' => 'top-secret-password',
        'remember_token' => 'private-remember-token',
    ]);
    $employee = i4Employee(['user_id' => $account->id, 'name' => '=Formula Safe Name']);
    i4AssignReferences($employee, $this->primaryUnit, $this->additionalUnit, $this->group);
    $path = app(EmployeeBulkUpdateSpreadsheet::class)->create(i4Actor());
    $reader = new Reader;
    $reader->open($path);
    $sheets = [];
    $dataCells = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheetRows = iterator_to_array($sheet->getRowIterator());
            $sheets[$sheet->getName()] = array_values(array_map(fn (Row $row): array => $row->toArray(), $sheetRows));

            if ($sheet->getName() === EmployeeBulkUpdateSpreadsheet::DATA_SHEET) {
                $dataCells = array_values($sheetRows)[1]->cells;
            }
        }
    } finally {
        $reader->close();
        @unlink($path);
    }

    $flattened = collect($sheets)->flatten()->implode(' ');

    expect(array_keys($sheets))->toBe(['DATA PEGAWAI', 'PANDUAN'])
        ->and($sheets['DATA PEGAWAI'][0])->toBe(EmployeeBulkUpdateSpreadsheet::HEADERS)
        ->and($sheets['DATA PEGAWAI'][1][0])->toBe($employee->id)
        ->and($sheets['DATA PEGAWAI'][1][2])->toBe('00123')
        ->and($dataCells[2])->toBeInstanceOf(StringCell::class)
        ->and($dataCells[3])->toBeInstanceOf(StringCell::class)
        ->and($sheets['DATA PEGAWAI'][1][3])->toBe("'=Formula Safe Name")
        ->and($sheets['DATA PEGAWAI'][1][4])->toBe('Guru')
        ->and($sheets['DATA PEGAWAI'][1][9])->toBe('SD')
        ->and($sheets['DATA PEGAWAI'][1][10])->toBe('SMP')
        ->and($sheets['DATA PEGAWAI'][1][11])->toBe('guru')
        ->and($flattened)->toContain('Guru / Karyawan')
        ->and($flattened)->not->toContain('private-employee@accounts.invalid', 'top-secret-password', 'private-remember-token');
});

it('exports only active employees newest first with descending ID as the tie breaker', function () {
    $firstNewest = i4Employee([
        'employee_number' => 'EXPORT-NEW-LOW',
        'created_at' => '2026-11-24 08:00:00',
    ]);
    $secondNewest = i4Employee([
        'employee_number' => 'EXPORT-NEW-HIGH',
        'created_at' => '2026-11-24 08:00:00',
    ]);
    $inactive = i4Employee([
        'employee_number' => 'EXPORT-INACTIVE',
        'is_active' => false,
        'created_at' => '2026-11-25 08:00:00',
    ]);
    $oldest = i4Employee([
        'employee_number' => 'EXPORT-OLD-HIGHEST-ID',
        'created_at' => '2026-11-23 08:00:00',
    ]);
    $spreadsheet = app(EmployeeBulkUpdateSpreadsheet::class);
    $path = $spreadsheet->create(i4Actor());
    $reader = new Reader;
    $reader->open($path);
    $dataRows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheet->getName() !== EmployeeBulkUpdateSpreadsheet::DATA_SHEET) {
                continue;
            }

            $dataRows = collect(iterator_to_array($sheet->getRowIterator()))
                ->skip(1)
                ->map(fn (Row $row): array => $row->toArray())
                ->values()
                ->all();
        }
    } finally {
        $reader->close();
        @unlink($path);
    }

    $exportedIds = collect($dataRows)->pluck(0)->all();
    $freshSecondNewest = $spreadsheet->employeesForIds([$secondNewest->id])->get($secondNewest->id);
    $references = $spreadsheet->referenceSnapshot($freshSecondNewest);

    expect($exportedIds)->toBe([$secondNewest->id, $firstNewest->id, $oldest->id])
        ->and($exportedIds)->not->toContain($inactive->id)
        ->and($dataRows[0][1])->toBe($spreadsheet->integrityToken($freshSecondNewest, $references));
});

it('downloads export only for authorized actors', function () {
    i4Employee();

    Livewire::actingAs(i4Actor(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeBulkUpdate::class)
        ->call('downloadExport')
        ->assertFileDownloaded('bulk-update-pegawai.xlsx');
});

it('round trips formula-like existing text without executing or proposing a change', function () {
    $employee = i4Employee([
        'employee_number' => '+00123',
        'name' => '=Nama Existing',
        'position' => '@Koordinator',
    ]);
    $actor = i4Actor();
    $path = app(EmployeeBulkUpdateSpreadsheet::class)->create($actor);

    try {
        $rows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);
        $preview = i4Preview($rows, $actor);
    } finally {
        @unlink($path);
    }

    expect($rows[0]['employee_number'])->toBe("'+00123")
        ->and($rows[0]['name'])->toBe("'=Nama Existing")
        ->and($rows[0]['position'])->toBe("'@Koordinator")
        ->and($preview['rows'][0]['status'])->toBe('unchanged')
        ->and($preview['rows'][0]['changes'])->toBe([]);
});

it('normalizes Staff and legacy aliases in bulk update files', function (string $label) {
    $employee = i4Employee(['employment_type' => EmploymentType::Staff]);
    $path = i4Workbook([i4Row($employee, [4 => $label])]);
    $actor = i4Actor();

    try {
        $rows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);
        $preview = i4Preview($rows, $actor);
    } finally {
        @unlink($path);
    }

    expect($rows[0]['employment_type'])->toBe(EmploymentType::Staff->value)
        ->and($preview['rows'][0]['status'])->toBe('unchanged');
})->with(['Staff', 'Pegawai', 'Karyawan']);

it('blocks invalid unknown duplicate and identity-swapped system IDs', function () {
    $first = i4Employee(['employee_number' => 'EMP-A']);
    $second = i4Employee(['employee_number' => 'EMP-B']);
    $firstRow = i4Row($first);
    $secondRow = i4Row($second);
    $swapped = $firstRow;
    $swapped[0] = $second->id;
    $path = i4Workbook([
        array_replace($firstRow, [0 => 'INVALID']),
        array_replace($firstRow, [0 => '999999']),
        $firstRow,
        $firstRow,
        $swapped,
    ]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['summary']['blocked'])->toBe(5)
        ->and(implode(' ', $preview['rows'][0]['errors']))->toContain('bilangan bulat positif')
        ->and(implode(' ', $preview['rows'][1]['errors']))->toContain('tidak ditemukan')
        ->and(implode(' ', $preview['rows'][2]['errors']))->toContain('lebih dari sekali')
        ->and(implode(' ', $preview['rows'][4]['errors']))->toContain('Token integritas tidak valid');
});

it('blocks changed readonly unit group date and status references', function () {
    $employee = i4Employee();
    i4AssignReferences($employee, $this->primaryUnit, $this->additionalUnit, $this->group);
    $path = i4Workbook([
        i4Row($employee, [6 => '2025-01-01', 8 => 'Nonaktif', 9 => 'SMA', 10 => 'TK', 11 => 'staff']),
    ]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['rows'][0]['status'])->toBe('blocked')
        ->and(implode(' ', $preview['rows'][0]['errors']))
        ->toContain('Tanggal Bergabung', 'Status Aktif', 'Unit Utama', 'Unit Tambahan', 'Kelompok Absensi');
});

it('blocks an inactive employee from an older valid workbook', function () {
    $employee = i4Employee([
        'employee_number' => 'INACTIVE-OLD-FILE',
        'is_active' => false,
    ]);
    $path = i4Workbook([i4Row($employee, [3 => 'Tidak Boleh Berubah'])]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['summary'])->toMatchArray(['ready' => 0, 'blocked' => 1])
        ->and($preview['rows'][0]['status'])->toBe('blocked')
        ->and($preview['rows'][0]['errors'])->toContain('Pegawai nonaktif tidak dapat diperbarui melalui Bulk Update.')
        ->and($employee->refresh()->name)->toBe('Ahmad Fauzi');
});

it('treats blank cells as preserve old and classifies changed and unchanged rows', function () {
    $blankEmployee = i4Employee(['employee_number' => 'BLANK-1']);
    $changedEmployee = i4Employee(['employee_number' => 'CHANGE-1']);
    $unchangedEmployee = i4Employee(['employee_number' => 'KEEP-1']);
    $path = i4Workbook([
        i4Row($blankEmployee, [2 => '', 3 => '', 4 => '', 5 => 'Koordinator']),
        i4Row($changedEmployee, [2 => '00999', 3 => 'Nama Baru', 4 => 'staff']),
        i4Row($unchangedEmployee),
    ]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['summary'])->toBe(['total' => 3, 'ready' => 2, 'unchanged' => 1, 'blocked' => 0])
        ->and(collect($preview['rows'][0]['changes'])->pluck('field')->all())->toBe(['position'])
        ->and(collect($preview['rows'][1]['changes'])->pluck('field')->all())->toBe(['employee_number', 'name', 'employment_type'])
        ->and($preview['rows'][2]['status'])->toBe('unchanged');
});

it('blocks invalid employment type numeric NIP formula cells and duplicate NIPs', function () {
    $first = i4Employee(['employee_number' => 'FIRST-1']);
    $second = i4Employee(['employee_number' => 'SECOND-1']);
    $third = i4Employee(['employee_number' => 'THIRD-1']);
    $numericValues = i4Row($first);
    $numericCells = array_map(fn (mixed $value) => new StringCell((string) $value), $numericValues);
    $numericCells[2] = new NumericCell(123);
    $formulaValues = i4Row($second);
    $formulaCells = array_map(fn (mixed $value) => new StringCell((string) $value), $formulaValues);
    $formulaCells[3] = new FormulaCell('=1+1');
    $path = i4Workbook([
        new Row($numericCells),
        new Row($formulaCells),
        i4Row($third, [4 => 'contractor']),
        i4Row($first, [2 => 'DUP-NIP']),
        i4Row($second, [2 => 'DUP-NIP']),
    ]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['summary']['blocked'])->toBe(5)
        ->and(implode(' ', $preview['rows'][0]['errors']))->toContain('NIP wajib disimpan sebagai TEXT')
        ->and(implode(' ', $preview['rows'][1]['errors']))->toContain('Nama tidak boleh berisi formula')
        ->and(implode(' ', $preview['rows'][2]['errors']))->toContain('Guru atau Karyawan')
        ->and(implode(' ', $preview['rows'][3]['errors']))->toContain('digunakan lebih dari sekali');
});

it('blocks an NIP already owned by another database employee', function () {
    $target = i4Employee(['employee_number' => 'TARGET-1']);
    i4Employee(['employee_number' => 'EXISTING-1']);
    $path = i4Workbook([i4Row($target, [2 => 'EXISTING-1'])]);
    $actor = i4Actor();

    try {
        $preview = i4Preview(app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor), $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['rows'][0]['status'])->toBe('blocked')
        ->and($preview['rows'][0]['errors'])->toContain('NIP EXISTING-1 sudah digunakan pegawai lain.');
});

it('keeps preview read only for employee account assignments and password', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Lama',
        'position' => 'Posisi Lama',
        'password' => 'existing-password',
    ]);
    $employee = i4Employee(['user_id' => $account->id]);
    i4AssignReferences($employee, $this->primaryUnit, $this->additionalUnit, $this->group);
    $passwordHash = $account->password;
    $before = [
        'employee' => collect($employee->fresh()->attributesToArray())->only([
            'user_id',
            'employee_number',
            'name',
            'employment_type',
            'position',
            'joined_at',
            'ended_at',
            'is_active',
            'created_at',
            'updated_at',
        ])->all(),
        'units' => EmployeeUnit::query()->where('employee_id', $employee->id)->get()->toArray(),
        'groups' => EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->get()->toArray(),
    ];
    $path = i4Workbook([i4Row($employee, [3 => 'Nama Rencana', 5 => 'Jabatan Rencana'])]);
    $actor = i4Actor();

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i4Upload($path))
            ->call('previewUpdate')
            ->assertHasNoErrors()
            ->assertSet('step', 2)
            ->assertSet('preview.rows.0.account_sync_planned', true)
            ->assertSee('Data pegawai belum diperbarui.')
            ->assertSee('Konfirmasi Update');
    } finally {
        @unlink($path);
    }

    expect(collect($employee->fresh()->attributesToArray())->only(array_keys($before['employee']))->all())->toBe($before['employee'])
        ->and(EmployeeUnit::query()->where('employee_id', $employee->id)->get()->toArray())->toBe($before['units'])
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->get()->toArray())->toBe($before['groups'])
        ->and($account->refresh()->name)->toBe('Akun Lama')
        ->and($account->position)->toBe('Posisi Lama')
        ->and($account->password)->toBe($passwordHash)
        ->and(Hash::check('existing-password', $account->password))->toBeTrue();
});

it('exposes an error after row 200 while capping public livewire state', function () {
    $rows = [];

    for ($index = 1; $index <= 250; $index++) {
        $employee = i4Employee(['employee_number' => 'ROW-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT)]);
        $rows[] = i4Row($employee, $index === 225 ? [9 => 'CHANGED'] : []);
    }

    $path = i4Workbook($rows);

    try {
        $component = Livewire::actingAs(i4Actor())
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i4Upload($path))
            ->call('previewUpdate')
            ->assertSet('preview.summary.total', 250)
            ->assertSet('preview.summary.blocked', 1);
        $preview = $component->get('preview');
        $token = session('employee_bulk_update_artifact_token');
    } finally {
        @unlink($path);
    }

    expect($preview['rows'])->toHaveCount(200)
        ->and($preview['error_rows'])->toHaveCount(1)
        ->and($preview['error_rows'][0]['row_number'])->toBe(226)
        ->and(json_encode($preview))->not->toContain('ROW-0250')
        ->and($token)->toBeString()
        ->and(json_encode($preview))->not->toContain($token);
});

it('provides all blocked rows through a private authorized error report', function () {
    $rows = [];

    for ($index = 1; $index <= 60; $index++) {
        $employee = i4Employee(['employee_number' => 'ERROR-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT)]);
        $rows[] = i4Row($employee, [9 => 'INVALID']);
    }

    $path = i4Workbook($rows);

    try {
        $component = Livewire::actingAs(i4Actor())
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i4Upload($path))
            ->call('previewUpdate')
            ->assertSet('preview.shown_error_rows', EmployeeBulkUpdatePreviewService::ERROR_ROW_LIMIT)
            ->assertSet('preview.are_error_rows_truncated', true)
            ->call('downloadErrorReport')
            ->assertFileDownloaded('kesalahan-bulk-update-pegawai.csv');
        $report = base64_decode((string) data_get($component->effects, 'download.content'));
    } finally {
        @unlink($path);
    }

    expect(substr_count($report, "\n"))->toBe(61)
        ->and($report)->toContain('ERROR-060', 'Unit Utama adalah kolom readonly')
        ->not->toContain('password', 'session_id', 'employee-bulk-update-artifacts/');
});

it('binds preview artifacts to owner session expiry and integrity', function () {
    $path = i4Workbook([]);
    $service = app(EmployeeBulkUpdateArtifactService::class);
    $actor = i4Actor();

    try {
        $ownerToken = $service->create($path, $actor->id, 'owner-session');
        $sessionToken = $service->create($path, $actor->id, 'owner-session');
        $expiredToken = $service->create($path, $actor->id, 'owner-session');

        expect(fn () => $service->resolve($ownerToken, i4Actor()->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'bukan milik')
            ->and(fn () => $service->resolve($sessionToken, $actor->id, 'other-session'))
            ->toThrow(RuntimeException::class, 'sesi berbeda');

        Date::setTestNow('2026-11-25 08:31:00');

        expect(fn () => $service->resolve($expiredToken, $actor->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'kedaluwarsa');
    } finally {
        @unlink($path);
    }
});

it('keeps preview query count constant as row count grows', function () {
    $actor = i4Actor();
    $counts = [];

    foreach ([1, 25, 100] as $size) {
        $rows = [];

        for ($index = 1; $index <= $size; $index++) {
            $employee = i4Employee(['employee_number' => "QUERY-{$size}-{$index}"]);
            $rows[] = i4Row($employee, [3 => "Nama Baru {$size}-{$index}"]);
        }

        $path = i4Workbook($rows);
        $parsedRows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);
        @unlink($path);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $preview = app(EmployeeBulkUpdatePreviewService::class)->preview($parsedRows, $actor);
        $counts[$size] = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($size, $preview['summary']['ready'], json_encode($preview['rows'], JSON_PRETTY_PRINT));
    }

    expect($counts[25])->toBe($counts[1])
        ->and($counts[100])->toBe($counts[1])
        ->and($counts[1])->toBeLessThanOrEqual(7);
});
