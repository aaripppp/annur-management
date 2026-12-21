<?php

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-17 08:00:00 Asia/Jakarta');
    RateLimiter::clear('employee-login-test');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array{user: User, employee: Employee} */
function employeeLoginPortalAccount(array $userAttributes = [], array $employeeAttributes = []): array
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'password' => 'password',
    ], $userAttributes));
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'employee_number' => '0012345',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return ['user' => $user->fresh(), 'employee' => $employee->fresh()];
}

it('renders the employee login portal and redirects the employee entry point there', function () {
    $this->get(route('employee.entry'))
        ->assertRedirect(route('employee.login'));

    $this->get(route('employee.login'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Selamat datang.')
        ->assertSee('Masuk ke akun pegawai Anda.')
        ->assertSee('EMPLOYEE SPACE')
        ->assertSee('name="theme-color" content="#142e29"', false)
        ->assertSee('name="employee_number"', false)
        ->assertSee('type="text"', false)
        ->assertSee('autocomplete="username"', false)
        ->assertSee('autocomplete="current-password"', false)
        ->assertSee('Annur Management · Portal Pegawai')
        ->assertDontSee('Navigasi pegawai')
        ->assertDontSee('Sistem Administrasi Sekolah');
});

it('authenticates an eligible employee by string NIP and regenerates the session', function () {
    $context = employeeLoginPortalAccount();
    $welcomeMessage = 'Selamat datang, '.$context['user']->displayName().'!';

    $response = $this->withSession(['login_marker' => 'before'])
        ->post(route('employee.login.store'), [
            'employee_number' => '0012345',
            'password' => 'password',
            'remember' => true,
        ]);

    $response->assertRedirect(route('employee.home'));
    $this->assertAuthenticatedAs($context['user']);
    expect(session('login_marker'))->toBe('before');

    $home = $this->get(route('employee.home'))->assertOk();
    $html = $home->getContent();

    expect(substr_count($html, 'data-flash-toast'))->toBe(1)
        ->and($html)->toContain($welcomeMessage)
        ->toContain('setTimeout(() => show = false, 3000)')
        ->not->toContain('employee-login__notice');

    $this->get(route('employee.home'))
        ->assertOk()
        ->assertDontSee($welcomeMessage);

    $this->get(route('employee.login'))->assertRedirect(route('employee.home'));
});

it('rejects an incorrect password with a generic error and no authenticated session', function () {
    employeeLoginPortalAccount();

    $this->from(route('employee.login'))
        ->post(route('employee.login.store'), [
            'employee_number' => '0012345',
            'password' => 'incorrect-password',
        ])
        ->assertRedirect(route('employee.login'))
        ->assertSessionHasErrors(['employee_number' => trans('auth.failed')])
        ->assertSessionDoesntHaveErrors('password');

    $this->assertGuest();
});

it('rejects admin credentials in the employee portal without replacing an existing admin session', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
        'email' => 'admin.portal@example.test',
        'password' => 'password',
    ]);

    $this->post(route('employee.login.store'), [
        'employee_number' => 'admin.portal@example.test',
        'password' => 'password',
    ])->assertSessionHasErrors(['employee_number' => trans('auth.failed')]);
    $this->assertGuest();

    $this->actingAs($admin)
        ->get(route('employee.login'))
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($admin);

    $this->get(route('employee.home'))->assertForbidden();
    $this->assertAuthenticatedAs($admin);
});

it('rejects every ineligible employee with the same generic authentication error', function (string $case) {
    $attributes = match ($case) {
        'inactive user' => [['is_active' => false], []],
        'inactive employee' => [[], ['is_active' => false]],
        'future TMT' => [[], ['joined_at' => '2027-01-01']],
    };
    employeeLoginPortalAccount($attributes[0], $attributes[1]);

    $this->post(route('employee.login.store'), [
        'employee_number' => '0012345',
        'password' => 'password',
    ])->assertSessionHasErrors(['employee_number' => trans('auth.failed')]);

    $this->assertGuest();
})->with(['inactive user', 'inactive employee', 'future TMT']);

it('redirects guests and expired employee sessions from private PWA pages to the employee portal', function () {
    $this->get(route('employee.home'))->assertRedirect(route('employee.login'));
    $this->get(route('employee.profile.edit'))->assertRedirect(route('employee.login'));
    $this->get(route('employee.payslips.index'))->assertRedirect(route('employee.login'));
});

it('logs an employee out with session invalidation and redirects to the employee portal', function () {
    $context = employeeLoginPortalAccount();
    $logoutMessage = 'Anda berhasil keluar dari portal pegawai.';

    $this->actingAs($context['user'])
        ->withSession(['private_employee_marker' => 'secret'])
        ->post(route('employee.logout'))
        ->assertRedirect(route('employee.login'))
        ->assertSessionMissing('private_employee_marker');

    $this->assertGuest();

    $loginPage = $this->get(route('employee.login'))->assertOk();
    $html = $loginPage->getContent();

    expect(substr_count($html, 'data-flash-toast'))->toBe(1)
        ->and($html)->toContain($logoutMessage)
        ->toContain('employee-toast--success')
        ->toContain('setTimeout(() => show = false, 3000)')
        ->not->toContain('employee-login__notice');

    $this->get(route('employee.login'))
        ->assertOk()
        ->assertDontSee($logoutMessage);
});

it('keeps the existing admin login and landing route unchanged', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
        'email' => 'existing.admin@example.test',
        'password' => 'password',
    ]);

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Sistem Administrasi Sekolah');

    $this->post(route('login'), [
        'email' => 'existing.admin@example.test',
        'password' => 'password',
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($admin);
});

it('rate limits repeated employee portal failures without authenticating', function () {
    employeeLoginPortalAccount();

    foreach (range(1, 5) as $attempt) {
        $this->post(route('employee.login.store'), [
            'employee_number' => '0012345',
            'password' => 'incorrect-password',
        ])->assertSessionHasErrors('employee_number');
    }

    $this->post(route('employee.login.store'), [
        'employee_number' => '0012345',
        'password' => 'incorrect-password',
    ])->assertSessionHasErrors('employee_number');

    $this->assertGuest();
});

it('uses only employee and user records during employee authentication', function () {
    employeeLoginPortalAccount();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->post(route('employee.login.store'), [
        'employee_number' => '0012345',
        'password' => 'password',
    ])->assertRedirect(route('employee.home'));

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $selects = $queries->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'));
    $sql = $selects->pluck('query')->map(fn (string $query): string => strtolower($query));
    $authenticationSelects = $sql->filter(fn (string $query): bool => preg_match('/\bfrom\s+["`]?((employees)|(users))["`]?\b/', $query) === 1);

    expect($authenticationSelects)->toHaveCount(3)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'payroll'))->count())->toBe(0)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'attendance'))->count())->toBe(0)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'bank'))->count())->toBe(0)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'employee_unit'))->count())->toBe(0);
});
