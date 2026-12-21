<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeAccountService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function h3Actor(string $role): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => true,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);
}

function h3Employee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $attributes));
}

function h3CreateEmployee(User $actor, string $number = 'H3-001'): Testable
{
    return Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', $number)
        ->set('name', 'Pegawai Otomatis')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('position', 'Staf')
        ->set('joinedAt', '2026-01-01')
        ->call('saveEmployee');
}

it('A and B automatically creates an employee account for authorized actors', function (string $role) {
    h3CreateEmployee(h3Actor($role))->assertRedirect(route('employees.index'));

    $employee = Employee::query()->where('employee_number', 'H3-001')->firstOrFail();
    $account = $employee->user()->firstOrFail();

    expect($account->role)->toBe(User::ROLE_EMPLOYEE)
        ->and($account->must_change_password)->toBeFalse()
        ->and($account->is_active)->toBeTrue()
        ->and($account->school_level)->toBeNull();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('C lets an ordinary admin create only the employee master', function () {
    h3CreateEmployee(h3Actor(User::ROLE_ADMIN))->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'H3-001')->firstOrFail();

    expect($employee->user_id)->toBeNull()
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->exists())->toBeFalse()
        ->and(session()->has('employee_one_time_credentials'))->toBeFalse();
});

it('D rejects TU and employee actors', function (string $role) {
    $actor = h3Actor($role);

    if ($role === User::ROLE_EMPLOYEE) {
        h3Employee(['user_id' => $actor->id]);
    }

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->assertForbidden();
})->with([
    'TU unit' => [User::ROLE_TU_UNIT],
    'employee' => [User::ROLE_EMPLOYEE],
]);

it('E creates a unique stable internal email without using employee PII', function () {
    $first = h3Employee(['employee_number' => 'NIP-PRIVATE-01', 'name' => 'Nama Privat']);
    $second = h3Employee(['employee_number' => 'NIP-PRIVATE-02', 'name' => 'Nama Lain']);
    User::factory()->create(['email' => 'employee-'.$first->id.'@accounts.invalid']);

    $firstAccount = app(EmployeeAccountService::class)->createAutomaticAccount($first->id);
    $secondAccount = app(EmployeeAccountService::class)->createAutomaticAccount($second->id);

    expect($firstAccount->email)->toEndWith('@accounts.invalid')
        ->not->toBe('employee-'.$first->id.'@accounts.invalid')
        ->not->toContain('NIP-PRIVATE', 'nama')
        ->and($secondAccount->email)->toBe('employee-'.$second->id.'@accounts.invalid')
        ->and($firstAccount->email)->not->toBe($secondAccount->email);
});

it('F G H and O keeps NIP on employee and stores the default password only as a hash', function () {
    Log::spy();
    $first = h3Employee(['employee_number' => 'H3-NIP-001']);
    $second = h3Employee(['employee_number' => 'H3-NIP-002']);

    $firstAccount = app(EmployeeAccountService::class)->createAutomaticAccount($first->id);
    $secondAccount = app(EmployeeAccountService::class)->createAutomaticAccount($second->id);

    expect($first->refresh()->employee_number)->toBe('H3-NIP-001')
        ->and($firstAccount->password)->not->toBe('password')
        ->and($secondAccount->password)->not->toBe('password')
        ->and($firstAccount->password)->not->toBe($secondAccount->password)
        ->and(Hash::check('password', $firstAccount->password))->toBeTrue()
        ->and(Hash::check('password', $secondAccount->password))->toBeTrue()
        ->and($firstAccount->must_change_password)->toBeFalse()
        ->and($firstAccount->role)->toBe(User::ROLE_EMPLOYEE);

    Log::shouldNotHaveReceived('debug');
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('notice');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('I and J rolls employee group unit and account back when account creation fails', function () {
    Date::setTestNow('2026-11-24 08:00:00');

    $actor = h3Actor(User::ROLE_SUPER_ADMIN);
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    $accountService = Mockery::mock(EmployeeAccountService::class)->makePartial();
    $accountService->shouldReceive('createAutomaticAccount')
        ->once()
        ->andThrow(ValidationException::withMessages(['account' => 'Simulasi kegagalan akun.']));
    app()->instance(EmployeeAccountService::class, $accountService);

    $component = Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'H3-ROLLBACK')
        ->set('name', 'Pegawai Rollback')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('joinedAt', '2026-01-01')
        ->set('placementUnitIds', [$unit->id])
        ->set('placementPrimaryUnitId', (string) $unit->id)
        ->set('attendanceGroupId', (string) $group->id)
        ->set('attendanceGroupEffectiveFrom', '2026-11-24')
        ->call('saveEmployee');

    $component->assertHasErrors(['account']);

    expect(Employee::query()->where('employee_number', 'H3-ROLLBACK')->exists())->toBeFalse()
        ->and(EmployeeUnit::query()->exists())->toBeFalse()
        ->and(EmployeeAttendanceGroupAssignment::query()->exists())->toBeFalse()
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->exists())->toBeFalse();
});

it('K prevents duplicate generated accounts for one employee', function () {
    $employee = h3Employee();
    $service = app(EmployeeAccountService::class);
    $service->createAutomaticAccount($employee->id);

    expect(fn () => $service->createAutomaticAccount($employee->id))
        ->toThrow(ValidationException::class);

    expect(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(1)
        ->and($employee->refresh()->user_id)->not->toBeNull();
});

it('L M and N does not create backfill or change credentials while editing', function () {
    $actor = h3Actor(User::ROLE_SUPER_ADMIN);
    $withoutAccount = h3Employee(['employee_number' => 'H3-NO-ACCOUNT']);
    $withAccount = h3Employee(['employee_number' => 'H3-WITH-ACCOUNT']);
    $account = app(EmployeeAccountService::class)->createAutomaticAccount($withAccount->id);
    $originalEmail = $account->email;
    $originalPasswordHash = $account->password;

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('edit', $withoutAccount->id)
        ->set('name', 'Tanpa Akun Diubah')
        ->call('saveEmployee')
        ->assertHasNoErrors()
        ->call('edit', $withAccount->id)
        ->set('employeeNumber', 'H3-NIP-CHANGED')
        ->set('name', 'Dengan Akun Diubah')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($withoutAccount->refresh()->user_id)->toBeNull()
        ->and($account->refresh()->email)->toBe($originalEmail)
        ->and($account->password)->toBe($originalPasswordHash)
        ->and(User::query()->where('role', User::ROLE_EMPLOYEE)->count())->toBe(1);
});

it('P keeps ordinary admins outside credential actions', function () {
    $employee = h3Employee();
    $admin = h3Actor(User::ROLE_ADMIN);

    expect($admin->can('manageAccount', $employee))->toBeFalse();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openCreateAccount')
        ->assertForbidden();
});

it('Q R and S reports automatic account creation without storing or rendering credentials', function () {
    $actor = h3Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    h3CreateEmployee($actor)
        ->assertRedirect(route('employees.index'))
        ->assertSessionHas('success', 'Data pegawai dan akun login berhasil ditambahkan.');

    $firstResponse = $this->actingAs($actor)->get(route('employees.index'));
    $firstResponse->assertOk()
        ->assertSee('Data pegawai dan akun login berhasil ditambahkan.')
        ->assertDontSee('Simpan Kredensial Pegawai')
        ->assertDontSee('Password Sementara');

    preg_match('/wire:snapshot="([^"]+)"/', $firstResponse->getContent(), $matches);
    $snapshot = html_entity_decode($matches[1] ?? '', ENT_QUOTES);

    expect($snapshot)->not->toContain('employee_one_time_credentials', 'temporary_password')
        ->and(session()->has('employee_one_time_credentials'))->toBeFalse();
});

it('Q reports master-only creation to an ordinary admin without credential state', function () {
    $admin = h3Actor(User::ROLE_ADMIN);

    h3CreateEmployee($admin)
        ->assertRedirect(route('employees.index'))
        ->assertSessionHas('success', 'Data pegawai berhasil ditambahkan.');

    $this->actingAs($admin)
        ->get(route('employees.index'))
        ->assertOk()
        ->assertSee('Data pegawai berhasil ditambahkan.')
        ->assertDontSee('Simpan Kredensial Pegawai');

    expect(session()->has('employee_one_time_credentials'))->toBeFalse()
        ->and(Employee::query()->where('employee_number', 'H3-001')->firstOrFail()->user_id)->toBeNull();
});

it('T does not expose automatic account credentials in session redirect or rendered HTML', function () {
    $actor = h3Actor(User::ROLE_SUPER_ADMIN);
    $component = h3CreateEmployee($actor)->assertRedirect(route('employees.index'));

    expect($component->effects['redirect'] ?? '')->toBe(route('employees.index'))
        ->and(session()->has('employee_one_time_credentials'))->toBeFalse()
        ->and((string) session('errors'))->not->toContain('temporary_password');

    $this->actingAs($actor)
        ->get(route('employees.index'))
        ->assertOk()
        ->assertDontSee('Simpan Kredensial Pegawai')
        ->assertDontSee('Password Sementara');
});

it('U and V keeps existing account linking and password reset working', function () {
    config(['session.driver' => 'database']);

    $service = app(EmployeeAccountService::class);
    $employee = h3Employee();
    $existingAccount = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

    $linked = $service->link($employee->id, $existingAccount->id);
    $reset = $service->resetPassword($employee->id);

    expect($linked->id)->toBe($existingAccount->id)
        ->and($employee->refresh()->user_id)->toBe($existingAccount->id)
        ->and(Hash::check('password', $reset->password))->toBeTrue()
        ->and($reset->must_change_password)->toBeFalse();
});

it('W logs an automatically created employee in by NIP without entering the forced flow', function () {
    $employee = h3Employee(['employee_number' => 'H3-LOGIN-001']);
    $account = app(EmployeeAccountService::class)->createAutomaticAccount($employee->id);

    $this->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => 'password',
    ])->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($account);
});
