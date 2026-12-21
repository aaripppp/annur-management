<?php

use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeUnit;
use App\Models\User;
use App\Services\EmployeeDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function gps2bDeletionActor(): User
{
    return User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'is_active' => true,
    ]);
}

it('reports attendance history as a permanent deletion blocker in preview', function () {
    $employee = Employee::factory()->create();
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-30',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-11-30'),
        'scheduled_start_at' => '2026-11-30 07:00:00',
        'scheduled_end_at' => '2026-11-30 15:00:00',
    ]);
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
    ]);

    $impact = app(EmployeeDeletionService::class)->preview($employee, gps2bDeletionActor());

    expect($impact['attendance_history'])->toBe([
        'count' => 2,
        'blocks_deletion' => true,
        'message' => EmployeeDeletionService::ATTENDANCE_HISTORY_DELETION_MESSAGE,
    ]);
});

it('blocks hard delete with attendance history before any account or owned-data mutation', function () {
    config([
        'session.driver' => 'database',
        'session.connection' => null,
        'session.table' => 'sessions',
    ]);
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'must-remain',
    ]);
    $employee = Employee::factory()->create(['user_id' => $account->id]);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    $attendance = EmployeeAttendance::factory()->create(['employee_id' => $employee->id]);
    DB::table('sessions')->insert([
        'id' => 'attendance-history-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'payload',
        'last_activity' => now()->timestamp,
    ]);
    $accountBefore = $account->fresh()->getRawOriginal();

    expect(fn () => app(EmployeeDeletionService::class)->delete(
        $employee,
        gps2bDeletionActor(),
        $employee->employee_number,
    ))->toThrow(ValidationException::class, EmployeeDeletionService::ATTENDANCE_HISTORY_DELETION_MESSAGE)
        ->and($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->user_id)->toBe($account->id)
        ->and($account->fresh()->getRawOriginal())->toEqual($accountBefore)
        ->and($assignment->fresh())->not->toBeNull()
        ->and($attendance->fresh())->not->toBeNull()
        ->and(DB::table('sessions')->where('id', 'attendance-history-session')->exists())->toBeTrue();
});

it('still permanently deletes an employee without attendance history', function () {
    $employee = Employee::factory()->create();

    $result = app(EmployeeDeletionService::class)->delete(
        $employee,
        gps2bDeletionActor(),
        $employee->employee_number,
    );

    expect($result['status'])->toBe('deleted')
        ->and($employee->fresh())->toBeNull();
});

it('shows the attendance blocker and hides permanent delete controls in the existing preview', function () {
    $employee = Employee::factory()->create();
    EmployeeAttendance::factory()->create(['employee_id' => $employee->id]);

    Livewire::actingAs(gps2bDeletionActor())
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->assertSee(EmployeeDeletionService::ATTENDANCE_HISTORY_DELETION_MESSAGE)
        ->assertSet('deletionImpact.attendance_history.count', 1)
        ->assertSet('deletionImpact.attendance_history.blocks_deletion', true)
        ->assertDontSeeHtml('data-testid="confirm-delete-employee"');
});
