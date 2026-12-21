<?php

use App\Livewire\BulkScheduleAssignmentManagement;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplate;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\ScheduleTemplateService;
use Illuminate\Support\Facades\Date;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function selectionSyncTemplate(): ScheduleTemplate
{
    $shift = WorkShift::factory()->create();
    $days = collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 5,
        'school_unit_id' => null,
        'work_shift_id' => $weekday <= 5 ? $shift->id : null,
    ])->all();

    return app(ScheduleTemplateService::class)->create(
        'Template Sinkronisasi',
        null,
        null,
        null,
        $days,
    );
}

function selectionSyncEmployee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ], $attributes));
}

function selectionSyncComponent(User $admin, ScheduleTemplate $template): Testable
{
    return Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id);
}

it('binds native checkboxes without a competing checked attribute for manual check and uncheck', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employee = selectionSyncEmployee();
    $component = selectionSyncComponent($admin, $template)
        ->assertSeeHtml('wire:model.live.number="selectedEmployeeIds"')
        ->assertSeeHtml('value="'.$employee->id.'"')
        ->set('selectedEmployeeIds', [(string) $employee->id])
        ->assertSet('selectedEmployeeIds', [$employee->id])
        ->assertSee('1 pegawai terpilih');

    expect($component->html())->not->toMatch('/data-testid="bulk-employee-checkbox-'.$employee->id.'"[^>]*\schecked(?:\s|>)/');

    $component->set('selectedEmployeeIds', [])
        ->assertSet('selectedEmployeeIds', [])
        ->assertSee('0 pegawai terpilih');

    expect($component->html())->not->toMatch('/data-testid="bulk-employee-checkbox-'.$employee->id.'"[^>]*\schecked(?:\s|>)/');
});

it('renders native non-submit action buttons with valid Livewire actions', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    selectionSyncEmployee();

    selectionSyncComponent($admin, $template)
        ->assertSeeHtml('<button type="button" wire:click="selectCurrentPage"')
        ->assertSeeHtml('<button type="button" wire:click="clearSelection"')
        ->call('selectCurrentPage')
        ->assertHasNoErrors()
        ->call('clearSelection')
        ->assertHasNoErrors();

    expect(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('allows a manually checked employee to continue and rejects an empty selection', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employee = selectionSyncEmployee();

    selectionSyncComponent($admin, $template)
        ->set('selectedEmployeeIds', [$employee->id])
        ->call('continueToPeriod')
        ->assertHasNoErrors()
        ->assertSet('step', 3)
        ->assertSet('selectedEmployeeIds', [$employee->id]);

    selectionSyncComponent($admin, $template)
        ->call('continueToPeriod')
        ->assertHasErrors(['selectedEmployeeIds'])
        ->assertSet('step', 2);
});

it('selects only the current page and keeps every checkbox bound to the selected state', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employees = collect([
        selectionSyncEmployee(['name' => 'Pegawai A']),
        selectionSyncEmployee(['name' => 'Pegawai B']),
        selectionSyncEmployee(['name' => 'Pegawai C']),
    ]);
    $component = selectionSyncComponent($admin, $template)
        ->call('selectCurrentPage')
        ->assertSet('selectedEmployeeIds', $employees->pluck('id')->sort()->values()->all())
        ->assertSee('3 pegawai terpilih');

    foreach ($employees as $employee) {
        $component
            ->assertSeeHtml('data-testid="bulk-employee-checkbox-'.$employee->id.'"')
            ->assertSeeHtml('value="'.$employee->id.'"');
        expect($component->html())->not->toMatch('/data-testid="bulk-employee-checkbox-'.$employee->id.'"[^>]*\schecked(?:\s|>)/');
    }

    $component->call('continueToPeriod')
        ->assertHasNoErrors()
        ->assertSet('step', 3);

    expect(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('clears server selection and rendered checkbox state then blocks continuing', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employee = selectionSyncEmployee();
    $component = selectionSyncComponent($admin, $template)
        ->call('selectCurrentPage')
        ->call('clearSelection')
        ->assertSet('selectedEmployeeIds', [])
        ->assertSee('0 pegawai terpilih')
        ->call('continueToPeriod')
        ->assertHasErrors(['selectedEmployeeIds'])
        ->assertSet('step', 2);

    expect($component->html())->not->toMatch('/data-testid="bulk-employee-checkbox-'.$employee->id.'"[^>]*\schecked(?:\s|>)/')
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('preserves unique selections across pagination and when returning from the period step', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employees = Employee::factory()->count(12)->create([
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ]);
    $component = selectionSyncComponent($admin, $template)
        ->call('selectCurrentPage')
        ->call('setPage', 2, 'employeePage')
        ->call('selectCurrentPage');

    expect($component->get('selectedEmployeeIds'))->toHaveCount(12)
        ->and($component->get('selectedEmployeeIds'))->toBe($employees->pluck('id')->sort()->values()->all());

    $component->call('selectCurrentPage')
        ->assertSet('selectedEmployeeIds', $employees->pluck('id')->sort()->values()->all())
        ->call('continueToPeriod')
        ->call('goToStep', 2)
        ->assertSet('selectedEmployeeIds', $employees->pluck('id')->sort()->values()->all())
        ->assertSee('12 pegawai terpilih');
});

it('does not silently change selection when filters change', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $selected = selectionSyncEmployee(['name' => 'Ahmad Testing']);
    selectionSyncEmployee(['name' => 'Budi Lain']);

    selectionSyncComponent($admin, $template)
        ->set('selectedEmployeeIds', [$selected->id])
        ->set('search', 'Budi')
        ->assertSet('selectedEmployeeIds', [$selected->id])
        ->assertSee('1 pegawai terpilih');
});

it('normalizes duplicate IDs and rejects tampered employee IDs before continuing', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $employee = selectionSyncEmployee();

    selectionSyncComponent($admin, $template)
        ->set('selectedEmployeeIds', [(string) $employee->id, $employee->id, (string) $employee->id])
        ->assertSet('selectedEmployeeIds', [$employee->id]);

    selectionSyncComponent($admin, $template)
        ->set('selectedEmployeeIds', [999999])
        ->call('continueToPeriod')
        ->assertHasErrors(['selectedEmployeeIds'])
        ->assertSet('step', 2);
});

it('invalidates preview and confirmation whenever checkbox selection changes', function () {
    $admin = User::factory()->create();
    $template = selectionSyncTemplate();
    $firstEmployee = selectionSyncEmployee();
    $secondEmployee = selectionSyncEmployee();
    $component = selectionSyncComponent($admin, $template)
        ->set('selectedEmployeeIds', [$firstEmployee->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Uji invalidasi selection')
        ->call('previewAssignment')
        ->call('requestApply')
        ->assertSet('isConfirmationOpen', true);

    expect($component->get('confirmationToken'))->not->toBeNull()
        ->and($component->get('preview'))->not->toBe([]);

    $component->set('selectedEmployeeIds', [$firstEmployee->id, $secondEmployee->id])
        ->assertSet('preview', [])
        ->assertSet('confirmationToken', null)
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('selectedEmployeeIds', [$firstEmployee->id, $secondEmployee->id]);

    expect(EmployeeWorkSchedule::query()->count())->toBe(0);
});
