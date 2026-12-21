<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-24 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/** @return array{user: User, employee: Employee} */
function h5Employee(
    bool $mustChangePassword = true,
    array $employeeAttributes = [],
    array $userAttributes = [],
): array {
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'must_change_password' => $mustChangePassword,
    ], $userAttributes));
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'employee_number' => 'H5-EMP-001',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return compact('user', 'employee');
}

function h5Login(Employee $employee, string $password = 'password', bool $remember = false): TestResponse
{
    return test()->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => $password,
        'remember' => $remember,
    ]);
}

/** @return array{current_password: string, password: string, password_confirmation: string} */
function h5PasswordPayload(string $current = 'password', string $new = 'new-secure-password'): array
{
    return [
        'current_password' => $current,
        'password' => $new,
        'password_confirmation' => $new,
    ];
}

function h5Snapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/** @return array{snapshot: string, updates: array<never>, calls: array<never>} */
function h5LivewirePayload(string $snapshot): array
{
    return [
        'snapshot' => $snapshot,
        'updates' => [],
        'calls' => [],
    ];
}

it('A B and C sends every eligible employee directly to employee home regardless of the legacy flag', function (bool $flag) {
    ['user' => $user, 'employee' => $employee] = h5Employee($flag);

    h5Login($employee)->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
    $this->get(route('employee.home'))->assertOk();
})->with([
    'legacy flag true' => [true],
    'flag false' => [false],
]);

it('I J and K leaves non employee email login and landing routes unchanged', function (string $role, ?SchoolLevel $schoolLevel, string $routeName) {
    $user = User::factory()->create([
        'role' => $role,
        'school_level' => $schoolLevel,
        'must_change_password' => true,
    ]);

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route($routeName, absolute: false));
})->with([
    'admin' => [User::ROLE_ADMIN, null, 'dashboard'],
    'super admin' => [User::ROLE_SUPER_ADMIN, null, 'dashboard'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null, 'employees.index'],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD, 'siswa.index'],
]);

it('D E F and G lets employees with either flag value use home and profile without a forced redirect', function (bool $flag) {
    ['user' => $user] = h5Employee($flag);

    $this->actingAs($user)->get(route('employee.home'))->assertOk();
    $this->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSeeHtml('name="current_password"')
        ->assertSeeHtml('name="password"')
        ->assertSeeHtml('name="password_confirmation"');

    $this->get(route('employee.password.change-required'))
        ->assertRedirect(route('employee.home'));
})->with([
    'legacy flag true' => [true],
    'flag false' => [false],
]);

it('V supports optional profile password access for every employee classification', function (EmploymentType $employmentType) {
    ['user' => $user] = h5Employee(true, ['employment_type' => $employmentType]);

    $this->actingAs($user)
        ->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee('Ubah Password');
})->with([
    'teacher' => [EmploymentType::Teacher],
    'staff' => [EmploymentType::Staff],
]);

it('W lets a legacy flagged employee use its valid Livewire PWA component', function () {
    ['user' => $user] = h5Employee(true);
    $page = $this->actingAs($user)->get(route('employee.home'))->assertOk();
    $snapshot = h5Snapshot($page->getContent());

    $this->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [h5LivewirePayload($snapshot)],
        ])->assertOk();
});

it('H X and Y keeps admin routes and forbidden Livewire components isolated from employees', function () {
    ['user' => $user] = h5Employee(true);
    $employeePage = $this->actingAs($user)->get(route('employee.home'))->assertOk();
    $employeeSnapshot = h5Snapshot($employeePage->getContent());

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $adminPage = $this->actingAs($admin)->get(route('dashboard'))->assertOk();
    $adminSnapshot = h5Snapshot($adminPage->getContent());

    $this->actingAs($user->fresh())
        ->get(route('dashboard'))
        ->assertRedirect(route('employee.home'));

    $this->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [h5LivewirePayload($adminSnapshot)],
        ])->assertForbidden();

    $this->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [
                h5LivewirePayload($employeeSnapshot),
                h5LivewirePayload($adminSnapshot),
            ],
        ])->assertForbidden();
});

it('keeps the forced-change route as unreachable dead code for every actor', function (string $actor) {
    if ($actor === 'guest') {
        $this->get(route('employee.password.change-required'))->assertRedirect(route('employee.login'));

        return;
    }

    $user = $actor === 'employee'
        ? h5Employee(true)['user']
        : User::factory()->create(['role' => User::ROLE_ADMIN]);
    $response = $this->actingAs($user)->get(route('employee.password.change-required'));

    $actor === 'employee'
        ? $response->assertRedirect(route('employee.home'))
        : $response->assertForbidden();
})->with(['guest', 'employee', 'admin']);

it('P and Q keeps the password and dormant flag unchanged after invalid optional updates', function (array $payload, string $field) {
    ['user' => $user] = h5Employee(true);
    $originalHash = $user->password;

    $this->actingAs($user)
        ->from(route('employee.profile.edit'))
        ->put(route('employee.password.update'), $payload)
        ->assertSessionHasErrorsIn('updatePassword', $field)
        ->assertRedirect(route('employee.profile.edit'));

    expect($user->refresh()->password)->toBe($originalHash)
        ->and($user->must_change_password)->toBeTrue();
})->with([
    'wrong current password' => [h5PasswordPayload('wrong-password'), 'current_password'],
    'confirmation mismatch' => [[
        'current_password' => 'password',
        'password' => 'new-secure-password',
        'password_confirmation' => 'different-password',
    ], 'password'],
]);

it('keeps normal profile behavior by allowing an employee to submit the current password as the new password', function () {
    ['user' => $user] = h5Employee(true);

    $this->actingAs($user)
        ->from(route('employee.profile.edit'))
        ->put(route('employee.password.update'), h5PasswordPayload(new: 'password'))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('employee.profile.edit'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and($user->must_change_password)->toBeTrue();
});

it('R S T and U updates only the employee password and preserves dormant metadata and identity', function () {
    ['user' => $user, 'employee' => $employee] = h5Employee(true);
    $oldHash = $user->password;
    $originalEmail = $user->email;
    $originalRole = $user->role;
    $originalEmployeeNumber = $employee->employee_number;

    $this->actingAs($user)
        ->from(route('employee.profile.edit'))
        ->put(route('employee.password.update'), h5PasswordPayload())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('employee.profile.edit'));

    expect($user->refresh()->password)->not->toBe($oldHash)
        ->and(Hash::check('new-secure-password', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeTrue()
        ->and($user->email)->toBe($originalEmail)
        ->and($user->role)->toBe($originalRole)
        ->and($employee->refresh()->employee_number)->toBe($originalEmployeeNumber);

    $this->post(route('employee.logout'));
    h5Login($employee, 'password')->assertSessionHasErrors(['email']);
    $this->assertGuest();

    h5Login($employee, 'new-secure-password')
        ->assertRedirect(route('employee.home', absolute: false));
});

it('AC keeps the existing admin reset behavior while no longer blocking the employee session', function (string $role) {
    config(['session.driver' => 'database']);

    ['user' => $user, 'employee' => $employee] = h5Employee(false);
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('openResetPassword')
        ->call('resetAccountPassword')
        ->assertHasNoErrors();

    expect($user->refresh()->must_change_password)->toBeFalse()
        ->and(Hash::check('password', $user->password))->toBeTrue();

    $this->actingAs($user)->get(route('employee.home'))->assertOk();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('keeps non employee password updates unchanged', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'must_change_password' => true,
    ]);

    $this->actingAs($admin)
        ->from(route('profile.edit'))
        ->put(route('password.update'), h5PasswordPayload())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($admin->refresh()->must_change_password)->toBeTrue()
        ->and(Hash::check('new-secure-password', $admin->password))->toBeTrue();
});

it('Z preserves remember me without widening employee route access', function () {
    ['user' => $user, 'employee' => $employee] = h5Employee(true);

    h5Login($employee, remember: true)->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($user);
    $this->get(route('employee.home'))->assertOk();
    $this->get(route('dashboard'))->assertRedirect(route('employee.home'));
});

it('L M N and O rejects ineligible employees regardless of their dormant flag', function (array $employeeAttributes, array $userAttributes = []) {
    ['employee' => $employee] = h5Employee(true, $employeeAttributes, $userAttributes);

    h5Login($employee)->assertSessionHasErrors(['email']);
    $this->assertGuest();
})->with([
    'inactive user' => [[], ['is_active' => false]],
    'inactive employee' => [['is_active' => false]],
    'not started' => [['joined_at' => '2026-11-25']],
    'ended' => [['ended_at' => '2026-11-23']],
]);

it('AD does not expose submitted passwords in URLs logs snapshots or rendered pages', function () {
    Log::spy();
    ['user' => $user] = h5Employee(true);
    $newPassword = 'h5-private-new-password';
    $profile = $this->actingAs($user)->get(route('employee.profile.edit'))->assertOk();
    $snapshot = h5Snapshot($profile->getContent());

    $response = $this->from(route('employee.profile.edit'))
        ->put(route('employee.password.update'), h5PasswordPayload(new: $newPassword));

    expect((string) $response->headers->get('Location'))->not->toContain($newPassword)
        ->and($snapshot)->not->toContain($newPassword);
    Log::shouldNotHaveReceived('debug');
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');

    $this->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertDontSee($newPassword);
});

it('AB keeps logout working for a legacy flagged employee', function () {
    ['user' => $user] = h5Employee(true);

    $this->actingAs($user)
        ->post(route('employee.logout'))
        ->assertRedirect(route('employee.login'));

    $this->assertGuest();
});
