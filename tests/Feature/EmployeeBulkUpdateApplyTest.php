<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeBulkUpdate;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeBulkUpdateApplyService;
use App\Services\EmployeeBulkUpdateArtifactService;
use App\Services\EmployeeBulkUpdatePreviewService;
use App\Services\EmployeeBulkUpdateSpreadsheet;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    Date::setTestNow('2026-11-25 08:00:00');
    Storage::fake('local');

    $this->i5PrimaryUnit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD']);
    $this->i5AdditionalUnit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP']);
    $this->i5Group = AttendanceGroup::factory()->create([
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

function i5Actor(string $role = User::ROLE_SUPER_ADMIN, bool $active = true): User
{
    return User::factory()->create(['role' => $role, 'is_active' => $active]);
}

function i5Employee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_replace([
        'employee_number' => 'I5-001',
        'name' => 'Ahmad Existing',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru',
        'joined_at' => '2024-07-01',
        'ended_at' => null,
        'is_active' => true,
    ], $attributes));
}

function i5AssignReferences(Employee $employee, SchoolUnit $primary, SchoolUnit $additional, AttendanceGroup $group): void
{
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primary->id,
        'effective_from' => '2025-01-01',
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $additional->id,
        'effective_from' => '2025-01-01',
        'is_primary' => false,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
}

/** @return list<mixed> */
function i5Row(Employee $employee, array $overrides = []): array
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

/** @param list<list<mixed>|Row> $rows */
function i5Workbook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i5-bulk-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName(EmployeeBulkUpdateSpreadsheet::DATA_SHEET);
    $writer->addRow(Row::fromValues(EmployeeBulkUpdateSpreadsheet::HEADERS));

    foreach ($rows as $row) {
        $writer->addRow($row instanceof Row ? $row : Row::fromValues($row));
    }

    $writer->addNewSheetAndMakeItCurrent()->setName('PANDUAN');
    $writer->addRow(Row::fromValues(['Panduan test I.5']));
    $writer->close();

    return $path;
}

function i5Upload(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('bulk-update-pegawai.xlsx', file_get_contents($path));
}

/**
 * @param  list<list<mixed>|Row>  $workbookRows
 * @return array{total: int, updated: int, unchanged: int, blocked: int, blocked_rows: list<array<string, mixed>>}
 */
function i5Apply(array $workbookRows, ?User $actor = null): array
{
    $actor ??= i5Actor();
    $path = i5Workbook($workbookRows);

    try {
        $rows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);

        return app(EmployeeBulkUpdateApplyService::class)->apply($rows, $actor);
    } finally {
        @unlink($path);
    }
}

it('allows active super admin and admin kepegawaian to apply ready rows', function (string $role) {
    $employee = i5Employee(['employee_number' => 'ROLE-'.$role]);
    $result = i5Apply([i5Row($employee, [3 => 'Nama Diperbarui'])], i5Actor($role));

    expect($result)->toMatchArray([
        'total' => 1,
        'updated' => 1,
        'unchanged' => 0,
        'blocked' => 0,
    ])->and($employee->refresh()->name)->toBe('Nama Diperbarui');
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('authorizes apply service server side and denies unauthorized or inactive actors', function (string $role, bool $active) {
    expect(fn () => app(EmployeeBulkUpdateApplyService::class)->apply([], i5Actor($role, $active)))
        ->toThrow(AuthorizationException::class);
})->with([
    'admin biasa' => [User::ROLE_ADMIN, true],
    'TU unit' => [User::ROLE_TU_UNIT, true],
    'employee' => [User::ROLE_EMPLOYEE, true],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false],
    'inactive admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
]);

it('rechecks the actor role from the locked database row', function () {
    $actor = i5Actor();
    User::query()->whereKey($actor->id)->update(['role' => User::ROLE_ADMIN]);

    expect(fn () => app(EmployeeBulkUpdateApplyService::class)->apply([], $actor))
        ->toThrow(AuthorizationException::class);
});

it('applies only ready rows while preserving blank fields and immutable history', function () {
    $ready = i5Employee(['employee_number' => 'MIX-READY']);
    $unchanged = i5Employee(['employee_number' => 'MIX-UNCHANGED']);
    $blocked = i5Employee(['employee_number' => 'MIX-BLOCKED']);
    i5AssignReferences($ready, $this->i5PrimaryUnit, $this->i5AdditionalUnit, $this->i5Group);
    EmployeeWorkSchedule::factory()->create(['employee_id' => $ready->id]);

    $before = [
        'ready' => $ready->fresh()->only(['employee_number', 'name', 'joined_at', 'ended_at', 'is_active', 'user_id']),
        'units' => EmployeeUnit::query()->where('employee_id', $ready->id)->get()->toArray(),
        'groups' => EmployeeAttendanceGroupAssignment::query()->where('employee_id', $ready->id)->get()->toArray(),
        'schedules' => EmployeeWorkSchedule::query()->where('employee_id', $ready->id)->get()->toArray(),
    ];

    $result = i5Apply([
        i5Row($ready, [2 => '', 3 => '', 5 => 'Koordinator']),
        i5Row($unchanged),
        i5Row($blocked, [9 => 'SMA']),
    ]);

    $ready->refresh();

    expect($result)->toMatchArray([
        'total' => 3,
        'updated' => 1,
        'unchanged' => 1,
        'blocked' => 1,
    ])->and($ready->employee_number)->toBe($before['ready']['employee_number'])
        ->and($ready->name)->toBe($before['ready']['name'])
        ->and($ready->position)->toBe('Koordinator')
        ->and($ready->joined_at->toDateString())->toBe($before['ready']['joined_at']->toDateString())
        ->and($ready->ended_at)->toBeNull()
        ->and($ready->is_active)->toBeTrue()
        ->and($ready->user_id)->toBe($before['ready']['user_id'])
        ->and($unchanged->refresh()->name)->toBe('Ahmad Existing')
        ->and($blocked->refresh()->name)->toBe('Ahmad Existing')
        ->and(EmployeeUnit::query()->where('employee_id', $ready->id)->get()->toArray())->toBe($before['units'])
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $ready->id)->get()->toArray())->toBe($before['groups'])
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $ready->id)->get()->toArray())->toBe($before['schedules']);
});

it('updates NIP and syncs only account identity without changing account security or sessions', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Nama Akun Lama',
        'position' => 'Jabatan Akun Lama',
        'email' => 'employee-i5@accounts.invalid',
        'password' => 'secret-password',
    ]);
    $account->must_change_password = true;
    $account->setRememberToken('remember-token-safe');
    $account->save();
    $employee = i5Employee(['user_id' => $account->id, 'employee_number' => 'OLD-NIP-I5']);
    $passwordHash = $account->password;
    DB::table('sessions')->insert([
        'id' => 'active-session-i5',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'safe-payload',
        'last_activity' => now()->timestamp,
    ]);

    $result = i5Apply([i5Row($employee, [2 => '  00999abc  ', 3 => 'Nama Akun Baru', 5 => 'Koordinator Baru'])]);
    $employee->refresh();
    $account->refresh();

    expect($result['updated'])->toBe(1)
        ->and($employee->employee_number)->toBe('00999ABC')
        ->and($employee->name)->toBe('Nama Akun Baru')
        ->and($employee->position)->toBe('Koordinator Baru')
        ->and($account->name)->toBe('Nama Akun Baru')
        ->and($account->position)->toBe('Koordinator Baru')
        ->and($account->email)->toBe('employee-i5@accounts.invalid')
        ->and($account->role)->toBe(User::ROLE_EMPLOYEE)
        ->and($account->must_change_password)->toBeTrue()
        ->and($account->remember_token)->toBe('remember-token-safe')
        ->and($account->password)->toBe($passwordHash)
        ->and(Hash::check('secret-password', $account->password))->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'active-session-i5')->exists())->toBeTrue();

    $this->post(route('login'), ['email' => 'OLD-NIP-I5', 'password' => 'secret-password'])
        ->assertSessionHasErrors(['email']);
    $this->assertGuest();

    $this->post(route('login'), ['email' => '00999abc', 'password' => 'secret-password'])
        ->assertRedirect(route('employee.home', absolute: false));
    $this->assertAuthenticatedAs($account);
});

it('updates employees without accounts without creating an account', function () {
    $employee = i5Employee(['employee_number' => 'NO-ACCOUNT', 'user_id' => null]);
    $employeeUsersBefore = User::query()->where('role', User::ROLE_EMPLOYEE)->count();

    $result = i5Apply([i5Row($employee, [3 => 'Tanpa Akun Baru'])]);

    expect($result['updated'])->toBe(1)
        ->and($employee->refresh()->name)->toBe('Tanpa Akun Baru')
        ->and($employee->user_id)->toBeNull()
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe($employeeUsersBefore);
});

it('blocks invalid token changed duplicate and unknown IDs without preventing valid ready rows', function () {
    $ready = i5Employee(['employee_number' => 'VALID-I5']);
    $invalidToken = i5Employee(['employee_number' => 'TOKEN-I5']);
    $duplicate = i5Employee(['employee_number' => 'DUP-ID-I5']);
    $identityTarget = i5Employee(['employee_number' => 'IDENTITY-TARGET-I5']);
    $unknownRow = i5Row($invalidToken);
    $unknownRow[0] = 999999;
    $changedIdRow = i5Row($invalidToken);
    $changedIdRow[0] = $identityTarget->id;

    $result = i5Apply([
        i5Row($ready, [3 => 'Valid Updated']),
        i5Row($invalidToken, [1 => str_repeat('0', 64), 3 => 'Tidak Boleh']),
        i5Row($duplicate),
        i5Row($duplicate),
        $unknownRow,
        $changedIdRow,
    ]);

    expect($result)->toMatchArray(['total' => 6, 'updated' => 1, 'blocked' => 5])
        ->and($ready->refresh()->name)->toBe('Valid Updated')
        ->and($invalidToken->refresh()->name)->toBe('Ahmad Existing')
        ->and($duplicate->refresh()->name)->toBe('Ahmad Existing')
        ->and(implode(' ', collect($result['blocked_rows'])->flatMap(fn (array $row): array => $row['errors'])->all()))
        ->toContain('Token integritas', 'lebih dari sekali', 'tidak ditemukan');
});

it('blocks a stale snapshot changed after preview and prevents lost update', function () {
    $employee = i5Employee(['employee_number' => 'STALE-I5']);
    $row = i5Row($employee, [3 => 'Bulk Name']);
    $employee->update(['name' => 'Concurrent Admin Name']);

    $result = i5Apply([$row]);

    expect($result)->toMatchArray(['updated' => 0, 'blocked' => 1])
        ->and($employee->refresh()->name)->toBe('Concurrent Admin Name')
        ->and(implode(' ', $result['blocked_rows'][0]['errors']))->toContain('Token integritas tidak valid');
});

it('blocks an employee deactivated after preview while applying another ready row', function () {
    $inactiveAccount = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Nonaktif Tetap',
        'position' => 'Posisi Tetap',
        'password' => 'existing-password',
        'remember_token' => 'existing-remember-token',
        'must_change_password' => true,
        'is_active' => true,
    ]);
    $willBecomeInactive = i5Employee([
        'employee_number' => 'DEACTIVATED-AFTER-PREVIEW',
        'user_id' => $inactiveAccount->id,
    ]);
    $ready = i5Employee(['employee_number' => 'READY-WITH-INACTIVE']);
    $accountBefore = $inactiveAccount->only([
        'name',
        'position',
        'password',
        'remember_token',
        'must_change_password',
        'is_active',
    ]);
    $actor = i5Actor();
    $path = i5Workbook([
        i5Row($willBecomeInactive, [3 => 'Tidak Boleh Diubah', 5 => 'Posisi Baru']),
        i5Row($ready, [3 => 'Ready Tetap Diproses']),
    ]);

    try {
        $rows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);
        $preview = app(EmployeeBulkUpdatePreviewService::class)->preview($rows, $actor);
        $willBecomeInactive->update(['is_active' => false]);
        $result = app(EmployeeBulkUpdateApplyService::class)->apply($rows, $actor);
    } finally {
        @unlink($path);
    }

    expect($preview['summary'])->toMatchArray(['ready' => 2, 'blocked' => 0])
        ->and($result)->toMatchArray(['updated' => 1, 'blocked' => 1])
        ->and($willBecomeInactive->refresh()->name)->toBe('Ahmad Existing')
        ->and($willBecomeInactive->position)->toBe('Guru')
        ->and($willBecomeInactive->is_active)->toBeFalse()
        ->and($inactiveAccount->refresh()->only(array_keys($accountBefore)))->toBe($accountBefore)
        ->and($ready->refresh()->name)->toBe('Ready Tetap Diproses')
        ->and($result['blocked_rows'][0]['errors'])->toContain('Pegawai nonaktif tidak dapat diperbarui melalui Bulk Update.');
});

it('skips NIP conflicts numeric NIP formulas invalid enums and readonly changes during apply', function () {
    $nipConflict = i5Employee(['employee_number' => 'CONFLICT-TARGET']);
    i5Employee(['employee_number' => 'NIP-ALREADY-USED']);
    $numeric = i5Employee(['employee_number' => 'NUMERIC-TARGET']);
    $formula = i5Employee(['employee_number' => 'FORMULA-TARGET']);
    $invalidEnum = i5Employee(['employee_number' => 'ENUM-TARGET']);
    $readonly = i5Employee(['employee_number' => 'READONLY-TARGET']);

    $numericCells = array_map(fn (mixed $value) => new StringCell((string) $value), i5Row($numeric));
    $numericCells[2] = new NumericCell(12345);
    $formulaCells = array_map(fn (mixed $value) => new StringCell((string) $value), i5Row($formula));
    $formulaCells[3] = new FormulaCell('=1+1');

    $result = i5Apply([
        i5Row($nipConflict, [2 => 'NIP-ALREADY-USED']),
        new Row($numericCells),
        new Row($formulaCells),
        i5Row($invalidEnum, [4 => 'contractor']),
        i5Row($readonly, [8 => 'Nonaktif']),
    ]);
    $errors = implode(' ', collect($result['blocked_rows'])->flatMap(fn (array $row): array => $row['errors'])->all());

    expect($result)->toMatchArray(['total' => 5, 'updated' => 0, 'blocked' => 5])
        ->and($errors)->toContain(
            'sudah digunakan pegawai lain',
            'NIP wajib disimpan sebagai TEXT',
            'tidak boleh berisi formula',
            'Guru atau Karyawan',
            'Status Aktif adalah kolom readonly',
        );
});

it('rolls back every ready employee when identity synchronization throws', function () {
    $firstAccount = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $secondAccount = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $first = i5Employee(['user_id' => $firstAccount->id, 'employee_number' => 'ROLLBACK-1']);
    $second = i5Employee(['user_id' => $secondAccount->id, 'employee_number' => 'ROLLBACK-2']);
    $calls = 0;
    $mock = Mockery::mock(EmployeeAccountService::class);
    $mock->shouldReceive('syncIdentity')->twice()->andReturnUsing(function () use (&$calls): void {
        $calls++;

        if ($calls === 2) {
            throw new RuntimeException('SQLSTATE secret failure');
        }
    });
    app()->instance(EmployeeAccountService::class, $mock);

    expect(fn () => i5Apply([
        i5Row($first, [3 => 'Rollback First']),
        i5Row($second, [3 => 'Rollback Second']),
    ]))->toThrow(RuntimeException::class, 'SQLSTATE secret failure');

    expect($first->refresh()->name)->toBe('Ahmad Existing')
        ->and($second->refresh()->name)->toBe('Ahmad Existing');
});

it('revalidates the private artifact ignores public preview tampering and prevents replay', function () {
    $employee = i5Employee(['employee_number' => 'ARTIFACT-I5']);
    $path = i5Workbook([i5Row($employee, [3 => 'Nama dari XLSX'])]);

    try {
        $component = Livewire::actingAs(i5Actor(User::ROLE_ADMIN_KEPEGAWAIAN))
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i5Upload($path))
            ->call('previewUpdate')
            ->set('preview.rows.0.changes.0.new', 'CLIENT TAMPERED')
            ->call('confirmUpdate')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSet('result.updated', 1)
            ->assertSee('Bulk Update Selesai');

        expect($employee->refresh()->name)->toBe('Nama dari XLSX');

        $component->call('confirmUpdate')
            ->assertHasErrors(['update'])
            ->assertSee('sudah diproses');

        expect($employee->refresh()->name)->toBe('Nama dari XLSX');
    } finally {
        @unlink($path);
    }
});

it('makes an already open manual employee form stale after bulk identity changes', function (int $column, mixed $latestValue, string $attribute, mixed $expected) {
    $employee = i5Employee(['employee_number' => 'MANUAL-BULK-CONFLICT']);
    $manualAdmin = i5Actor(User::ROLE_ADMIN);
    $bulkAdmin = i5Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $manualForm = Livewire::actingAs($manualAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama dari Form Lama');

    $result = i5Apply([i5Row($employee, [$column => $latestValue])], $bulkAdmin);

    Livewire::actingAs($manualAdmin);
    $manualForm->call('saveEmployee')->assertHasErrors(['employeeConflict']);
    $actual = $employee->refresh()->getAttribute($attribute);

    if ($actual instanceof EmploymentType) {
        $actual = $actual->value;
    }

    expect($result['updated'])->toBe(1)
        ->and($actual)->toBe($expected)
        ->and($employee->name)->not->toBe('Nama dari Form Lama');
})->with([
    'NIP' => [2, 'MANUAL-BULK-LATEST', 'employee_number', 'MANUAL-BULK-LATEST'],
    'name' => [3, 'Nama Bulk Terbaru', 'name', 'Nama Bulk Terbaru'],
    'employment type' => [4, EmploymentType::Staff->value, 'employment_type', EmploymentType::Staff->value],
    'position' => [5, 'Jabatan Bulk Terbaru', 'position', 'Jabatan Bulk Terbaru'],
]);

it('preserves bulk-synchronized linked account identity when stale manual save is rejected', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Awal',
        'position' => 'Posisi Awal',
    ]);
    $employee = i5Employee([
        'user_id' => $account->id,
        'employee_number' => 'ACCOUNT-CONFLICT',
        'name' => 'Nama Awal',
        'position' => 'Posisi Awal',
    ]);
    $manualAdmin = i5Actor(User::ROLE_ADMIN);
    $manualForm = Livewire::actingAs($manualAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Form Lama')
        ->set('position', 'Posisi Form Lama');

    $result = i5Apply([
        i5Row($employee, [3 => 'Nama Bulk Terbaru', 5 => 'Posisi Bulk Terbaru']),
    ], i5Actor(User::ROLE_ADMIN_KEPEGAWAIAN));

    Livewire::actingAs($manualAdmin);
    $manualForm->call('saveEmployee')->assertHasErrors(['employeeConflict']);

    expect($result['updated'])->toBe(1)
        ->and($employee->refresh())
        ->name->toBe('Nama Bulk Terbaru')
        ->position->toBe('Posisi Bulk Terbaru')
        ->user_id->toBe($account->id)
        ->and($account->refresh())
        ->name->toBe('Nama Bulk Terbaru')
        ->position->toBe('Posisi Bulk Terbaru')
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(1);
});

it('returns a safe livewire error and releases the claim when apply throws', function () {
    $employee = i5Employee(['employee_number' => 'SAFE-ERROR-I5']);
    $path = i5Workbook([i5Row($employee, [3 => 'Tidak Tersimpan'])]);
    $mock = Mockery::mock(EmployeeBulkUpdateApplyService::class);
    $mock->shouldReceive('apply')->once()->andThrow(new RuntimeException('SQLSTATE private detail'));
    app()->instance(EmployeeBulkUpdateApplyService::class, $mock);

    try {
        Livewire::actingAs(i5Actor())
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i5Upload($path))
            ->call('previewUpdate')
            ->call('confirmUpdate')
            ->assertHasErrors(['update'])
            ->assertSet('step', 2)
            ->assertSee('seluruh perubahan Ready telah dibatalkan')
            ->assertDontSee('SQLSTATE private detail');
    } finally {
        @unlink($path);
    }

    expect($employee->refresh()->name)->toBe('Ahmad Existing');
});

it('claims artifacts atomically and binds apply to owner session and expiry', function () {
    $path = i5Workbook([]);
    $service = app(EmployeeBulkUpdateArtifactService::class);
    $actor = i5Actor();

    try {
        $claimedToken = $service->create($path, $actor->id, 'owner-session');
        $ownerToken = $service->create($path, $actor->id, 'owner-session');
        $sessionToken = $service->create($path, $actor->id, 'owner-session');
        $expiredToken = $service->create($path, $actor->id, 'owner-session');
        $claim = $service->claim($claimedToken, $actor->id, 'owner-session');

        expect(fn () => $service->claim($claimedToken, $actor->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'sudah diproses')
            ->and(fn () => $service->claim($ownerToken, i5Actor()->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'bukan milik')
            ->and(fn () => $service->claim($sessionToken, $actor->id, 'other-session'))
            ->toThrow(RuntimeException::class, 'sesi berbeda');

        $service->complete($claimedToken, $claim['claim_id'], []);

        expect(fn () => $service->claim($claimedToken, $actor->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'sudah diproses');

        Date::setTestNow('2026-11-25 08:31:00');

        expect(fn () => $service->claim($expiredToken, $actor->id, 'owner-session'))
            ->toThrow(RuntimeException::class, 'kedaluwarsa');
    } finally {
        @unlink($path);
    }
});

it('stores final blocked rows privately and exports a formula safe result report', function () {
    $ready = i5Employee(['employee_number' => 'REPORT-READY']);
    $blocked = i5Employee(['employee_number' => 'REPORT-BLOCKED', 'name' => '=Dangerous Name']);
    $path = i5Workbook([
        i5Row($ready, [3 => 'Report Updated']),
        i5Row($blocked, [9 => 'INVALID']),
    ]);

    try {
        $component = Livewire::actingAs(i5Actor())
            ->test(EmployeeBulkUpdate::class)
            ->set('file', i5Upload($path))
            ->call('previewUpdate')
            ->call('confirmUpdate')
            ->assertSet('result.updated', 1)
            ->assertSet('result.blocked', 1)
            ->call('downloadErrorReport')
            ->assertFileDownloaded('kesalahan-bulk-update-pegawai.csv');
        $report = base64_decode((string) data_get($component->effects, 'download.content'));
    } finally {
        @unlink($path);
    }

    expect($report)->toContain("'=Dangerous Name", 'Unit Utama adalah kolom readonly')
        ->not->toContain('password', 'session_id', 'employee-bulk-update-artifacts/', 'SQLSTATE');
});

it('applies every ready row beyond the 200 row public preview cap', function () {
    $rows = [];

    for ($index = 1; $index <= 201; $index++) {
        $employee = i5Employee(['employee_number' => 'BULK-I5-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT)]);
        $rows[] = i5Row($employee, [5 => 'Updated '.$index]);
    }

    $path = i5Workbook($rows);
    $actor = i5Actor();

    try {
        $parsedRows = app(EmployeeBulkUpdateSpreadsheet::class)->read($path, $actor);
        $result = app(EmployeeBulkUpdateApplyService::class)->apply($parsedRows, $actor);
    } finally {
        @unlink($path);
    }

    expect($result)->toMatchArray(['total' => 201, 'updated' => 201, 'unchanged' => 0, 'blocked' => 0])
        ->and(Employee::query()->where('position', 'like', 'Updated %')->count())->toBe(201);
});
