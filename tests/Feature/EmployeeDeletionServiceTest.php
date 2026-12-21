<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeBulkUpdatePreviewService;
use App\Services\EmployeeBulkUpdateSpreadsheet;
use App\Services\EmployeeDeletionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config([
        'session.driver' => 'database',
        'session.connection' => null,
        'session.table' => 'sessions',
    ]);
});

function d2Actor(string $role = User::ROLE_SUPER_ADMIN, bool $active = true): User
{
    return User::factory()->create(['role' => $role, 'is_active' => $active]);
}

function d2InsertSession(string $sessionId, User $user): void
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => $sessionId,
        'last_activity' => now()->getTimestamp(),
    ]);
}

/** @return array<string, mixed> */
function d2BulkUpdateRow(Employee $employee): array
{
    $spreadsheet = app(EmployeeBulkUpdateSpreadsheet::class);
    $fresh = $spreadsheet->employeesForIds([$employee->id])->get($employee->id);
    $references = $spreadsheet->referenceSnapshot($fresh);

    return [
        'row_number' => 2,
        'id_sistem' => (string) $fresh->id,
        'integrity_token' => $spreadsheet->integrityToken($fresh, $references),
        'employee_number' => $fresh->employee_number,
        'name' => 'Nama dari File Lama',
        'employment_type' => $fresh->employment_type->value,
        'position' => $fresh->position ?? '',
        'joined_at' => $fresh->joined_at->toDateString(),
        'ended_at' => $fresh->ended_at?->toDateString() ?? '',
        'is_active_label' => $fresh->is_active ? 'Aktif' : 'Nonaktif',
        'primary_unit' => $references['primary_unit'],
        'additional_units' => $references['additional_units'],
        'attendance_group' => $references['attendance_group'],
        'cell_errors' => [],
    ];
}

it('enforces force delete authorization for every actor at the service boundary', function (string $role, bool $active) {
    $employee = Employee::factory()->create();
    $actor = d2Actor($role, $active);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, $actor, $employee->employee_number))
        ->toThrow(AuthorizationException::class)
        ->and(Employee::query()->whereKey($employee->id)->exists())->toBeTrue();
})->with([
    'admin' => [User::ROLE_ADMIN, true],
    'TU unit' => [User::ROLE_TU_UNIT, true],
    'employee' => [User::ROLE_EMPLOYEE, true],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false],
    'inactive admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
]);

it('denies guests and rechecks a stale actor inside the transaction', function () {
    $employee = Employee::factory()->create();
    $actor = d2Actor();

    expect(Gate::forUser(null)->allows('forceDelete', $employee))->toBeFalse();

    User::query()->whereKey($actor->id)->update(['role' => User::ROLE_ADMIN]);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, $actor, $employee->employee_number))
        ->toThrow(AuthorizationException::class)
        ->and(Employee::query()->whereKey($employee->id)->exists())->toBeTrue();
});

it('rechecks an actor who becomes inactive before the service obtains its lock', function () {
    $employee = Employee::factory()->create();
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    $actor = d2Actor();

    User::query()->whereKey($actor->id)->update(['is_active' => false]);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, $actor, $employee->employee_number))
        ->toThrow(AuthorizationException::class)
        ->and($employee->fresh())->not->toBeNull()
        ->and($assignment->fresh())->not->toBeNull();
});

it('permanently deletes an employee without history for authorized roles', function (string $role) {
    $employee = Employee::factory()->create(['employee_number' => 'DELETE-'.$role]);

    $result = app(EmployeeDeletionService::class)->delete($employee, d2Actor($role), $employee->employee_number);

    expect($result)->toMatchArray([
        'status' => 'deleted',
        'employee_id' => $employee->id,
        'deleted' => [
            'employee' => 1,
            'unit_assignments' => 0,
            'attendance_group_assignments' => 0,
            'work_schedules' => 0,
            'schedule_exceptions' => 0,
            'payroll_components' => 0,
            'bank_accounts' => 0,
        ],
        'shared_data_preserved' => true,
    ])->and(Employee::query()->whereKey($employee->id)->exists())->toBeFalse();
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('detects and removes payroll configuration and bank account owned by the employee', function () {
    $employee = Employee::factory()->create(['employee_number' => 'DELETE-PAYROLL-OWNED']);
    $configuration = EmployeePayrollComponent::factory()->create(['employee_id' => $employee->id]);
    $bankAccount = EmployeeBankAccount::factory()->create(['employee_id' => $employee->id]);
    $service = app(EmployeeDeletionService::class);

    $impact = $service->preview($employee, d2Actor());

    expect($impact['owned_data']['payroll_components']['count'])->toBe(1)
        ->and($impact['owned_data']['bank_accounts']['count'])->toBe(1)
        ->and($impact['owned_row_count'])->toBe(2);

    $result = $service->delete($employee, d2Actor(), $employee->employee_number);

    expect($result['deleted']['payroll_components'])->toBe(1)
        ->and($result['deleted']['bank_accounts'])->toBe(1)
        ->and(EmployeePayrollComponent::query()->whereKey($configuration->id)->exists())->toBeFalse()
        ->and(EmployeeBankAccount::query()->whereKey($bankAccount->id)->exists())->toBeFalse()
        ->and($configuration->payrollComponent->fresh())->not->toBeNull();
});

it('requires an expected NIP for every direct service deletion call', function () {
    $employee = Employee::factory()->create(['employee_number' => 'REQUIRED-CONFIRMATION']);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor()))
        ->toThrow(ArgumentCountError::class)
        ->and($employee->fresh())->not->toBeNull();
});

it('rejects a stale or forged expected NIP before any account or owned data mutation', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'atomic-confirmation-token',
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'employee_number' => '00012345',
        'joined_at' => '2025-01-01',
    ]);
    $unit = SchoolUnit::factory()->create();
    $group = AttendanceGroup::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = ScheduleTemplate::factory()->create(['school_unit_id' => $unit->id]);
    $unitAssignment = EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
    ]);
    $groupAssignment = EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
    ]);
    $workSchedule = EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'work_shift_id' => $shift->id,
    ]);
    $exception = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'work_date' => '2026-11-20',
    ]);
    DB::table((string) config('session.table', 'sessions'))->insert([
        'id' => 'atomic-confirmation-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'atomic-confirmation-session',
        'last_activity' => now()->getTimestamp(),
    ]);
    $accountBefore = $account->refresh()->getRawOriginal();
    $sharedBefore = [
        'unit' => $unit->fresh()->getRawOriginal(),
        'group' => $group->fresh()->getRawOriginal(),
        'shift' => $shift->fresh()->getRawOriginal(),
        'template' => $template->fresh()->getRawOriginal(),
    ];

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), '00012346'))
        ->toThrow(ValidationException::class, 'Data NIP pegawai telah berubah')
        ->and($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->employee_number)->toBe('00012345')
        ->and($account->fresh()->getRawOriginal())->toEqual($accountBefore)
        ->and($unitAssignment->fresh())->not->toBeNull()
        ->and($groupAssignment->fresh())->not->toBeNull()
        ->and($workSchedule->fresh())->not->toBeNull()
        ->and($exception->fresh())->not->toBeNull()
        ->and($unit->fresh()->getRawOriginal())->toEqual($sharedBefore['unit'])
        ->and($group->fresh()->getRawOriginal())->toEqual($sharedBefore['group'])
        ->and($shift->fresh()->getRawOriginal())->toEqual($sharedBefore['shift'])
        ->and($template->fresh()->getRawOriginal())->toEqual($sharedBefore['template'])
        ->and(DB::table((string) config('session.table', 'sessions'))->where('id', 'atomic-confirmation-session')->exists())->toBeTrue();
});

it('deletes owned history child first while preserving every shared master and other employee', function () {
    $employee = Employee::factory()->create([
        'employee_number' => 'DELETE-WITH-HISTORY',
        'joined_at' => '2025-01-01',
    ]);
    $otherEmployee = Employee::factory()->create([
        'employee_number' => 'EMPLOYEE-MUST-STAY',
        'joined_at' => '2025-01-01',
    ]);
    $schoolUnit = SchoolUnit::factory()->create();
    $attendanceGroup = AttendanceGroup::factory()->create();
    $workShift = WorkShift::factory()->create(['school_unit_id' => null]);
    $scheduleTemplate = ScheduleTemplate::factory()->create(['school_unit_id' => $schoolUnit->id]);
    $groupSchedule = AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $attendanceGroup->id,
        'work_shift_id' => $workShift->id,
    ]);
    $dateRule = AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $attendanceGroup->id,
        'work_date' => '2026-11-24',
        'rule_type' => AttendanceGroupDateRuleType::Holiday,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $schoolUnit->id,
        'is_primary' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $attendanceGroup->id,
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $schoolUnit->id,
        'work_shift_id' => $workShift->id,
    ]);
    $parentException = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-20',
        'voided_at' => '2026-11-21 08:00:00',
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::DayOff,
        'replaces_exception_id' => $parentException->id,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $otherEmployee->id,
        'school_unit_id' => $schoolUnit->id,
    ]);
    $sharedBefore = [
        'school_unit' => $schoolUnit->fresh()->attributesToArray(),
        'attendance_group' => $attendanceGroup->fresh()->attributesToArray(),
        'work_shift' => $workShift->fresh()->attributesToArray(),
        'schedule_template' => $scheduleTemplate->fresh()->attributesToArray(),
        'group_schedule' => $groupSchedule->fresh()->attributesToArray(),
        'date_rule' => $dateRule->fresh()->attributesToArray(),
        'other_employee' => $otherEmployee->fresh()->attributesToArray(),
    ];

    $result = app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number);

    expect($result['deleted'])->toBe([
        'employee' => 1,
        'unit_assignments' => 1,
        'attendance_group_assignments' => 1,
        'work_schedules' => 1,
        'schedule_exceptions' => 2,
        'payroll_components' => 0,
        'bank_accounts' => 0,
    ])->and(EmployeeUnit::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and($schoolUnit->fresh()->attributesToArray())->toBe($sharedBefore['school_unit'])
        ->and($attendanceGroup->fresh()->attributesToArray())->toBe($sharedBefore['attendance_group'])
        ->and($workShift->fresh()->attributesToArray())->toBe($sharedBefore['work_shift'])
        ->and($scheduleTemplate->fresh()->attributesToArray())->toBe($sharedBefore['schedule_template'])
        ->and($groupSchedule->fresh()->attributesToArray())->toBe($sharedBefore['group_schedule'])
        ->and($dateRule->fresh()->attributesToArray())->toBe($sharedBefore['date_rule'])
        ->and($otherEmployee->fresh()->attributesToArray())->toBe($sharedBefore['other_employee'])
        ->and(EmployeeUnit::query()->where('employee_id', $otherEmployee->id)->count())->toBe(1);
});

it('aborts when another employee exception references target history', function () {
    $target = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $other = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $targetException = ScheduleException::factory()->create([
        'employee_id' => $target->id,
        'work_date' => '2026-11-20',
        'voided_at' => '2026-11-21 08:00:00',
    ]);
    $externalReference = ScheduleException::factory()->create([
        'employee_id' => $other->id,
        'work_date' => '2026-11-21',
        'replaces_exception_id' => $targetException->id,
    ]);

    expect(fn () => app(EmployeeDeletionService::class)->delete($target, d2Actor(), $target->employee_number))
        ->toThrow(ValidationException::class, 'schedule exception pegawai lain')
        ->and($target->fresh())->not->toBeNull()
        ->and($targetException->fresh())->not->toBeNull()
        ->and($externalReference->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull();
});

it('keeps an unknown linked user but disables login unlinks and revokes credentials', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'email' => 'unknown-linked-account@accounts.invalid',
        'password' => 'existing-password',
        'remember_token' => 'existing-remember-token',
        'is_active' => true,
    ]);
    $otherAccount = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $passwordBefore = $account->password;
    $accountDependency = AttendanceGroupDateRule::factory()->create([
        'created_by' => $account->id,
        'work_date' => '2026-11-25',
    ]);
    DB::table((string) config('session.table', 'sessions'))->insert([
        'id' => 'd2-account-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'd2-session',
        'last_activity' => now()->getTimestamp(),
    ]);
    d2InsertSession('d2-other-account-session', $otherAccount);
    DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->insert([
        'email' => $account->email,
        'token' => 'reset-token-placeholder',
        'created_at' => now(),
    ]);

    $result = app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number);
    $account->refresh();

    expect($result['account'])->toMatchArray([
        'linked' => true,
        'ownership' => 'UNKNOWN',
        'user_deleted' => false,
        'action' => 'DEACTIVATED_AND_UNLINKED',
        'sessions_revoked' => 1,
        'password_reset_tokens_revoked' => 1,
    ])->and(User::query()->whereKey($account->id)->exists())->toBeTrue()
        ->and($account->is_active)->toBeFalse()
        ->and($account->role)->toBe(User::ROLE_EMPLOYEE)
        ->and($account->email)->toBe('unknown-linked-account@accounts.invalid')
        ->and($account->password)->toBe($passwordBefore)
        ->and($account->remember_token)->not->toBe('existing-remember-token')
        ->and($accountDependency->fresh()->created_by)->toBe($account->id)
        ->and(DB::table((string) config('session.table', 'sessions'))->where('user_id', $account->id)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'd2-other-account-session')->exists())->toBeTrue()
        ->and(DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $account->email)->exists())->toBeFalse();
});

it('blocks linked employee deletion for unsupported session drivers without mutation', function (string $driver) {
    config(['session.driver' => $driver]);
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'unsupported-driver-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    d2InsertSession('unsupported-driver-session', $account);
    $accountBefore = $account->refresh()->getRawOriginal();

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(ValidationException::class, 'session akun tidak dapat dicabut secara atomic')
        ->and($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->user_id)->toBe($account->id)
        ->and($account->fresh()->getRawOriginal())->toEqual($accountBefore)
        ->and($assignment->fresh())->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'unsupported-driver-session')->exists())->toBeTrue();
})->with(['file', 'redis', 'array']);

it('allows deletion with an unsupported session driver when no account is linked', function () {
    config(['session.driver' => 'array']);
    $employee = Employee::factory()->create([
        'user_id' => null,
        'employee_number' => 'NO-LINKED-SESSION',
    ]);

    $result = app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number);

    expect($result)->toMatchArray([
        'status' => 'deleted',
        'account' => [
            'linked' => false,
            'ownership' => null,
            'user_deleted' => false,
            'action' => 'NONE',
            'sessions_revoked' => 0,
            'password_reset_tokens_revoked' => 0,
        ],
    ])->and($employee->fresh())->toBeNull();
});

it('blocks a different database session connection before any deletion mutation', function () {
    config([
        'session.driver' => 'database',
        'session.connection' => 'isolated-session-connection',
    ]);
    $account = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    d2InsertSession('different-connection-session', $account);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(ValidationException::class, 'session akun tidak dapat dicabut secara atomic')
        ->and($employee->fresh())->not->toBeNull()
        ->and($account->refresh()->is_active)->toBeTrue()
        ->and($assignment->fresh())->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'different-connection-session')->exists())->toBeTrue();
});

it('blocks an invalid configured session table without deleting from another table', function () {
    config([
        'session.driver' => 'database',
        'session.table' => 'password_reset_tokens',
    ]);
    $account = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    d2InsertSession('wrong-table-session', $account);

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(ValidationException::class, 'session akun tidak dapat dicabut secara atomic')
        ->and($employee->fresh())->not->toBeNull()
        ->and($account->refresh()->is_active)->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'wrong-table-session')->exists())->toBeTrue();
});

it('blocks deletion when a linked account loses its employee role before account locking', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'role-transition-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    d2InsertSession('role-transition-session', $account);
    $accountBefore = $account->refresh()->getRawOriginal();

    User::query()->whereKey($account->id)->update(['role' => User::ROLE_ADMIN]);
    $accountAfterTransition = $account->fresh()->getRawOriginal();

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(ValidationException::class, 'tidak dapat dibuktikan')
        ->and($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->user_id)->toBe($account->id)
        ->and($account->fresh()->getRawOriginal())->toEqual($accountAfterTransition)
        ->and($accountBefore['role'])->toBe(User::ROLE_EMPLOYEE)
        ->and($assignment->fresh())->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'role-transition-session')->exists())->toBeTrue();
});

it('detects a dependency count mismatch and rolls back account session and owned history', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'count-mismatch-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    d2InsertSession('count-mismatch-session', $account);
    $accountBefore = $account->refresh()->getRawOriginal();
    $eventName = 'eloquent.saved: '.User::class;
    Event::listen($eventName, function (User $savedUser) use ($account, $assignment): void {
        if ($savedUser->is($account)) {
            DB::table('employee_units')->where('id', $assignment->id)->delete();
        }
    });

    try {
        expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
            ->toThrow(RuntimeException::class, 'Jumlah unit_assignments yang dihapus tidak sesuai impact terbaru.');
    } finally {
        Event::forget($eventName);
    }

    expect($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->user_id)->toBe($account->id)
        ->and($assignment->fresh())->not->toBeNull()
        ->and($account->fresh()->getRawOriginal())->toEqual($accountBefore)
        ->and(DB::table('sessions')->where('id', 'count-mismatch-session')->exists())->toBeTrue();
});

it('rolls back when targeted session revocation fails during the transaction', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'revocation-failure-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    d2InsertSession('revocation-failure-session', $account);
    $accountBefore = $account->refresh()->getRawOriginal();
    $failingAccountService = new class extends EmployeeAccountService
    {
        public function revokeSessions(User $user): int
        {
            DB::table('sessions')->where('user_id', $user->id)->delete();

            throw new RuntimeException('Simulasi kegagalan pencabutan session.');
        }
    };
    $service = new EmployeeDeletionService($failingAccountService);

    expect(fn () => $service->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(RuntimeException::class, 'Simulasi kegagalan pencabutan session.')
        ->and($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->user_id)->toBe($account->id)
        ->and($account->fresh()->getRawOriginal())->toEqual($accountBefore)
        ->and($assignment->fresh())->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'revocation-failure-session')->exists())->toBeTrue();
});

it('logs out the retained inactive employee account safely on its next PWA request', function () {
    $account = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'employee_number' => 'PWA-AUTO-LOGOUT',
        'joined_at' => '2025-01-01',
    ]);

    app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number);

    $this->withSession([
        'd4-session-marker' => true,
        '_token' => 'd4-old-csrf-token',
    ])->actingAs($account->refresh())
        ->get(route('employee.home'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email']);
    $this->assertGuest();
    expect(session()->has('d4-session-marker'))->toBeFalse()
        ->and(session()->token())->not->toBe('d4-old-csrf-token');
    $this->get(route('login'))->assertOk();
});

it('rejects login with the old NIP after permanent employee deletion', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'password' => 'password',
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'employee_number' => 'DELETED-OLD-NIP',
        'joined_at' => '2025-01-01',
    ]);

    app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number);

    $this->post(route('login'), [
        'email' => 'DELETED-OLD-NIP',
        'password' => 'password',
    ])->assertSessionHasErrors(['email']);

    $this->assertGuest();
    expect($account->refresh()->is_active)->toBeFalse()
        ->and($account->employee)->toBeNull();
});

it('aborts without mutation when the linked account is not an employee account', function () {
    $unsafeAccount = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
        'remember_token' => 'unsafe-account-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $unsafeAccount->id]);
    $accountBefore = $unsafeAccount->refresh()->getRawOriginal();

    expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
        ->toThrow(ValidationException::class, 'tidak dapat dibuktikan')
        ->and($employee->fresh())->not->toBeNull()
        ->and($unsafeAccount->fresh()->getRawOriginal())->toEqual($accountBefore);
});

it('rolls back account security mutations when deletion fails', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'rollback-remember-token',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    DB::table((string) config('session.table', 'sessions'))->insert([
        'id' => 'rollback-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'rollback-session',
        'last_activity' => now()->getTimestamp(),
    ]);
    $eventName = 'eloquent.deleting: '.Employee::class;
    Event::listen($eventName, function (): void {
        throw new RuntimeException('Simulasi kegagalan final employee deletion.');
    });

    try {
        expect(fn () => app(EmployeeDeletionService::class)->delete($employee, d2Actor(), $employee->employee_number))
            ->toThrow(RuntimeException::class, 'Simulasi kegagalan final employee deletion.');
    } finally {
        Event::forget($eventName);
    }

    expect($employee->fresh())->not->toBeNull()
        ->and(EmployeeUnit::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and($account->refresh()->is_active)->toBeTrue()
        ->and($account->remember_token)->toBe('rollback-remember-token')
        ->and(DB::table((string) config('session.table', 'sessions'))->where('user_id', $account->id)->exists())->toBeTrue();
});

it('blocks an old bulk update system ID and handles a double delete safely', function () {
    $employee = Employee::factory()->create(['employee_number' => 'REUSABLE-NIP']);
    $oldId = $employee->id;
    $oldBulkRow = d2BulkUpdateRow($employee);
    $actor = d2Actor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $service = app(EmployeeDeletionService::class);

    $firstResult = $service->delete($employee, $actor, $employee->employee_number);
    $secondResult = $service->delete($employee, $actor, $employee->employee_number);
    $preview = app(EmployeeBulkUpdatePreviewService::class)->preview([$oldBulkRow], $actor);
    $replacement = Employee::factory()->create(['employee_number' => 'REUSABLE-NIP']);

    expect($firstResult['status'])->toBe('deleted')
        ->and($secondResult)->toMatchArray([
            'status' => 'already_deleted',
            'employee_id' => $oldId,
        ])->and($preview['summary'])->toMatchArray(['ready' => 0, 'blocked' => 1])
        ->and($preview['rows'][0]['errors'])->toContain("ID Sistem {$oldId} tidak ditemukan.")
        ->and($replacement->id)->not->toBe($oldId);
});
