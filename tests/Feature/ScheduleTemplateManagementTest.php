<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\ScheduleTemplateManagement;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\ScheduleTemplateService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * @return list<array{weekday:int, is_working_day:bool, school_unit_id:?int, work_shift_id:?int}>
 */
function scheduleTemplateWeek(WorkShift $shift, ?SchoolUnit $unit = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 5,
        'school_unit_id' => $unit?->id,
        'work_shift_id' => $weekday <= 5 ? $shift->id : null,
    ])->all();
}

/**
 * @return list<array{weekday:int, is_working_day:bool, school_unit_id:string, work_shift_id:string}>
 */
function scheduleTemplateLivewireWeek(WorkShift $shift, ?SchoolUnit $unit = null): array
{
    return collect(scheduleTemplateWeek($shift, $unit))->map(fn (array $day): array => [
        'weekday' => $day['weekday'],
        'is_working_day' => $day['is_working_day'],
        'school_unit_id' => $day['school_unit_id'] === null ? '' : (string) $day['school_unit_id'],
        'work_shift_id' => $day['work_shift_id'] === null ? '' : (string) $day['work_shift_id'],
    ])->all();
}

it('protects the schedule template route by role', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('schedule-templates.index'))->assertRedirect(route('login'));

        return;
    }

    $user = User::factory()->create([
        'role' => $actor,
        'school_level' => $actor === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create(['user_id' => $user->id, 'joined_at' => '2025-01-01']);
    }

    $response = $this->actingAs($user)->get(route('schedule-templates.index'));

    match ($expected) {
        'ok' => $response->assertOk(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'ok'],
    'TU Unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
    'guest' => ['guest', 'login'],
]);

it('creates a seven day template only after admin confirmation', function (string $role) {
    $admin = User::factory()->create(['role' => $role]);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $shift = WorkShift::factory()->forUnit($unit)->create(['code' => 'REG']);

    $component = Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('openCreate')
        ->set('name', 'Guru SMP Reguler')
        ->set('schoolUnitId', (string) $unit->id)
        ->set('employmentType', EmploymentType::Teacher->value)
        ->set('positionHint', 'Guru')
        ->set('days', scheduleTemplateLivewireWeek($shift, $unit))
        ->call('previewSave')
        ->assertHasNoErrors()
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.name', 'Guru SMP Reguler')
        ->assertSee('Senin')
        ->assertSee('REG');

    expect(ScheduleTemplate::query()->count())->toBe(0);

    $component->call('confirmSave')->assertHasNoErrors();

    $template = ScheduleTemplate::query()->with('days')->sole();

    expect($template->days)->toHaveCount(7)
        ->and($template->created_by)->toBe($admin->id)
        ->and($template->employment_type)->toBe(EmploymentType::Teacher)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
})->with([User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN]);

it('rejects direct Livewire access and actions from TU Unit', function () {
    $tu = User::factory()->create(['role' => User::ROLE_TU_UNIT, 'school_level' => SchoolLevel::SD]);

    Livewire::actingAs($tu)
        ->test(ScheduleTemplateManagement::class)
        ->assertForbidden();
});

it('requires seven unique weekdays with shifts on working days', function () {
    $service = app(ScheduleTemplateService::class);
    $shift = WorkShift::factory()->create();

    expect(fn () => $service->validateAndNormalizeDays(array_slice(scheduleTemplateWeek($shift), 0, 6)))
        ->toThrow(ValidationException::class);

    $duplicate = scheduleTemplateWeek($shift);
    $duplicate[6]['weekday'] = 6;
    expect(fn () => $service->validateAndNormalizeDays($duplicate))
        ->toThrow(ValidationException::class);

    $missingShift = scheduleTemplateWeek($shift);
    $missingShift[0]['work_shift_id'] = null;
    expect(fn () => $service->validateAndNormalizeDays($missingShift))
        ->toThrow(ValidationException::class);

    $holidayShift = scheduleTemplateWeek($shift);
    $holidayShift[6]['work_shift_id'] = $shift->id;
    expect(fn () => $service->validateAndNormalizeDays($holidayShift))
        ->toThrow(ValidationException::class);
});

it('validates active units shifts compatibility and global shifts', function () {
    $service = app(ScheduleTemplateService::class);
    $unit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $unitShift = WorkShift::factory()->forUnit($unit)->create();
    $globalShift = WorkShift::factory()->create();

    expect(fn () => $service->validateAndNormalizeDays(scheduleTemplateWeek($unitShift, $otherUnit)))
        ->toThrow(ValidationException::class)
        ->and($service->validateAndNormalizeDays(scheduleTemplateWeek($globalShift, $otherUnit)))
        ->toHaveCount(7);

    $invalidUnit = scheduleTemplateWeek($globalShift);
    $invalidUnit[0]['school_unit_id'] = 999999;
    expect(fn () => $service->validateAndNormalizeDays($invalidUnit))
        ->toThrow(ValidationException::class);

    $invalidShift = scheduleTemplateWeek($globalShift);
    $invalidShift[0]['work_shift_id'] = 999999;
    expect(fn () => $service->validateAndNormalizeDays($invalidShift))
        ->toThrow(ValidationException::class);

    $globalShift->update(['is_active' => false]);
    expect(fn () => $service->validateAndNormalizeDays(scheduleTemplateWeek($globalShift)))
        ->toThrow(ValidationException::class);
});

it('copies synchronized unit and shift state only to working days', function () {
    $admin = User::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();

    $component = Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('openCreate')
        ->set('days.0.school_unit_id', (string) $unit->id)
        ->set('days.0.work_shift_id', (string) $shift->id)
        ->call('copyDayToWorkingDays', 0)
        ->assertHasNoErrors()
        ->assertSet('days.4.school_unit_id', (string) $unit->id)
        ->assertSet('days.4.work_shift_id', (string) $shift->id)
        ->assertSet('days.5.school_unit_id', '')
        ->assertSet('days.5.work_shift_id', '')
        ->assertSeeHtml('data-testid="template-unit-1"')
        ->assertSeeHtml('data-testid="template-shift-1"');

    expect($component->get('copyMessage'))->not->toBe('');
});

it('does not save an invalid form and rejects confirmation reuse', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();

    Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('openCreate')
        ->set('days', scheduleTemplateLivewireWeek($shift))
        ->call('previewSave')
        ->assertHasErrors(['name']);

    expect(ScheduleTemplate::query()->count())->toBe(0);

    $component = Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('openCreate')
        ->set('name', 'TU Reguler')
        ->set('days', scheduleTemplateLivewireWeek($shift))
        ->call('previewSave')
        ->call('confirmSave')
        ->assertHasNoErrors();

    expect(ScheduleTemplate::query()->count())->toBe(1);

    $component->call('confirmSave')->assertHasErrors(['confirmation']);
    expect(ScheduleTemplate::query()->count())->toBe(1);
});

it('edits reads and toggles a template without mutating employee schedules', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $service = app(ScheduleTemplateService::class);
    $template = $service->create('Template Awal', null, null, null, scheduleTemplateWeek($shift), $admin->id);

    Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('viewTemplate', $template->id)
        ->assertSet('isReadOnly', true)
        ->assertSet('name', 'Template Awal')
        ->call('closeForm')
        ->call('edit', $template->id)
        ->set('name', 'Template Diperbarui')
        ->call('previewSave')
        ->call('confirmSave')
        ->assertHasNoErrors()
        ->call('requestToggleActive', $template->id)
        ->call('confirmToggleActive')
        ->assertHasNoErrors();

    expect($template->refresh()->name)->toBe('Template Diperbarui')
        ->and($template->is_active)->toBeFalse()
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);

    expect(fn () => $service->buildWeeklyPayload($template))
        ->toThrow(ValidationException::class);

    Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('viewTemplate', $template->id)
        ->assertSet('name', 'Template Diperbarui');

    Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->call('requestToggleActive', $template->id)
        ->call('confirmToggleActive')
        ->assertHasNoErrors();

    expect($template->refresh()->is_active)->toBeTrue()
        ->and($service->buildWeeklyPayload($template))->toHaveCount(7);
});

it('filters and paginates the template list', function () {
    $admin = User::factory()->create();
    $unit = SchoolUnit::factory()->create();
    ScheduleTemplate::factory()->count(11)->create();
    ScheduleTemplate::factory()->create([
        'name' => 'Target Khusus SMP',
        'school_unit_id' => $unit->id,
        'employment_type' => EmploymentType::Teacher,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(ScheduleTemplateManagement::class)
        ->set('search', 'Target Khusus')
        ->set('unitFilter', (string) $unit->id)
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->assertSee('Target Khusus SMP');

    expect($component->viewData('templates')->total())->toBe(1)
        ->and(Livewire::actingAs($admin)->test(ScheduleTemplateManagement::class)->viewData('templates')->perPage())->toBe(10);
});

it('builds a detached seven day payload without creating employee schedules', function () {
    $service = app(ScheduleTemplateService::class);
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $template = $service->create(
        'Payload Guru',
        $unit->id,
        EmploymentType::Teacher,
        'Guru',
        scheduleTemplateWeek($shift, $unit),
    );

    $payload = $service->buildWeeklyPayload($template);

    expect($payload)->toHaveCount(7)
        ->and(array_column($payload, 'weekday'))->toBe(range(1, 7))
        ->and($payload[0])->toBe([
            'weekday' => 1,
            'is_working_day' => true,
            'school_unit_id' => $unit->id,
            'work_shift_id' => $shift->id,
        ])
        ->and($payload[6]['work_shift_id'])->toBeNull()
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('does not produce duplicate employee schedules across multiple units', function () {
    $service = app(ScheduleTemplateService::class);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $firstShift = WorkShift::factory()->forUnit($firstUnit)->create();
    $secondShift = WorkShift::factory()->forUnit($secondUnit)->create();

    $service->create('Unit Satu', $firstUnit->id, null, null, scheduleTemplateWeek($firstShift, $firstUnit));
    $service->create('Unit Dua', $secondUnit->id, null, null, scheduleTemplateWeek($secondShift, $secondUnit));

    expect(ScheduleTemplate::query()->count())->toBe(2)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});
