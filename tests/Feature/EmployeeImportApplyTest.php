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
use App\Services\EmployeeAccountService;
use App\Services\EmployeeAttendanceGroupService;
use App\Services\EmployeeImportArtifactService;
use App\Services\EmployeeImportPreviewService;
use App\Services\EmployeeImportService;
use App\Services\EmployeeImportSpreadsheet;
use App\Services\EmployeeUnitAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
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

function i3Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

/** @return list<string> */
function i3Row(string $number = 'I3-001', array $overrides = []): array
{
    return array_values(array_replace([
        $number,
        'Pegawai Import',
        EmploymentType::Teacher->value,
        'Guru Kelas',
        '2024-07-01',
        '',
        'SD',
        'SMP',
        'guru',
    ], $overrides));
}

/** @param list<list<mixed>> $rows */
function i3Workbook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i3-import-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName('DATA PEGAWAI');
    $writer->addRow(Row::fromValues(EmployeeImportSpreadsheet::HEADERS));

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    return $path;
}

function i3Upload(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('pegawai.xlsx', file_get_contents($path));
}

function i3AssertImportTablesEmpty(): void
{
    expect(Employee::query()->count())->toBe(0)
        ->and(EmployeeUnit::query()->count())->toBe(0)
        ->and(EmployeeAttendanceGroupAssignment::query()->count())->toBe(0)
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(0);
}

it('computes effective dates from one reference date and blocks employment already ended', function () {
    $path = i3Workbook([
        i3Row('OLD-EMPLOYEE'),
        i3Row('TODAY-EMPLOYEE', [4 => '2026-11-25']),
        i3Row('FUTURE-EMPLOYEE', [4 => '2026-12-01']),
        i3Row('ENDED-EMPLOYEE', [5 => '2026-11-24']),
    ]);

    try {
        $rows = app(EmployeeImportSpreadsheet::class)->read($path);
        $plan = app(EmployeeImportPreviewService::class)->plan($rows, i3Actor());
    } finally {
        @unlink($path);
    }

    expect(collect($plan)->pluck('effective_from', 'employee_number')->all())->toMatchArray([
        'OLD-EMPLOYEE' => '2026-11-25',
        'TODAY-EMPLOYEE' => '2026-11-25',
        'FUTURE-EMPLOYEE' => '2026-12-01',
        'ENDED-EMPLOYEE' => '2026-11-25',
    ])->and($plan[3]['status'])->toBe('error')
        ->and(implode(' ', $plan[3]['errors']))->toContain('tidak boleh sebelum tanggal efektif penempatan 2026-11-25');
});

it('imports employee units group and automatic account for authorized roles', function (string $role) {
    $actor = i3Actor($role);
    $path = i3Workbook([i3Row('00123')]);

    try {
        $result = app(EmployeeImportService::class)->import($path, $actor);
    } finally {
        @unlink($path);
    }

    $employee = Employee::query()->where('employee_number', '00123')->firstOrFail();
    $account = $employee->user()->firstOrFail();
    $assignments = $employee->unitAssignments()->orderByDesc('is_primary')->get();
    $groupAssignment = $employee->attendanceGroupAssignments()->firstOrFail();

    expect($result)->toBe([
        'created' => 1,
        'updated' => 0,
        'unchanged' => 0,
        'employees' => 1,
        'accounts' => 1,
        'unit_assignments' => 2,
        'group_assignments' => 1,
        'bank_accounts' => 0,
    ])->and($employee->is_active)->toBeTrue()
        ->and($assignments)->toHaveCount(2)
        ->and($assignments->first()->school_unit_id)->toBe($this->primaryUnit->id)
        ->and($assignments->first()->is_primary)->toBeTrue()
        ->and($assignments->pluck('effective_from')->map->toDateString()->unique()->all())->toBe(['2026-11-25'])
        ->and($groupAssignment->attendance_group_id)->toBe($this->group->id)
        ->and($groupAssignment->effective_from->toDateString())->toBe('2026-11-25')
        ->and($groupAssignment->created_by)->toBe($actor->id)
        ->and($groupAssignment->reason)->toBe('Import Excel Pegawai')
        ->and($account->role)->toBe(User::ROLE_EMPLOYEE)
        ->and(Hash::check('password', $account->password))->toBeTrue()
        ->and($account->must_change_password)->toBeFalse();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('uses future joined date for every assignment and supports an empty group', function () {
    $path = i3Workbook([i3Row('FUTURE-001', [4 => '2026-12-01', 8 => ''])]);

    try {
        $result = app(EmployeeImportService::class)->import($path, i3Actor());
    } finally {
        @unlink($path);
    }

    $employee = Employee::query()->where('employee_number', 'FUTURE-001')->firstOrFail();

    expect($employee->unitAssignments()->pluck('effective_from')->map->toDateString()->unique()->all())->toBe(['2026-12-01'])
        ->and($employee->attendanceGroupAssignments()->count())->toBe(0)
        ->and($result['group_assignments'])->toBe(0)
        ->and($employee->user_id)->not->toBeNull();
});

it('authorizes the import service independently from livewire', function () {
    $path = i3Workbook([i3Row()]);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, i3Actor(User::ROLE_ADMIN)))
            ->toThrow(AuthorizationException::class);
    } finally {
        @unlink($path);
    }

    expect(Employee::query()->count())->toBe(0)
        ->and(EmployeeUnit::query()->count())->toBe(0)
        ->and(EmployeeAttendanceGroupAssignment::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1);
});

it('rejects a stale authorized actor after its database access changes', function (array $databaseChanges) {
    $actor = i3Actor();
    $staleActor = clone $actor;
    User::query()->whereKey($actor->id)->update($databaseChanges);
    $path = i3Workbook([i3Row('STALE-ACTOR-001')]);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, $staleActor))
            ->toThrow(AuthorizationException::class);
    } finally {
        @unlink($path);
    }

    expect(Employee::query()->count())->toBe(0)
        ->and(EmployeeUnit::query()->count())->toBe(0)
        ->and(EmployeeAttendanceGroupAssignment::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1);
})->with([
    'inactive' => [['is_active' => false]],
    'ordinary admin' => [['role' => User::ROLE_ADMIN]],
    'unit administrator' => [['role' => User::ROLE_TU_UNIT]],
    'employee' => [['role' => User::ROLE_EMPLOYEE]],
]);

it('rejects import after preview when actor becomes inactive without partial writes', function () {
    $actor = i3Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $path = i3Workbook([i3Row('PREVIEW-ACTOR-001')]);

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i3Upload($path))
            ->call('previewImport')
            ->assertSet('step', 2);

        User::query()->whereKey($actor->id)->update(['is_active' => false]);

        $component->call('confirmImport')
            ->assertHasErrors(['import'])
            ->assertSet('step', 2);
    } finally {
        @unlink($path);
    }

    i3AssertImportTablesEmpty();
});

it('rejects duplicate and invalid later rows before any write', function (array $rows) {
    $path = i3Workbook($rows);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, i3Actor()))
            ->toThrow(ValidationException::class);
    } finally {
        @unlink($path);
    }

    i3AssertImportTablesEmpty();
})->with([
    'duplicate NIP' => [[i3Row('DUP-001'), i3Row('DUP-001')]],
    'invalid second row' => [[i3Row('VALID-FIRST'), i3Row('INVALID-SECOND', [6 => 'UNKNOWN'])]],
]);

it('rolls the whole batch back when employee creation fails on a later row', function () {
    $created = 0;
    Employee::creating(function () use (&$created): void {
        $created++;

        if ($created === 2) {
            throw new RuntimeException('Simulasi kegagalan employee.');
        }
    });
    $path = i3Workbook([i3Row('EMP-FIRST'), i3Row('EMP-SECOND')]);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, i3Actor()))
            ->toThrow(RuntimeException::class, 'Simulasi kegagalan employee.');
    } finally {
        @unlink($path);
    }

    i3AssertImportTablesEmpty();
});

it('rolls employee and all dependent records back for service failures', function (string $failingService) {
    if ($failingService === 'unit') {
        $mock = Mockery::mock(EmployeeUnitAssignmentService::class);
        $mock->shouldReceive('assign')->once()->andThrow(new RuntimeException('Simulasi unit gagal.'));
        app()->instance(EmployeeUnitAssignmentService::class, $mock);
    }

    if ($failingService === 'group') {
        $mock = Mockery::mock(EmployeeAttendanceGroupService::class)->makePartial();
        $mock->shouldReceive('assign')->once()->andThrow(new RuntimeException('Simulasi group gagal.'));
        app()->instance(EmployeeAttendanceGroupService::class, $mock);
    }

    if ($failingService === 'account') {
        $mock = Mockery::mock(EmployeeAccountService::class)->makePartial();
        $mock->shouldReceive('createAutomaticAccount')->once()->andThrow(new RuntimeException('Simulasi account gagal.'));
        app()->instance(EmployeeAccountService::class, $mock);
    }

    $path = i3Workbook([i3Row('ROLLBACK-'.strtoupper($failingService))]);

    try {
        expect(fn () => app(EmployeeImportService::class)->import($path, i3Actor()))
            ->toThrow(RuntimeException::class);
    } finally {
        @unlink($path);
    }

    i3AssertImportTablesEmpty();
})->with(['unit', 'group', 'account']);

it('stores artifacts privately with expiry user and session binding', function () {
    $path = i3Workbook([i3Row()]);
    $service = app(EmployeeImportArtifactService::class);
    $actor = i3Actor();

    try {
        $ownerToken = $service->create($path, $actor->id, 'session-owner');
        $sessionToken = $service->create($path, $actor->id, 'session-owner');
        $expiredToken = $service->create($path, $actor->id, 'session-owner');

        expect(fn () => $service->resolve($ownerToken, i3Actor()->id, 'session-owner'))
            ->toThrow(RuntimeException::class, 'bukan milik pengguna')
            ->and(fn () => $service->resolve($sessionToken, $actor->id, 'session-other'))
            ->toThrow(RuntimeException::class, 'sesi yang berbeda');

        Date::setTestNow('2026-11-25 08:31:00');

        expect(fn () => $service->resolve($expiredToken, $actor->id, 'session-owner'))
            ->toThrow(RuntimeException::class, 'kedaluwarsa');
    } finally {
        @unlink($path);
    }
});

it('consumes an artifact once and rejects replay after a failed confirmation attempt', function () {
    $path = i3Workbook([i3Row('CONSUMED-001')]);
    $service = app(EmployeeImportArtifactService::class);
    $actor = i3Actor();

    try {
        $token = $service->create($path, $actor->id, 'session-consume', 'preview-hash');

        expect(fn () => $service->withArtifact(
            $token,
            $actor->id,
            'session-consume',
            function (string $temporaryPath, ?string $contextHash): void {
                expect(is_file($temporaryPath))->toBeTrue()
                    ->and($contextHash)->toBe('preview-hash');

                throw ValidationException::withMessages(['import' => 'Simulasi validasi ulang gagal.']);
            },
            consume: true,
        ))->toThrow(ValidationException::class)
            ->and(fn () => $service->withArtifact(
                $token,
                $actor->id,
                'session-consume',
                fn (): bool => true,
            ))->toThrow(RuntimeException::class, 'sudah digunakan');
    } finally {
        @unlink($path);
    }
});

it('rejects stale preview and does not trust public preview rows', function () {
    $actor = i3Actor();
    $path = i3Workbook([i3Row('STALE-001')]);

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i3Upload($path))
            ->call('previewImport')
            ->assertSet('step', 2)
            ->set('preview.rows.0.employee_number', 'CLIENT-TAMPERED');

        $this->primaryUnit->update(['is_active' => false]);

        $component->call('confirmImport')
            ->assertHasErrors(['import'])
            ->assertSet('step', 2);
    } finally {
        @unlink($path);
    }

    expect(Employee::query()->whereIn('employee_number', ['STALE-001', 'CLIENT-TAMPERED'])->exists())->toBeFalse();
});

it('imports through livewire once and prevents a duplicate submit', function () {
    $actor = i3Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $path = i3Workbook([i3Row('DOUBLE-001')]);

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i3Upload($path))
            ->call('previewImport');
        $artifactToken = session('employee_import_artifact_token');
        $publicState = json_encode([
            'file' => $component->get('file'),
            'preview' => $component->get('preview'),
            'result' => $component->get('result'),
        ]);

        expect($artifactToken)->toBeString()
            ->and($publicState)->not->toContain($artifactToken, 'password', '@accounts.invalid');

        $component
            ->set('preview.rows.0.employee_number', 'CLIENT-TAMPERED')
            ->call('confirmImport')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSee('Import Pegawai Berhasil')
            ->assertDontSee('password')
            ->assertDontSee('@accounts.invalid');

        expect(Employee::query()->where('employee_number', 'DOUBLE-001')->count())->toBe(1)
            ->and(Employee::query()->where('employee_number', 'CLIENT-TAMPERED')->exists())->toBeFalse()
            ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(1);

        $component->call('confirmImport')->assertHasErrors(['import']);

        expect(Employee::query()->where('employee_number', 'DOUBLE-001')->count())->toBe(1)
            ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(1);
    } finally {
        @unlink($path);
    }
});

it('imports every row beyond the two hundred row preview display limit', function () {
    $rows = [];

    for ($index = 1; $index <= 201; $index++) {
        $rows[] = i3Row('BATCH-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT), [7 => '', 8 => '']);
    }

    $path = i3Workbook($rows);

    try {
        $result = app(EmployeeImportService::class)->import($path, i3Actor());
    } finally {
        @unlink($path);
    }

    expect($result['employees'])->toBe(201)
        ->and($result['accounts'])->toBe(201)
        ->and($result['unit_assignments'])->toBe(201)
        ->and(Employee::query()->count())->toBe(201);
});

it('does not mutate existing employees or users', function () {
    $existingUser = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Existing',
        'password' => 'existing-secret',
    ]);
    $existingEmployee = Employee::factory()->create([
        'user_id' => $existingUser->id,
        'employee_number' => 'EXISTING-SAFE',
        'name' => 'Pegawai Existing',
    ]);
    $passwordHash = $existingUser->password;
    $path = i3Workbook([i3Row('NEW-SAFE')]);

    try {
        app(EmployeeImportService::class)->import($path, i3Actor());
    } finally {
        @unlink($path);
    }

    expect($existingEmployee->refresh()->name)->toBe('Pegawai Existing')
        ->and($existingEmployee->user_id)->toBe($existingUser->id)
        ->and($existingUser->refresh()->name)->toBe('Akun Existing')
        ->and($existingUser->password)->toBe($passwordHash);
});

it('returns a safe livewire error and rolls back when the database workflow fails', function () {
    $mock = Mockery::mock(EmployeeAccountService::class)->makePartial();
    $mock->shouldReceive('createAutomaticAccount')->once()->andThrow(new RuntimeException('SQLSTATE secret detail'));
    app()->instance(EmployeeAccountService::class, $mock);
    $path = i3Workbook([i3Row('SAFE-ERROR')]);

    try {
        Livewire::actingAs(i3Actor())
            ->test(EmployeeImport::class)
            ->set('file', i3Upload($path))
            ->call('previewImport')
            ->call('confirmImport')
            ->assertHasErrors(['import'])
            ->assertSee('Import gagal dan seluruh perubahan telah dibatalkan.')
            ->assertDontSee('SQLSTATE secret detail');
    } finally {
        @unlink($path);
    }

    i3AssertImportTablesEmpty();
});
