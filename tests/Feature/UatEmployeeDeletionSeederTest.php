<?php

use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use Database\Seeders\UatEmployeeDeletionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Date::setTestNow('2026-11-27 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function isolatedUatSeeder(): UatEmployeeDeletionSeeder
{
    return new class extends UatEmployeeDeletionSeeder
    {
        protected function assertSafeEnvironment(): void {}

        protected function fixturePassword(): string
        {
            return 'isolated-uat-test-password';
        }
    };
}

it('rejects execution outside the UAT environment', function () {
    expect(fn () => app(UatEmployeeDeletionSeeder::class)->run())
        ->toThrow(RuntimeException::class, 'APP_ENV harus uat')
        ->and(User::query()->count())->toBe(0)
        ->and(Employee::query()->count())->toBe(0);
});

it('rejects an incorrect configured database target before opening it', function () {
    $seeder = new class extends UatEmployeeDeletionSeeder
    {
        protected function isUatEnvironment(): bool
        {
            return true;
        }
    };

    expect(fn () => $seeder->run())
        ->toThrow(RuntimeException::class, 'DB_CONNECTION harus mysql')
        ->and(User::query()->count())->toBe(0)
        ->and(Employee::query()->count())->toBe(0);
});

it('creates a complete idempotent fixture without duplicate accounts', function () {
    $seeder = isolatedUatSeeder();
    $seeder->run();
    $firstSummary = $seeder->summary();
    $seeder->run();

    expect($seeder->summary())->toBe($firstSummary)
        ->and($firstSummary)->toMatchArray([
            'users' => 4,
            'employees' => 6,
            'school_units' => 6,
            'attendance_groups' => 6,
            'work_shifts' => 4,
            'unit_assignments' => 2,
            'attendance_group_assignments' => 1,
            'work_schedules' => 7,
            'schedule_exceptions' => 2,
        ])
        ->and(User::query()->whereIn('email', UatEmployeeDeletionSeeder::USER_EMAILS)->count())->toBe(4)
        ->and(Employee::query()->whereIn('employee_number', UatEmployeeDeletionSeeder::EMPLOYEE_NUMBERS)->count())->toBe(6);
});

it('preserves unrelated shared masters and refuses to restore a deleted fixture employee', function () {
    $customUnit = SchoolUnit::factory()->create([
        'code' => 'CUSTOM-UAT',
        'name' => 'Custom UAT Unit',
        'is_active' => false,
    ]);
    $customBefore = $customUnit->getRawOriginal();
    $seeder = isolatedUatSeeder();
    $seeder->run();
    $deletedEmployee = Employee::query()->where('employee_number', 'UAT-NO-ACCOUNT-001')->sole();
    $deletedEmployee->delete();

    expect(fn () => $seeder->run())
        ->toThrow(RuntimeException::class, 'tidak ditemukan')
        ->and(Employee::query()->where('employee_number', 'UAT-NO-ACCOUNT-001')->exists())->toBeFalse()
        ->and($customUnit->fresh()->getRawOriginal())->toEqual($customBefore);
});

it('creates valid roles linkage and owned dependency history without external side effects', function () {
    Mail::fake();
    Notification::fake();
    Queue::fake();
    Http::fake();

    $seeder = isolatedUatSeeder();
    $seeder->run();
    $users = User::query()->whereIn('email', UatEmployeeDeletionSeeder::USER_EMAILS)->get()->keyBy('email');
    $history = Employee::query()->where('employee_number', 'UAT-HISTORY-001')->sole();
    $pwa = Employee::query()->where('employee_number', 'UAT-PWA-001')->with('user')->sole();
    $replacement = ScheduleException::query()
        ->where('employee_id', $history->id)
        ->whereNotNull('replaces_exception_id')
        ->with('replacedException')
        ->sole();

    expect($users['uat.super-admin@example.test']->role)->toBe(User::ROLE_SUPER_ADMIN)
        ->and($users['uat.admin-kepegawaian@example.test']->role)->toBe(User::ROLE_ADMIN_KEPEGAWAIAN)
        ->and($users['uat.unauthorized-admin@example.test']->role)->toBe(User::ROLE_ADMIN)
        ->and($pwa->user?->role)->toBe(User::ROLE_EMPLOYEE)
        ->and($pwa->user?->is_active)->toBeTrue()
        ->and($pwa->is_active)->toBeTrue()
        ->and(EmployeeUnit::query()->where('employee_id', $history->id)->count())->toBe(2)
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $history->id)->count())->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $history->id)->count())->toBe(7)
        ->and(ScheduleException::query()->where('employee_id', $history->id)->count())->toBe(2)
        ->and($replacement->replacedException?->employee_id)->toBe($history->id);

    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
