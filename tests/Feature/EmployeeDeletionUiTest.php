<?php

use App\Enums\ScheduleExceptionType;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function deletionUiActor(string $role = User::ROLE_SUPER_ADMIN, bool $active = true): User
{
    return User::factory()->create(['role' => $role, 'is_active' => $active]);
}

it('shows the permanent delete action only to active privileged roles', function (string $role) {
    $employee = Employee::factory()->create();

    Livewire::actingAs(deletionUiActor($role))
        ->test(EmployeeManagement::class)
        ->assertSeeHtml('data-testid="delete-employee-'.$employee->id.'"');
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('hides the permanent delete action and rejects its action for an unauthorized administrator', function () {
    $employee = Employee::factory()->create();

    Livewire::actingAs(deletionUiActor(User::ROLE_ADMIN))
        ->test(EmployeeManagement::class)
        ->assertDontSeeHtml('data-testid="delete-employee-'.$employee->id.'"')
        ->call('openDeletionConfirmation', $employee->id)
        ->assertForbidden();

    expect($employee->fresh())->not->toBeNull();
});

it('does not expose employee deletion UI to actors without employee master access', function (string $role, bool $active) {
    Employee::factory()->create();

    Livewire::actingAs(deletionUiActor($role, $active))
        ->test(EmployeeManagement::class)
        ->assertForbidden();
})->with([
    'TU unit' => [User::ROLE_TU_UNIT, true],
    'employee' => [User::ROLE_EMPLOYEE, true],
    'inactive super admin' => [User::ROLE_SUPER_ADMIN, false],
    'inactive admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, false],
]);

it('does not expose employee deletion UI to guests', function () {
    $this->get(route('employees.index'))
        ->assertRedirect(route('login'))
        ->assertDontSee('Hapus pegawai permanen');
});

it('opens a read only modal for the correct target with accurate impact and resets it on cancel', function () {
    $actor = deletionUiActor();
    $target = Employee::factory()->create([
        'name' => 'Pegawai Preview D3',
        'employee_number' => '0012345',
        'is_active' => false,
        'joined_at' => '2025-01-01',
    ]);
    $other = Employee::factory()->create();
    EmployeeUnit::factory()->count(2)->create(['employee_id' => $target->id]);
    EmployeeAttendanceGroupAssignment::factory()->create(['employee_id' => $target->id]);
    EmployeeWorkSchedule::factory()->create(['employee_id' => $target->id]);
    ScheduleException::factory()->create([
        'employee_id' => $target->id,
        'work_date' => '2026-11-20',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $target->id)
        ->assertSet('isDeletionConfirmationOpen', true)
        ->assertSet('deletionEmployeeId', $target->id)
        ->assertSet('deletionConfirmation', '')
        ->assertSee('Pegawai Preview D3')
        ->assertSee('0012345')
        ->assertSee('Pegawai dan seluruh riwayat miliknya akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.')
        ->assertSet('deletionImpact.owned_data.unit_assignments.count', 2)
        ->assertSet('deletionImpact.owned_data.attendance_group_assignments.count', 1)
        ->assertSet('deletionImpact.owned_data.work_schedules.count', 1)
        ->assertSet('deletionImpact.owned_data.schedule_exceptions.count', 1)
        ->set('deletionConfirmation', 'stale-value')
        ->call('openDeletionConfirmation', $other->id)
        ->assertSet('deletionEmployeeId', $other->id)
        ->assertSet('deletionImpact.employee.id', $other->id)
        ->assertSet('deletionConfirmation', '')
        ->call('closeDeletionConfirmation')
        ->assertSet('isDeletionConfirmationOpen', false)
        ->assertSet('deletionEmployeeId', null)
        ->assertSet('deletionImpact', [])
        ->assertSet('deletionConfirmation', '');

    expect($target->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull()
        ->and(EmployeeUnit::query()->where('employee_id', $target->id)->count())->toBe(2);
});

it('requires an exact NIP and preserves leading zeroes', function () {
    $employee = Employee::factory()->create(['employee_number' => '001007']);
    $component = Livewire::actingAs(deletionUiActor())
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id);

    $component
        ->set('deletionConfirmation', '')
        ->call('confirmDeletion')
        ->assertHasErrors(['deletionConfirmation']);
    expect($employee->fresh())->not->toBeNull();

    $component
        ->set('deletionConfirmation', '1007')
        ->call('confirmDeletion')
        ->assertHasErrors(['deletionConfirmation']);
    expect($employee->fresh())->not->toBeNull();

    $component
        ->set('deletionConfirmation', '001007')
        ->call('confirmDeletion')
        ->assertHasNoErrors()
        ->assertSet('isDeletionConfirmationOpen', false)
        ->assertDispatched('annur-toast');

    expect($employee->fresh())->toBeNull();
});

it('blocks confirmation when the target NIP changed after preview', function () {
    $employee = Employee::factory()->create(['employee_number' => 'NIP-BEFORE']);
    $component = Livewire::actingAs(deletionUiActor())
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id);

    $employee->update(['employee_number' => 'NIP-AFTER']);

    $component
        ->set('deletionConfirmation', 'NIP-AFTER')
        ->call('confirmDeletion')
        ->assertHasErrors(['deletionConfirmation'])
        ->assertSee('NIP pegawai berubah setelah preview');

    expect($employee->fresh())->not->toBeNull();
});

it('rejects deletion when NIP changes after Livewire validation but before the service lock', function () {
    $employee = Employee::factory()->create(['employee_number' => 'RACE-NIP-BEFORE']);
    $unitAssignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    app()->instance(EmployeeDeletionService::class, new class(app(EmployeeAccountService::class)) extends EmployeeDeletionService
    {
        public function delete(Employee $employee, User $actor, string $expectedEmployeeNumber): array
        {
            Employee::query()->whereKey($employee->id)->update(['employee_number' => 'RACE-NIP-AFTER']);

            return parent::delete($employee, $actor, $expectedEmployeeNumber);
        }
    });

    Livewire::actingAs(deletionUiActor())
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', 'RACE-NIP-BEFORE')
        ->call('confirmDeletion')
        ->assertHasErrors(['deletion'])
        ->assertSee('Data NIP pegawai telah berubah. Silakan buka ulang konfirmasi penghapusan.')
        ->assertNotDispatched('annur-toast');

    expect($employee->fresh()->employee_number)->toBe('RACE-NIP-AFTER')
        ->and($unitAssignment->fresh())->not->toBeNull();
});

it('reauthorizes a stale actor before final deletion', function () {
    $actor = deletionUiActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $employee = Employee::factory()->create(['employee_number' => 'STALE-ACTOR-NIP']);
    $component = Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', 'STALE-ACTOR-NIP');

    User::query()->whereKey($actor->id)->update(['role' => User::ROLE_ADMIN]);

    $component->call('confirmDeletion')->assertForbidden();

    expect($employee->fresh())->not->toBeNull();
});

it('rejects an actor who becomes inactive after opening the deletion modal', function () {
    $actor = deletionUiActor();
    $employee = Employee::factory()->create(['employee_number' => 'INACTIVE-ACTOR-NIP']);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    $component = Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', 'INACTIVE-ACTOR-NIP');

    User::query()->whereKey($actor->id)->update(['is_active' => false]);

    $component->call('confirmDeletion')->assertForbidden();

    expect($employee->fresh())->not->toBeNull()
        ->and($assignment->fresh())->not->toBeNull();
});

it('rejects forged locked deletion state without changing either employee', function (string $property, mixed $forgedValue) {
    $actor = deletionUiActor();
    $target = Employee::factory()->create(['employee_number' => 'LOCKED-TARGET-NIP']);
    $other = Employee::factory()->create(['employee_number' => 'LOCKED-OTHER-NIP']);
    $component = Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $target->id);
    $value = $forgedValue === 'other-id'
        ? $other->id
        : ['employee' => ['id' => $other->id, 'employee_number' => $other->employee_number]];

    expect(fn () => $component->set($property, $value))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($target->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull();
})->with([
    'target ID' => ['deletionEmployeeId', 'other-id'],
    'impact snapshot' => ['deletionImpact', 'other-impact'],
]);

it('rejects a missing tampered or wrong target session snapshot without calling deletion', function (string $scenario) {
    $actor = deletionUiActor();
    $target = Employee::factory()->create(['employee_number' => 'HMAC-TARGET-NIP']);
    $other = Employee::factory()->create(['employee_number' => 'HMAC-OTHER-NIP']);
    $assignment = EmployeeUnit::factory()->create(['employee_id' => $target->id]);
    $sessionKey = "employee_deletion_snapshot_{$actor->id}_{$target->id}";
    $component = Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $target->id)
        ->set('deletionConfirmation', $target->employee_number);

    match ($scenario) {
        'missing' => session()->forget($sessionKey),
        'tampered' => session()->put($sessionKey, str_repeat('0', 64)),
        'wrong target' => session()->put($sessionKey, hash_hmac(
            'sha256',
            $other->id."\0".$other->employee_number,
            (string) config('app.key'),
        )),
    };

    $component
        ->call('confirmDeletion')
        ->assertHasErrors(['deletionConfirmation'])
        ->assertNotDispatched('annur-toast');

    expect($target->fresh())->not->toBeNull()
        ->and($assignment->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull();
})->with(['missing', 'tampered', 'wrong target']);

it('deletes owned history preserves shared masters and secures an unknown account', function () {
    config(['session.driver' => 'database']);

    $actor = deletionUiActor();
    $account = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'remember_token' => 'd3-existing-token',
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $account->id,
        'employee_number' => 'D3-FULL-DELETE',
        'joined_at' => '2025-01-01',
    ]);
    $unit = SchoolUnit::factory()->create();
    $group = AttendanceGroup::factory()->create();
    $shift = WorkShift::factory()->create();
    EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $unit->id]);
    EmployeeAttendanceGroupAssignment::factory()->create(['employee_id' => $employee->id, 'attendance_group_id' => $group->id]);
    EmployeeWorkSchedule::factory()->create(['employee_id' => $employee->id, 'work_shift_id' => $shift->id]);
    ScheduleException::factory()->create(['employee_id' => $employee->id, 'work_date' => '2026-11-20']);
    DB::table((string) config('session.table', 'sessions'))->insert([
        'id' => 'd3-linked-session',
        'user_id' => $account->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'linked-session',
        'last_activity' => now()->getTimestamp(),
    ]);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', 'D3-FULL-DELETE')
        ->call('confirmDeletion')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast');

    expect($employee->fresh())->toBeNull()
        ->and(EmployeeUnit::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeeAttendanceGroupAssignment::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and($unit->fresh())->not->toBeNull()
        ->and($group->fresh())->not->toBeNull()
        ->and($shift->fresh())->not->toBeNull()
        ->and($account->refresh()->is_active)->toBeFalse()
        ->and($account->remember_token)->not->toBe('d3-existing-token')
        ->and(DB::table((string) config('session.table', 'sessions'))->where('user_id', $account->id)->exists())->toBeFalse();
});

it('reports an already deleted target safely and refreshes the list', function () {
    $employee = Employee::factory()->create(['employee_number' => 'D3-ALREADY-DELETED']);
    $component = Livewire::actingAs(deletionUiActor())
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', 'D3-ALREADY-DELETED');

    $employee->delete();

    $component
        ->call('confirmDeletion')
        ->assertSet('isDeletionConfirmationOpen', false)
        ->assertDispatched('annur-toast');
});

it('shows safe domain errors for cross references and unsafe accounts', function (string $scenario) {
    $actor = deletionUiActor();
    $employee = Employee::factory()->create([
        'employee_number' => 'D3-BLOCK-'.$scenario,
        'joined_at' => '2025-01-01',
    ]);

    if ($scenario === 'cross-reference') {
        $other = Employee::factory()->create(['joined_at' => '2025-01-01']);
        $targetException = ScheduleException::factory()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-11-20',
            'voided_at' => '2026-11-21 08:00:00',
        ]);
        ScheduleException::factory()->create([
            'employee_id' => $other->id,
            'work_date' => '2026-11-21',
            'replaces_exception_id' => $targetException->id,
        ]);
    } else {
        $unsafeAccount = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee->update(['user_id' => $unsafeAccount->id]);
    }

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('openDeletionConfirmation', $employee->id)
        ->set('deletionConfirmation', $employee->employee_number)
        ->call('confirmDeletion')
        ->assertHasErrors(['deletion'])
        ->assertSet('isDeletionConfirmationOpen', true);

    expect($employee->fresh())->not->toBeNull();
})->with(['cross-reference', 'unsafe-account']);

it('does not emit success or mutate data when the database deletion fails', function () {
    $employee = Employee::factory()->create(['employee_number' => 'D3-DB-FAIL']);
    EmployeeUnit::factory()->create(['employee_id' => $employee->id]);
    $eventName = 'eloquent.deleting: '.Employee::class;
    Event::listen($eventName, function (): void {
        throw new RuntimeException('Sensitive simulated database failure.');
    });

    try {
        Livewire::actingAs(deletionUiActor())
            ->test(EmployeeManagement::class)
            ->call('openDeletionConfirmation', $employee->id)
            ->set('deletionConfirmation', 'D3-DB-FAIL')
            ->call('confirmDeletion')
            ->assertHasErrors(['deletion'])
            ->assertSee('Penghapusan pegawai gagal diproses')
            ->assertDontSee('Sensitive simulated database failure.')
            ->assertNotDispatched('annur-toast');
    } finally {
        Event::forget($eventName);
    }

    expect($employee->fresh())->not->toBeNull()
        ->and(EmployeeUnit::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('preserves filters and recovers pagination after successful deletion', function () {
    $actor = deletionUiActor();
    Employee::factory()->count(10)->create([
        'name' => 'D3 Pagination Employee',
        'is_active' => true,
    ]);
    $target = Employee::factory()->create([
        'employee_number' => 'D3-PAGE-TARGET',
        'name' => 'D3 Pagination Employee',
        'is_active' => true,
        'created_at' => now()->subYear(),
    ]);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->set('search', 'D3 Pagination Employee')
        ->set('statusFilter', 'active')
        ->set('paginators.page', 2)
        ->call('openDeletionConfirmation', $target->id)
        ->set('deletionConfirmation', 'D3-PAGE-TARGET')
        ->call('confirmDeletion')
        ->assertSet('search', 'D3 Pagination Employee')
        ->assertSet('statusFilter', 'active')
        ->assertSet('paginators.page', 1)
        ->assertHasNoErrors();

    expect($target->fresh())->toBeNull();
});
