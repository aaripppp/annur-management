<?php

use App\Enums\EmployeeGender;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function employeeMasterAdministrator(string $role = User::ROLE_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function employeeMasterPortalUser(): User
{
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    Employee::factory()->create([
        'user_id' => $user->id,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return $user;
}

it('allows administrators and super administrators to open employee master', function (string $role) {
    $this->actingAs(employeeMasterAdministrator($role))
        ->get(route('employees.index'))
        ->assertOk()
        ->assertSee('Master Data Pegawai');
})->with([User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN]);

it('blocks guest TU and employee access to employee master', function (string $actor) {
    if ($actor === 'guest') {
        $this->get(route('employees.index'))->assertRedirect(route('login'));

        return;
    }

    $user = $actor === 'TU'
        ? User::factory()->create(['role' => User::ROLE_TU_UNIT, 'school_level' => SchoolLevel::SD])
        : employeeMasterPortalUser();

    $response = $this->actingAs($user)->get(route('employees.index'));
    $response->assertRedirect(route($actor === 'TU' ? 'tu.pending' : 'employee.home'));

    Livewire::actingAs($user)->test(EmployeeManagement::class)->assertForbidden();
})->with(['guest', 'TU', 'employee']);

it('creates an employee without creating a login account', function () {
    $admin = employeeMasterAdministrator();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', ' peg-100 ')
        ->set('name', 'Ahmad Fauzan')
        ->set('employmentType', EmploymentType::Teacher->value)
        ->set('position', 'Guru Matematika')
        ->set('joinedAt', '2026-01-01')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'PEG-100')->firstOrFail();

    expect($employee)
        ->name->toBe('Ahmad Fauzan')
        ->employment_type->toBe(EmploymentType::Teacher)
        ->user_id->toBeNull()
        ->and(User::query()->where('email', 'like', '%ahmad%')->exists())->toBeFalse();
});

it('edits employee identity while retaining its account link and status', function () {
    $admin = employeeMasterAdministrator();
    $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
        'employee_number' => 'PEG-OLD',
        'is_active' => false,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('employeeNumber', 'PEG-NEW')
        ->set('name', 'Nama Baru')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('position', 'Staf TU')
        ->set('joinedAt', '2025-01-01')
        ->set('endedAt', '')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->refresh())
        ->employee_number->toBe('PEG-NEW')
        ->name->toBe('Nama Baru')
        ->position->toBe('Staf TU')
        ->user_id->toBe($user->id)
        ->is_active->toBeFalse();
});

it('rejects a stale employee form when editable identity changed', function (array $latestChanges, string $attribute, mixed $expected) {
    $admin = employeeMasterAdministrator();
    $employee = Employee::factory()->create([
        'employee_number' => 'CONFLICT-001',
        'name' => 'Nama Awal',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru',
    ]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Perubahan Form Lama');

    Employee::query()->whereKey($employee->id)->update($latestChanges);

    $component->call('saveEmployee')
        ->assertHasErrors(['employeeConflict'])
        ->assertSet('isEmployeeFormOpen', true)
        ->assertSee('Silakan muat ulang data terbaru');

    $actual = $employee->refresh()->getAttribute($attribute);

    if ($actual instanceof EmploymentType) {
        $actual = $actual->value;
    }

    expect($actual)->toBe($expected)
        ->and($employee->name)->not->toBe('Perubahan Form Lama');
})->with([
    'NIP' => [['employee_number' => 'CONFLICT-LATEST'], 'employee_number', 'CONFLICT-LATEST'],
    'name' => [['name' => 'Nama Bulk Terbaru'], 'name', 'Nama Bulk Terbaru'],
    'employment type' => [['employment_type' => EmploymentType::Staff->value], 'employment_type', EmploymentType::Staff->value],
    'position' => [['position' => 'Jabatan Bulk Terbaru'], 'position', 'Jabatan Bulk Terbaru'],
]);

it('rejects the second of two stale administrator forms', function () {
    $firstAdmin = employeeMasterAdministrator();
    $secondAdmin = employeeMasterAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN);
    $employee = Employee::factory()->create(['name' => 'Nama Bersama']);

    $firstForm = Livewire::actingAs($firstAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Simpan Admin Pertama');
    $secondForm = Livewire::actingAs($secondAdmin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Simpan Admin Kedua');

    Livewire::actingAs($firstAdmin);
    $firstForm->call('saveEmployee')->assertHasNoErrors();
    Livewire::actingAs($secondAdmin);
    $secondForm->call('saveEmployee')->assertHasErrors(['employeeConflict']);

    expect($employee->refresh()->name)->toBe('Simpan Admin Pertama');
});

it('keeps same-actor edit tabs bound to separate snapshots', function () {
    $admin = employeeMasterAdministrator();
    $employee = Employee::factory()->create(['name' => 'Nama Awal Dua Tab']);
    $firstTab = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Simpan Tab Pertama');
    $secondTab = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Simpan Tab Kedua');

    expect($firstTab->get('employeeEditToken'))->not->toBe($secondTab->get('employeeEditToken'));

    $firstTab->call('saveEmployee')->assertHasNoErrors();
    $secondTab->call('saveEmployee')->assertHasErrors(['employeeConflict']);

    expect($employee->refresh()->name)->toBe('Simpan Tab Pertama');
});

it('binds edit snapshots to actor and employee and reloads current data safely', function () {
    $admin = employeeMasterAdministrator();
    $first = Employee::factory()->create(['name' => 'Pegawai Pertama', 'position' => 'Posisi Awal']);
    $second = Employee::factory()->create(['name' => 'Pegawai Kedua']);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $first->id)
        ->set('name', 'Upaya Snapshot Silang');
    $firstToken = $component->get('employeeEditToken');

    $secondComponent = Livewire::actingAs($admin)->test(EmployeeManagement::class)->call('edit', $second->id);
    $secondToken = $secondComponent->get('employeeEditToken');
    $secondSnapshot = session()->get("employee_edit_snapshot_{$admin->id}_{$second->id}_{$secondToken}");
    session()->put("employee_edit_snapshot_{$admin->id}_{$first->id}_{$firstToken}", $secondSnapshot);

    $component->call('saveEmployee')->assertHasErrors(['employeeConflict']);
    expect($first->refresh()->name)->toBe('Pegawai Pertama');

    Employee::query()->whereKey($first->id)->update(['name' => 'Data Terbaru']);
    $component->call('edit', $first->id)
        ->assertSet('name', 'Data Terbaru')
        ->set('position', 'Posisi Setelah Reload')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($first->refresh()->name)->toBe('Data Terbaru')
        ->and($first->position)->toBe('Posisi Setelah Reload');
});

it('reauthorizes the actor inside the employee save transaction', function () {
    $admin = employeeMasterAdministrator();
    $employee = Employee::factory()->create(['name' => 'Nama Aman']);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Tidak Boleh Tersimpan');

    User::query()->whereKey($admin->id)->update(['role' => User::ROLE_TU_UNIT]);

    $component->call('saveEmployee')->assertForbidden();

    expect($employee->refresh()->name)->toBe('Nama Aman');
});

it('does not synchronize or partially mutate a linked account on conflict', function () {
    $admin = employeeMasterAdministrator();
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'name' => 'Akun Terbaru',
        'position' => 'Posisi Akun Terbaru',
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'name' => 'Nama Awal',
        'position' => 'Posisi Awal',
    ]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Form Lama')
        ->set('position', 'Posisi Form Lama');

    Employee::query()->whereKey($employee->id)->update([
        'name' => 'Nama Bulk Terbaru',
        'position' => 'Jabatan Bulk Terbaru',
    ]);

    $component->call('saveEmployee')->assertHasErrors(['employeeConflict']);

    expect($employee->refresh())
        ->name->toBe('Nama Bulk Terbaru')
        ->position->toBe('Jabatan Bulk Terbaru')
        ->user_id->toBe($account->id)
        ->and($account->refresh())
        ->name->toBe('Akun Terbaru')
        ->position->toBe('Posisi Akun Terbaru')
        ->and(User::query()->count())->toBe(2);
});

it('rejects duplicate numbers invalid employment types and invalid work periods', function (string $field, mixed $value) {
    $admin = employeeMasterAdministrator();
    Employee::factory()->create(['employee_number' => 'PEG-DUP']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'PEG-NEW')
        ->set('name', 'Pegawai Validasi')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2026-01-10')
        ->set($field, $value)
        ->call('saveEmployee');

    $component->assertHasErrors($field);
})->with([
    'duplicate number' => ['employeeNumber', 'PEG-DUP'],
    'invalid type' => ['employmentType', 'driver'],
    'invalid period' => ['endedAt', '2026-01-09'],
]);

it('does not allow employment edits to invalidate assignment history', function () {
    $admin = employeeMasterAdministrator();
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('endedAt', '2025-12-31')
        ->call('saveEmployee')
        ->assertHasErrors(['endedAt']);

    expect($employee->refresh()->ended_at)->toBeNull();
});

it('deactivates without deleting history or linked user and reactivates without changing user status', function () {
    $admin = employeeMasterAdministrator();
    $linkedUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => false]);
    $employee = Employee::factory()->create([
        'user_id' => $linkedUser->id,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    $schedule = EmployeeWorkSchedule::factory()->create(['employee_id' => $employee->id]);
    $attendance = EmployeeAttendance::factory()->create(['employee_id' => $employee->id]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openStatusConfirmation', $employee->id)
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSet('statusEmployeeId', $employee->id)
        ->assertSee('Nonaktifkan Pegawai')
        ->assertSee($employee->employee_number)
        ->assertSee('Riwayat absensi dan akun tidak akan dihapus.')
        ->assertSeeHtml('data-testid="employee-status-modal"')
        ->assertSeeHtml('w-full max-w-lg')
        ->assertSeeHtml('flex flex-col-reverse gap-3');

    expect($employee->refresh()->is_active)->toBeTrue();

    $component
        ->call('closeStatusConfirmation')
        ->assertSet('isStatusConfirmationOpen', false);

    expect($employee->refresh()->is_active)->toBeTrue();

    $component
        ->call('openStatusConfirmation', $employee->id)
        ->call('confirmStatusChange')
        ->assertHasNoErrors()
        ->assertSet('isStatusConfirmationOpen', false);

    expect($employee->refresh()->is_active)->toBeFalse()
        ->and($assignment->fresh())->not->toBeNull()
        ->and($schedule->fresh())->not->toBeNull()
        ->and($attendance->fresh())->not->toBeNull()
        ->and($employee->user_id)->toBe($linkedUser->id);

    $component
        ->call('openStatusConfirmation', $employee->id)
        ->assertSee('Aktifkan Pegawai')
        ->assertSee('Pegawai akan diaktifkan kembali.')
        ->call('confirmStatusChange')
        ->call('confirmStatusChange')
        ->assertHasNoErrors();

    expect($employee->refresh()->is_active)->toBeTrue()
        ->and($linkedUser->refresh()->is_active)->toBeFalse()
        ->and(Employee::query()->count())->toBe(1)
        ->and(EmployeeUnit::query()->count())->toBe(1)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(1)
        ->and(EmployeeAttendance::query()->count())->toBe(1);
});

it('rejects reactivation outside the employment period', function () {
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => '2026-11-17',
        'is_active' => false,
    ]);

    Livewire::actingAs(employeeMasterAdministrator())
        ->test(EmployeeManagement::class)
        ->call('openStatusConfirmation', $employee->id)
        ->call('confirmStatusChange')
        ->assertHasErrors(['status']);

    expect($employee->refresh()->is_active)->toBeFalse();
});

it('rejects a stale employee status confirmation', function () {
    $employee = Employee::factory()->create(['is_active' => true]);
    $component = Livewire::actingAs(employeeMasterAdministrator())
        ->test(EmployeeManagement::class)
        ->call('openStatusConfirmation', $employee->id);

    Employee::query()->whereKey($employee)->update(['is_active' => false]);

    $component
        ->call('confirmStatusChange')
        ->assertHasErrors(['status'])
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSee('Status pegawai telah berubah');

    expect($employee->refresh()->is_active)->toBeFalse();
});

it('reauthorizes employee status changes when they are confirmed', function () {
    $admin = employeeMasterAdministrator();
    $employee = Employee::factory()->create(['is_active' => true]);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('openStatusConfirmation', $employee->id);

    $admin->update(['is_active' => false]);

    $component->call('confirmStatusChange')->assertForbidden();

    expect($employee->refresh()->is_active)->toBeTrue();
});

it('uses a custom modal instead of native confirmation for employee status actions', function () {
    $employee = Employee::factory()->create();
    $html = Livewire::actingAs(employeeMasterAdministrator())
        ->test(EmployeeManagement::class)
        ->html();

    expect($html)
        ->toContain('wire:click="openStatusConfirmation('.$employee->id.')"')
        ->not->toMatch('/data-testid="employee-status-action-'.$employee->id.'"[^>]*wire:confirm/');
});

it('filters employees by search type unit and status and paginates results', function () {
    $admin = employeeMasterAdministrator();
    $unit = SchoolUnit::factory()->create(['code' => 'FILTER']);
    $target = Employee::factory()->create([
        'employee_number' => 'TARGET-001',
        'name' => 'Nama Target',
        'employment_type' => EmploymentType::Teacher,
        'position' => 'Guru Target',
        'is_active' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $target->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    Employee::factory()->count(12)->create([
        'employment_type' => EmploymentType::Staff,
        'is_active' => false,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->set('search', 'TARGET-001')
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('unitFilter', (string) $unit->id)
        ->set('statusFilter', 'active')
        ->assertSee('Nama Target');

    expect($component->viewData('employees')->total())->toBe(1);

    $allComponent = Livewire::actingAs($admin)->test(EmployeeManagement::class);
    expect($allComponent->viewData('employees')->perPage())->toBe(10)
        ->and($allComponent->viewData('employees')->total())->toBe(13);
});

it('orders active employees before inactive employees prior to pagination and numbers rows across pages', function () {
    $admin = employeeMasterAdministrator();
    $firstNewest = Employee::factory()->create([
        'name' => 'Newest Lower ID',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    $secondNewest = Employee::factory()->create([
        'name' => 'Newest Higher ID',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    Employee::factory()->count(8)->create([
        'is_active' => true,
        'created_at' => '2026-11-17 07:00:00',
    ]);
    $newestInactive = Employee::factory()->create([
        'name' => 'Newest Inactive',
        'is_active' => false,
        'created_at' => '2026-11-19 07:00:00',
    ]);

    $component = Livewire::actingAs($admin)->test(EmployeeManagement::class);
    $firstPage = $component->viewData('employees');

    expect($firstPage->pluck('id')->take(2)->all())->toBe([$secondNewest->id, $firstNewest->id])
        ->and($firstPage->pluck('is_active')->unique()->all())->toBe([true])
        ->and($firstPage->pluck('id'))->not->toContain($newestInactive->id)
        ->and($component->html())->toMatch('/data-testid="employee-row-number-'.$secondNewest->id.'"[^>]*>1<\/td>/');

    $component->call('gotoPage', 2);

    expect($component->viewData('employees')->first()->id)->toBe($newestInactive->id)
        ->and($component->viewData('employees')->firstItem())->toBe(11)
        ->and($component->html())->toMatch('/data-testid="employee-row-number-'.$newestInactive->id.'"[^>]*>11<\/td>/');

    $component
        ->set('search', 'employee-that-does-not-exist')
        ->assertSee('Tidak ada data pegawai ditemukan.');
});

it('calculates employee statistics across the full filtered result before pagination', function () {
    $admin = employeeMasterAdministrator();
    $selectedUnit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $maleEmployees = collect();

    foreach (range(1, 11) as $index) {
        $maleEmployees->push(Employee::factory()->create([
            'employee_number' => 'STAT-M-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'employment_type' => EmploymentType::Teacher,
            'gender' => EmployeeGender::Male,
            'is_active' => true,
        ]));
    }

    $femaleEmployee = Employee::factory()->create([
        'employee_number' => 'STAT-F-01',
        'employment_type' => EmploymentType::Teacher,
        'gender' => EmployeeGender::Female,
        'is_active' => true,
    ]);
    $employeeWithoutGender = Employee::factory()->create([
        'employee_number' => 'STAT-N-01',
        'employment_type' => EmploymentType::Teacher,
        'gender' => null,
        'is_active' => false,
    ]);

    foreach ($maleEmployees->push($femaleEmployee, $employeeWithoutGender) as $employee) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $selectedUnit->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    EmployeeUnit::factory()->create([
        'employee_id' => $maleEmployees->first()->id,
        'school_unit_id' => $otherUnit->id,
        'effective_from' => '2026-01-01',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->set('search', 'STAT-')
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('unitFilter', (string) $selectedUnit->id);

    expect($component->viewData('employees')->count())->toBe(10)
        ->and($component->viewData('employees')->total())->toBe(13)
        ->and($component->viewData('employeeStatistics'))->toBe([
            'total' => 13,
            'male' => 11,
            'female' => 1,
            'active' => 12,
            'inactive' => 1,
        ]);

    $component->set('statusFilter', 'inactive');

    expect($component->viewData('employeeStatistics'))->toBe([
        'total' => 1,
        'male' => 0,
        'female' => 0,
        'active' => 0,
        'inactive' => 1,
    ]);
});

it('regroups and renumbers employees after activation and deactivation', function () {
    $admin = employeeMasterAdministrator();
    $newerActive = Employee::factory()->create([
        'name' => 'Aktif Lebih Baru',
        'is_active' => true,
        'created_at' => '2026-11-18 07:00:00',
    ]);
    $olderActive = Employee::factory()->create([
        'name' => 'Aktif Lebih Lama',
        'is_active' => true,
        'created_at' => '2026-11-17 07:00:00',
    ]);
    $newerInactive = Employee::factory()->create([
        'name' => 'Nonaktif Lebih Baru',
        'is_active' => false,
        'created_at' => '2026-11-19 07:00:00',
    ]);
    $reactivated = Employee::factory()->create([
        'name' => 'Pegawai Diaktifkan Kembali',
        'is_active' => false,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'created_at' => '2026-11-16 07:00:00',
    ]);

    $component = Livewire::actingAs($admin)->test(EmployeeManagement::class);

    expect($component->viewData('employees')->pluck('id')->all())->toBe([
        $newerActive->id,
        $olderActive->id,
        $newerInactive->id,
        $reactivated->id,
    ]);

    $component
        ->call('openStatusConfirmation', $reactivated->id)
        ->call('confirmStatusChange')
        ->assertHasNoErrors();

    expect($component->viewData('employees')->pluck('id')->all())->toBe([
        $newerActive->id,
        $olderActive->id,
        $reactivated->id,
        $newerInactive->id,
    ])->and($component->html())
        ->toMatch('/data-testid="employee-row-number-'.$reactivated->id.'"[^>]*>3<\/td>/');

    $component
        ->call('openStatusConfirmation', $newerActive->id)
        ->call('confirmStatusChange')
        ->assertHasNoErrors();

    expect($component->viewData('employees')->pluck('id')->all())->toBe([
        $olderActive->id,
        $reactivated->id,
        $newerInactive->id,
        $newerActive->id,
    ])->and($component->html())
        ->toMatch('/data-testid="employee-row-number-'.$olderActive->id.'"[^>]*>1<\/td>/')
        ->toMatch('/data-testid="employee-row-number-'.$newerActive->id.'"[^>]*>4<\/td>/');
});

it('keeps employee list queries bounded as row count grows', function () {
    $admin = employeeMasterAdministrator(User::ROLE_SUPER_ADMIN);

    $countQueries = function (int $employeeCount) use ($admin): int {
        EmployeeAttendanceGroupAssignment::query()->delete();
        EmployeeUnit::query()->delete();
        Employee::query()->delete();
        Employee::factory()->count($employeeCount)->create();
        $employee = Employee::query()->latest('id')->firstOrFail();
        $schoolUnit = SchoolUnit::factory()->create();
        $attendanceGroup = AttendanceGroup::factory()->create();
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $schoolUnit->id,
            'effective_from' => '2026-01-01',
        ]);
        EmployeeAttendanceGroupAssignment::factory()->create([
            'employee_id' => $employee->id,
            'attendance_group_id' => $attendanceGroup->id,
            'effective_from' => '2026-01-01',
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::actingAs($admin)->test(EmployeeManagement::class)->html();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))->count();
    };

    $singleEmployeeQueryCount = $countQueries(1);
    $fifteenEmployeeQueryCount = $countQueries(15);

    expect($singleEmployeeQueryCount)
        ->toBe($fifteenEmployeeQueryCount)
        ->toBe(7);
});

it('shows employee administration navigation only to authorized admin roles', function (string $role, bool $shouldSee) {
    $user = match ($role) {
        User::ROLE_EMPLOYEE => employeeMasterPortalUser(),
        User::ROLE_TU_UNIT => User::factory()->create(['role' => $role, 'school_level' => SchoolLevel::SD]),
        default => employeeMasterAdministrator($role),
    };
    $route = match ($role) {
        User::ROLE_EMPLOYEE => 'employee.home',
        User::ROLE_TU_UNIT => 'siswa.index',
        default => 'dashboard',
    };
    $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();
    preg_match('/<aside[^>]*id="main-sidebar".*?<\/aside>/s', $html, $matches);
    $sidebar = $matches[0] ?? '';

    expect(str_contains($sidebar, route('employees.index')))->toBe($shouldSee)
        ->and(str_contains($sidebar, route('school-units.index')))->toBe($shouldSee);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin' => [User::ROLE_ADMIN, true],
    'TU' => [User::ROLE_TU_UNIT, false],
    'employee' => [User::ROLE_EMPLOYEE, false],
]);

it('shows TU attendance navigation without exposing employee administration', function () {
    $tuUnit = User::factory()->create([
        'role' => User::ROLE_TU_UNIT,
        'school_level' => SchoolLevel::SD,
    ]);
    $html = $this->actingAs($tuUnit)->get(route('siswa.index'))->assertOk()->getContent();
    preg_match('/<aside[^>]*id="main-sidebar".*?<\/aside>/s', $html, $matches);
    $sidebar = $matches[0] ?? '';

    expect($sidebar)->toContain('Kepegawaian')
        ->toContain(route('daily-attendance-monitoring.index'))
        ->toContain(route('attendance-recap.index'))
        ->toContain(route('attendance-report.index'))
        ->not->toContain(route('employees.index'))
        ->not->toContain(route('school-units.index'))
        ->not->toContain(route('akun.index'));
});
