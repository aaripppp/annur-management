<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Date::setTestNow('2026-11-24 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/** @return array{user: User, employee: Employee} */
function h4EmployeeLogin(array $userAttributes = [], array $employeeAttributes = []): array
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ], $userAttributes));
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'employee_number' => 'PEG-H4-001',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return compact('user', 'employee');
}

function h4Login(string $identifier, string $password = 'password', bool $remember = false): TestResponse
{
    return test()->post(route('login'), [
        'email' => $identifier,
        'password' => $password,
        'remember' => $remember,
    ]);
}

it('renders one Email or NIP identifier field without redesigning login', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Email / NIP')
        ->assertSeeHtml('name="email"')
        ->assertSeeHtml('type="text"')
        ->assertSeeHtml('placeholder="Masukkan email atau NIP"')
        ->assertSeeHtml('name="password"')
        ->assertSeeHtml('name="remember"');
});

it('A B C D and S authenticates eligible employees using normalized NIP', function (string $storedNip, string $submittedNip) {
    ['user' => $user] = h4EmployeeLogin(employeeAttributes: ['employee_number' => $storedNip]);

    h4Login($submittedNip)
        ->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
})->with([
    'standard NIP' => ['PEG-H4-001', 'PEG-H4-001'],
    'alphanumeric NIP' => ['ANNUR-A12B', 'ANNUR-A12B'],
    'lowercase normalized' => ['ANNUR-LOWER-01', '  annur-lower-01  '],
    'leading zero preserved' => ['001234567', '001234567'],
    'dots and leading zero preserved' => ['01.002.0003', '01.002.0003'],
]);

it('E F G H N and AA rejects invalid employee identities with the same generic message', function (string $case) {
    $identifier = match ($case) {
        'wrong password' => h4EmployeeLogin(employeeAttributes: ['employee_number' => 'H4-WRONG'])['employee']->employee_number,
        'employee without user' => Employee::factory()->create(['user_id' => null, 'employee_number' => 'H4-NO-USER'])->employee_number,
        'employee linked to non employee' => Employee::factory()->create([
            'user_id' => User::factory()->create(['role' => User::ROLE_ADMIN])->id,
            'employee_number' => 'H4-WRONG-ROLE',
        ])->employee_number,
        default => 'H4-NOT-FOUND',
    };
    $password = $case === 'wrong password' ? 'incorrect-password' : 'password';

    h4Login($identifier, $password)->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->toBe(trans('auth.failed'));
    $this->assertGuest();
})->with([
    'wrong password',
    'NIP not found',
    'employee without user',
    'employee linked to non employee',
]);

it('I and AB rejects employee email login with the generic response', function () {
    ['user' => $user] = h4EmployeeLogin(userAttributes: ['email' => 'employee-h4@accounts.invalid']);

    h4Login($user->email)->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->toBe(trans('auth.failed'));
    $this->assertGuest();
});

it('J K L and M preserves email login and role landing for non employees', function (string $role, ?SchoolLevel $schoolLevel, string $routeName) {
    $user = User::factory()->create([
        'role' => $role,
        'school_level' => $schoolLevel,
        'is_active' => true,
    ]);

    h4Login($user->email)
        ->assertRedirect(route($routeName, absolute: false));

    $this->assertAuthenticatedAs($user);
})->with([
    'admin' => [User::ROLE_ADMIN, null, 'dashboard'],
    'super admin' => [User::ROLE_SUPER_ADMIN, null, 'dashboard'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null, 'employees.index'],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD, 'siswa.index'],
]);

it('O P Q and R rejects ineligible users and employees generically', function (string $case) {
    ['user' => $user, 'employee' => $employee] = match ($case) {
        'inactive user' => h4EmployeeLogin(userAttributes: ['is_active' => false]),
        'inactive employee' => h4EmployeeLogin(employeeAttributes: ['is_active' => false]),
        'future employee' => h4EmployeeLogin(employeeAttributes: ['joined_at' => '2026-11-25']),
        'ended employee' => h4EmployeeLogin(employeeAttributes: ['ended_at' => '2026-11-23']),
    };

    h4Login($employee->employee_number)->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->toBe(trans('auth.failed'));
    $this->assertGuest();
    expect($user->isEmployee())->toBeTrue();
})->with([
    'inactive user',
    'inactive employee',
    'future employee',
    'ended employee',
]);

it('rejects inactive and unitless non employee accounts generically', function (array $attributes) {
    $user = User::factory()->create($attributes);

    h4Login($user->email)->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->toBe(trans('auth.failed'));
    $this->assertGuest();
})->with([
    'inactive admin' => [[
        'role' => User::ROLE_ADMIN,
        'is_active' => false,
    ]],
    'unitless TU' => [[
        'role' => User::ROLE_TU_UNIT,
        'school_level' => null,
        'is_active' => true,
    ]],
]);

it('T throttles NIP authentication after five failed attempts', function () {
    ['employee' => $employee] = h4EmployeeLogin(employeeAttributes: ['employee_number' => 'H4-THROTTLE']);

    foreach (range(1, 5) as $attempt) {
        h4Login($employee->employee_number, 'wrong-'.$attempt)
            ->assertSessionHasErrors(['email']);
    }

    h4Login($employee->employee_number, 'password')
        ->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->toContain(trans('auth.throttle', [
        'seconds' => 60,
        'minutes' => 1,
    ]));
    $this->assertGuest();
});

it('U shares the throttle between NIP case variants and employee email', function () {
    ['user' => $user, 'employee' => $employee] = h4EmployeeLogin(
        userAttributes: ['email' => 'h4-throttle@accounts.invalid'],
        employeeAttributes: ['employee_number' => 'H4-MIXED-CASE'],
    );

    foreach (['h4-mixed-case', 'H4-MIXED-CASE', $user->email, 'h4-mixed-case', $user->email] as $identifier) {
        h4Login($identifier, 'wrong-password')->assertSessionHasErrors(['email']);
    }

    h4Login($employee->employee_number, 'password')->assertSessionHasErrors(['email']);

    expect(session('errors')->first('email'))->not->toBe(trans('auth.failed'));
    $this->assertGuest();
});

it('V regenerates the session after successful employee login', function () {
    ['employee' => $employee] = h4EmployeeLogin();
    $this->withSession(['h4-session-marker' => true]);
    $previousSessionId = session()->getId();

    h4Login($employee->employee_number)->assertRedirect(route('employee.home', absolute: false));

    expect(session()->getId())->not->toBe($previousSessionId)
        ->and(session('h4-session-marker'))->toBeTrue();
});

it('W keeps remember me working for NIP authentication', function () {
    ['user' => $user, 'employee' => $employee] = h4EmployeeLogin();

    $response = h4Login($employee->employee_number, remember: true);

    $response->assertRedirect(route('employee.home', absolute: false))
        ->assertCookie(Auth::guard('web')->getRecallerName());
    $this->assertAuthenticatedAs($user);
});

it('X keeps logout working after NIP authentication', function () {
    ['employee' => $employee] = h4EmployeeLogin();
    h4Login($employee->employee_number);

    $this->post(route('logout'))
        ->assertRedirect(route('login', absolute: false));

    $this->assertGuest();
});

it('Y sends a legacy flagged employee directly to employee home', function () {
    ['user' => $user, 'employee' => $employee] = h4EmployeeLogin(userAttributes: ['must_change_password' => true]);

    h4Login($employee->employee_number)
        ->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('Z keeps employee route isolation after NIP login', function () {
    ['employee' => $employee] = h4EmployeeLogin();
    h4Login($employee->employee_number);

    $this->get(route('dashboard'))
        ->assertRedirect(route('employee.home'));

    $this->get(route('employee.home'))->assertOk();
});
