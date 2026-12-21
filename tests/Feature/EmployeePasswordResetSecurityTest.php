<?php

use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccountService;
use Illuminate\Contracts\Auth\Guard as AuthGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['session.driver' => 'database']);
});

function batchThreeResetAuthState(): void
{
    app()->forgetInstance('auth.driver');
    app()->forgetInstance(AuthGuard::class);
    app('auth')->forgetGuards();
}

/** @return array{user: User, employee: Employee} */
function batchThreeEmployee(string $employeeNumber = 'B3-EMP-001'): array
{
    $user = User::factory()->create([
        'password' => 'old-password',
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'must_change_password' => true,
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
        'employee_number' => $employeeNumber,
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);

    return compact('user', 'employee');
}

function insertBatchThreeSession(string $id, User $user): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Batch 3 test',
        'payload' => base64_encode(serialize([])),
        'last_activity' => now()->timestamp,
    ]);
}

function insertBatchThreeAuthenticatedSession(string $id, User $user): string
{
    $guard = Auth::guard('web');
    $payload = base64_encode(json_encode([
        '_token' => 'batch-three-token',
        $guard->getName() => $user->id,
        'password_hash_web' => $guard->hashPasswordForCookie($user->password),
    ], JSON_THROW_ON_ERROR));

    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Batch 3 test',
        'payload' => $payload,
        'last_activity' => now()->timestamp,
    ]);

    return $payload;
}

function restoreBatchThreeSession(string $id, string $payload, int $userId): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Batch 3 stale in-flight write',
        'payload' => $payload,
        'last_activity' => now()->timestamp,
    ]);
}

it('resets only the target employee credentials and all target database sessions', function () {
    ['user' => $target, 'employee' => $employee] = batchThreeEmployee();
    ['user' => $other] = batchThreeEmployee('B3-EMP-002');
    $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    $oldRememberToken = Str::random(60);
    $target->setRememberToken($oldRememberToken);
    $target->save();

    insertBatchThreeSession('target-device-a', $target);
    insertBatchThreeSession('target-device-b', $target);
    insertBatchThreeSession('admin-device', $admin);
    insertBatchThreeSession('other-employee-device', $other);

    $originalIdentity = $target->only(['email', 'role']);
    $originalEmployee = $employee->only(['employee_number', 'user_id']);

    $reset = app(EmployeeAccountService::class)->resetPassword($employee->id);

    expect(Hash::check('password', $reset->password))->toBeTrue()
        ->and($reset->password)->not->toBe('password')
        ->and($reset->must_change_password)->toBeFalse()
        ->and($reset->getRememberToken())->not->toBe($oldRememberToken)
        ->and($reset->only(['email', 'role']))->toBe($originalIdentity)
        ->and($employee->refresh()->only(['employee_number', 'user_id']))->toBe($originalEmployee)
        ->and(DB::table('sessions')->where('user_id', $target->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'admin-device')->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'other-employee-device')->exists())->toBeTrue();
});

it('fails closed when targeted database session revocation is unsupported', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();
    $originalPassword = $user->password;
    config(['session.driver' => 'array']);

    expect(fn () => app(EmployeeAccountService::class)->resetPassword($employee->id))
        ->toThrow(RuntimeException::class);

    expect($user->refresh()->password)->toBe($originalPassword)
        ->and($user->must_change_password)->toBeTrue();
});

it('denies independent employee browser sessions while preserving admin and peer sessions', function () {
    ['user' => $target, 'employee' => $employee] = batchThreeEmployee();
    ['user' => $other] = batchThreeEmployee('B3-EMP-002');
    $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => true]);
    $cookieName = config('session.cookie');
    $sessionA = str_repeat('a', 40);
    $sessionB = str_repeat('b', 40);
    $adminSession = str_repeat('c', 40);
    $otherSession = str_repeat('d', 40);

    $stalePayloadA = insertBatchThreeAuthenticatedSession($sessionA, $target);
    $stalePayloadB = insertBatchThreeAuthenticatedSession($sessionB, $target);
    insertBatchThreeAuthenticatedSession($adminSession, $admin);
    insertBatchThreeAuthenticatedSession($otherSession, $other);

    foreach ([$sessionA, $sessionB] as $sessionId) {
        batchThreeResetAuthState();
        $this->withCookie($cookieName, $sessionId)
            ->get(route('employee.home'))
            ->assertOk();
    }

    batchThreeResetAuthState();
    $this->withCookie($cookieName, $adminSession)
        ->get(route('employees.index'))
        ->assertOk();

    batchThreeResetAuthState();
    $this->withCookie($cookieName, $otherSession)
        ->get(route('employee.home'))
        ->assertOk();

    app(EmployeeAccountService::class)->resetPassword($employee->id);

    restoreBatchThreeSession($sessionA, $stalePayloadA, $target->id);
    restoreBatchThreeSession($sessionB, $stalePayloadB, $target->id);

    foreach ([$sessionA, $sessionB] as $sessionId) {
        batchThreeResetAuthState();
        $this->withCookie($cookieName, $sessionId)
            ->get(route('employee.home'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    batchThreeResetAuthState();
    $this->withCookie($cookieName, $adminSession)
        ->get(route('employees.index'))
        ->assertOk();

    batchThreeResetAuthState();
    $this->withCookie($cookieName, $otherSession)
        ->get(route('employee.home'))
        ->assertOk();
});

it('rejects resurrected sessions with an old credential fingerprint after reset', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();
    $guard = Auth::guard('web');
    $oldFingerprint = $guard->hashPasswordForCookie($user->password);
    $authSessionKey = $guard->getName();

    app(EmployeeAccountService::class)->resetPassword($employee->id);
    batchThreeResetAuthState();

    $this->withSession([
        $authSessionKey => $user->id,
        'password_hash_web' => $oldFingerprint,
    ])->get(route('employee.home'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('rejects authenticated legacy sessions that have no credential fingerprint', function () {
    ['user' => $user] = batchThreeEmployee();
    $authSessionKey = Auth::guard('web')->getName();
    batchThreeResetAuthState();

    $this->withSession([$authSessionKey => $user->id])
        ->get(route('employee.home'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('allows fresh NIP login with a seeded fingerprint after reset and rejects the old password', function () {
    ['employee' => $employee] = batchThreeEmployee();
    app(EmployeeAccountService::class)->resetPassword($employee->id);

    $this->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => 'old-password',
    ])->assertSessionHasErrors(['email']);

    $this->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => 'password',
    ])->assertRedirect(route('employee.home', absolute: false));

    expect(session()->has('password_hash_web'))->toBeTrue();
    $this->get(route('employee.home'))->assertOk();
});

it('invalidates the old remember cookie without affecting fresh login', function () {
    ['employee' => $employee] = batchThreeEmployee();
    $guard = Auth::guard('web');
    $recallerName = $guard->getRecallerName();
    $login = $this->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => 'old-password',
        'remember' => true,
    ])->assertRedirect(route('employee.home', absolute: false));
    $oldRecaller = $login->getCookie($recallerName)?->getValue();

    expect($oldRecaller)->not->toBeNull();

    app(EmployeeAccountService::class)->resetPassword($employee->id);
    session()->flush();
    batchThreeResetAuthState();

    $this->withCookie($recallerName, $oldRecaller)
        ->get(route('employee.home'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('rejects a stale Livewire snapshot after an administrator reset', function () {
    ['employee' => $employee] = batchThreeEmployee();
    $this->post(route('login'), [
        'email' => $employee->employee_number,
        'password' => 'old-password',
    ]);
    $page = $this->get(route('employee.home'))->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    $snapshot = html_entity_decode($matches[1] ?? '', ENT_QUOTES);

    expect($snapshot)->not->toBeEmpty();

    app(EmployeeAccountService::class)->resetPassword($employee->id);
    batchThreeResetAuthState();

    $this->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertUnauthorized();
});

it('rejects a stale state changing request with a valid CSRF token after reset', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();
    $sessionId = str_repeat('e', 40);
    $stalePayload = insertBatchThreeAuthenticatedSession($sessionId, $user);

    app(EmployeeAccountService::class)->resetPassword($employee->id);
    restoreBatchThreeSession($sessionId, $stalePayload, $user->id);

    batchThreeResetAuthState();
    $this->withCookie(config('session.cookie'), $sessionId)
        ->post(route('employee.logout'), ['_token' => 'batch-three-token'])
        ->assertRedirect(route('login'));

    $this->assertGuest();

    $persistedPayload = base64_decode((string) DB::table('sessions')->where('id', $sessionId)->value('payload'));
    expect($persistedPayload)->not->toContain(Auth::guard('web')->getName());
});

it('validates profile current password against the latest locked hash', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();
    app(EmployeeAccountService::class)->resetPassword($employee->id);

    $this->actingAs($user->refresh())->put(route('password.update'), [
        'current_password' => 'old-password',
        'password' => 'profile-password',
        'password_confirmation' => 'profile-password',
    ])->assertSessionHasErrorsIn('updatePassword', ['current_password']);

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(Hash::check('profile-password', $user->password))->toBeFalse();
});

it('keeps the administrator reset as the final value when a profile update committed first', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();

    $this->actingAs($user)->put(route('password.update'), [
        'current_password' => 'old-password',
        'password' => 'profile-password',
        'password_confirmation' => 'profile-password',
    ])->assertRedirect();

    expect(Hash::check('profile-password', $user->refresh()->password))->toBeTrue();

    app(EmployeeAccountService::class)->resetPassword($employee->id);

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(Hash::check('profile-password', $user->password))->toBeFalse()
        ->and($user->must_change_password)->toBeFalse();
});

it('rotates credentials again safely when reset is submitted twice', function () {
    ['user' => $user, 'employee' => $employee] = batchThreeEmployee();

    $first = app(EmployeeAccountService::class)->resetPassword($employee->id);
    $firstHash = $first->password;
    $firstToken = $first->getRememberToken();
    $second = app(EmployeeAccountService::class)->resetPassword($employee->id);

    expect(Hash::check('password', $second->password))->toBeTrue()
        ->and($second->password)->not->toBe($firstHash)
        ->and($second->getRememberToken())->not->toBe($firstToken)
        ->and($employee->refresh()->user_id)->toBe($user->id)
        ->and($second->role)->toBe(User::ROLE_EMPLOYEE);
});
