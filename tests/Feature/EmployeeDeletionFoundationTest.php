<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeDeletionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

function deletionActor(string $role, bool $active = true): User
{
    return User::factory()->create(['role' => $role, 'is_active' => $active]);
}

it('authorizes permanent employee deletion only for active privileged roles', function (string $role, bool $active, bool $allowed) {
    $employee = Employee::factory()->create();
    $actor = deletionActor($role, $active);

    expect(Gate::forUser($actor)->allows('forceDelete', $employee))->toBe($allowed);
})->with([
    'active super admin' => [User::ROLE_SUPER_ADMIN, true, true],
    'active admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, true, true],
    'admin' => [User::ROLE_ADMIN, true, false],
    'TU unit' => [User::ROLE_TU_UNIT, true, false],
    'employee' => [User::ROLE_EMPLOYEE, true, false],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false, false],
    'inactive admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false, false],
]);

it('denies guests and enforces authorization inside the impact service', function () {
    $employee = Employee::factory()->create();

    expect(Gate::forUser(null)->allows('forceDelete', $employee))->toBeFalse()
        ->and(fn () => app(EmployeeDeletionService::class)->preview($employee, deletionActor(User::ROLE_ADMIN)))
        ->toThrow(AuthorizationException::class);
});

it('returns a read only classified impact with unknown account ownership and self references', function () {
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'remember_token' => 'existing-remember-token',
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'employee_number' => 'DELETE-IMPACT-001',
        'name' => 'Impact Preview Employee',
        'is_active' => true,
        'joined_at' => '2025-01-01',
    ]);
    $schoolUnit = SchoolUnit::factory()->create();
    $attendanceGroup = AttendanceGroup::factory()->create();
    $workShift = WorkShift::factory()->create();
    EmployeeUnit::factory()->count(2)->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $schoolUnit->id,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $attendanceGroup->id,
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'work_shift_id' => $workShift->id,
    ]);
    $originalException = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-20',
        'voided_at' => '2026-11-21 08:00:00',
        'voided_by' => null,
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
        'exception_type' => ScheduleExceptionType::DayOff,
        'replaces_exception_id' => $originalException->id,
    ]);
    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $attendanceGroup->id,
        'work_date' => '2026-11-22',
        'rule_type' => AttendanceGroupDateRuleType::Holiday,
        'created_by' => $account->id,
    ]);
    DB::table((string) config('session.table', 'sessions'))->insert([
        'id' => 'impact-preview-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'read-only-impact',
        'last_activity' => now()->getTimestamp(),
    ]);
    DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->insert([
        'email' => $account->email,
        'token' => 'hashed-reset-token-placeholder',
        'created_at' => now(),
    ]);
    $actor = deletionActor(User::ROLE_SUPER_ADMIN);
    $tableCountsBefore = [
        'employees' => DB::table('employees')->count(),
        'employee_units' => DB::table('employee_units')->count(),
        'employee_attendance_group_assignments' => DB::table('employee_attendance_group_assignments')->count(),
        'employee_work_schedules' => DB::table('employee_work_schedules')->count(),
        'schedule_exceptions' => DB::table('schedule_exceptions')->count(),
        'school_units' => DB::table('school_units')->count(),
        'attendance_groups' => DB::table('attendance_groups')->count(),
        'work_shifts' => DB::table('work_shifts')->count(),
        'users' => DB::table('users')->count(),
    ];

    $impact = app(EmployeeDeletionService::class)->preview(
        $employee,
        $actor,
    );

    expect($impact['employee'])->toMatchArray([
        'name' => 'Impact Preview Employee',
        'employee_number' => 'DELETE-IMPACT-001',
        'is_active' => true,
    ])->and($impact['owned_data']['unit_assignments']['count'])->toBe(2)
        ->and($impact['owned_data']['attendance_group_assignments']['count'])->toBe(1)
        ->and($impact['owned_data']['work_schedules']['count'])->toBe(1)
        ->and($impact['owned_data']['schedule_exceptions']['count'])->toBe(2)
        ->and($impact['owned_row_count'])->toBe(6)
        ->and($impact['historical_audit_data']['schedule_exception_replacements'])->toMatchArray([
            'on_delete' => 'RESTRICT',
            'count' => 1,
            'external_count' => 0,
        ])->and($impact['account_data'])->toMatchArray([
            'linked' => true,
            'ownership' => 'UNKNOWN',
            'safe_to_delete' => false,
            'session_count' => 1,
            'password_reset_token_count' => 1,
            'has_remember_token' => true,
            'blocking_dependency_count' => 1,
        ])->and(collect($impact['account_data']['blocking_dependencies'])
        ->firstWhere('key', 'attendance_group_date_rules_created')['count'])->toBe(1)
        ->and($impact['shared_data']['school_units'])->toMatchArray([
            'classification' => 'SHARED',
            'referenced_count' => 1,
            'action' => 'PRESERVE',
        ])->and($impact['shared_data']['work_shifts']['referenced_count'])->toBe(1)
        ->and($impact['shared_data']['attendance_groups']['referenced_count'])->toBe(1)
        ->and([
            'employees' => DB::table('employees')->count(),
            'employee_units' => DB::table('employee_units')->count(),
            'employee_attendance_group_assignments' => DB::table('employee_attendance_group_assignments')->count(),
            'employee_work_schedules' => DB::table('employee_work_schedules')->count(),
            'schedule_exceptions' => DB::table('schedule_exceptions')->count(),
            'school_units' => DB::table('school_units')->count(),
            'attendance_groups' => DB::table('attendance_groups')->count(),
            'work_shifts' => DB::table('work_shifts')->count(),
            'users' => DB::table('users')->count(),
        ])->toBe($tableCountsBefore);
});

it('reports no linked account without classifying one as safe to delete', function () {
    $employee = Employee::factory()->create(['user_id' => null]);

    $impact = app(EmployeeDeletionService::class)->preview(
        $employee,
        deletionActor(User::ROLE_ADMIN_KEPEGAWAIAN),
    );

    expect($impact['account_data'])->toMatchArray([
        'linked' => false,
        'ownership' => null,
        'safe_to_delete' => false,
        'blocking_dependency_count' => 0,
    ]);
});
