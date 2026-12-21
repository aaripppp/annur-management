<?php

use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Livewire\BulkScheduleAssignmentManagement;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\BulkScheduleAssignmentService;
use App\Services\EmployeeWorkScheduleService;
use App\Services\ScheduleTemplateService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

/**
 * @return list<array{weekday:int,is_working_day:bool,school_unit_id:?int,work_shift_id:?int}>
 */
function bulkScheduleWeek(WorkShift $shift, ?SchoolUnit $unit = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 5,
        'school_unit_id' => $unit?->id,
        'work_shift_id' => $weekday <= 5 ? $shift->id : null,
    ])->all();
}

function bulkScheduleTemplate(
    WorkShift $shift,
    ?SchoolUnit $unit = null,
    ?EmploymentType $employmentType = null,
    string $name = 'Guru Regular',
): ScheduleTemplate {
    return app(ScheduleTemplateService::class)->create(
        $name,
        $unit?->id,
        $employmentType,
        null,
        bulkScheduleWeek($shift, $unit),
    );
}

function bulkScheduleEmployee(array $attributes = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'employment_type' => EmploymentType::Teacher,
    ], $attributes));
}

it('protects the bulk assignment route by role', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('bulk-schedule-assignments.index'))->assertRedirect(route('login'));

        return;
    }

    $user = User::factory()->create([
        'role' => $actor,
        'school_level' => $actor === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create(['user_id' => $user->id, 'joined_at' => '2025-01-01']);
    }

    $response = $this->actingAs($user)->get(route('bulk-schedule-assignments.index'));

    match ($expected) {
        'ok' => $response->assertOk()->assertSee('Terapkan Jadwal'),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'admin' => [User::ROLE_ADMIN, 'ok'],
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'TU Unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
    'guest' => ['guest', 'login'],
]);

it('rejects direct Livewire access from TU Unit', function () {
    $tu = User::factory()->create(['role' => User::ROLE_TU_UNIT, 'school_level' => SchoolLevel::SD]);

    Livewire::actingAs($tu)
        ->test(BulkScheduleAssignmentManagement::class)
        ->assertForbidden();
});

it('previews active templates without persisting schedules and rejects inactive templates', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift, employmentType: EmploymentType::Teacher);
    $employee = bulkScheduleEmployee();
    $service = app(BulkScheduleAssignmentService::class);

    $preview = $service->preview($template->id, [$employee->id], '2026-11-20', null, 'Penetapan awal');

    expect($preview['can_apply'])->toBeTrue()
        ->and($preview['employees'][0]['status'])->toBe('ready')
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);

    $template->update(['is_active' => false]);

    expect(fn () => $service->preview($template->id, [$employee->id], '2026-11-20', null, 'Penetapan awal'))
        ->toThrow(ValidationException::class);
});

it('reports inactive employment period and employment type blockers', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift, employmentType: EmploymentType::Teacher);
    $inactive = bulkScheduleEmployee(['is_active' => false]);
    $notStarted = bulkScheduleEmployee(['joined_at' => '2026-12-01']);
    $ended = bulkScheduleEmployee(['ended_at' => '2026-11-25']);
    $staff = bulkScheduleEmployee(['employment_type' => EmploymentType::Staff]);

    $preview = app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        [$inactive->id, $notStarted->id, $ended->id, $staff->id],
        '2026-11-20',
        null,
        'Validasi pegawai',
    );

    expect(collect($preview['employees'])->pluck('status')->all())->toBe([
        'inactive',
        'not_started',
        'employment_ended',
        'employment_type',
    ])->and($preview['can_apply'])->toBeFalse();
});

it('uses placement and shift validation from the existing schedule service', function () {
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $template = bulkScheduleTemplate($shift, $unit);
    $withoutPlacement = bulkScheduleEmployee();
    $withPlacement = bulkScheduleEmployee();
    EmployeeUnit::factory()->create([
        'employee_id' => $withPlacement->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    $preview = app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        [$withoutPlacement->id, $withPlacement->id],
        '2026-11-20',
        null,
        'Validasi unit',
    );

    expect($preview['employees'][0]['status'])->toBe('unit_assignment')
        ->and($preview['employees'][1]['status'])->toBe('ready');

    $shift->update(['is_active' => false]);
    expect(fn () => app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        [$withPlacement->id],
        '2026-11-20',
        null,
        'Shift tidak aktif',
    ))->toThrow(ValidationException::class);
});

it('blocks cross-day overlap using the existing mutation validation', function () {
    $night = WorkShift::factory()->overnight()->create([
        'start_time' => '19:00:00',
        'end_time' => '07:00:00',
    ]);
    $morning = WorkShift::factory()->create([
        'code' => 'PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
    ]);
    $days = bulkScheduleWeek($morning);
    $days[0]['work_shift_id'] = $night->id;
    $template = app(ScheduleTemplateService::class)->create('Bentrok Lintas Hari', null, null, null, $days);
    $employee = bulkScheduleEmployee();

    $preview = app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        [$employee->id],
        '2026-11-20',
        null,
        'Validasi lintas hari',
    );

    expect($preview['can_apply'])->toBeFalse()
        ->and($preview['employees'][0]['status'])->toBe('cross_day_overlap')
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('distinguishes active schedules and future revisions as blockers', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $activeEmployee = bulkScheduleEmployee();
    $futureEmployee = bulkScheduleEmployee();
    $scheduleService = app(EmployeeWorkScheduleService::class);
    $scheduleService->createWeeklyRevision($activeEmployee->id, bulkScheduleWeek($shift), '2026-11-01', null, 'Jadwal aktif');
    $scheduleService->createWeeklyRevision($futureEmployee->id, bulkScheduleWeek($shift), '2026-12-01', null, 'Jadwal masa depan');

    $preview = app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        [$activeEmployee->id, $futureEmployee->id],
        '2026-11-20',
        null,
        'Tidak overwrite',
    );

    expect($preview['employees'][0]['status'])->toBe('active_schedule')
        ->and($preview['employees'][1]['status'])->toBe('future_revision')
        ->and($preview['can_apply'])->toBeFalse()
        ->and(EmployeeWorkSchedule::query()->count())->toBe(14);
});

it('presents active and future schedules with clear actions without technical terms', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $activeEmployee = bulkScheduleEmployee(['name' => 'Pegawai Jadwal Aktif']);
    $futureEmployee = bulkScheduleEmployee(['name' => 'Pegawai Jadwal Mendatang']);
    $scheduleService = app(EmployeeWorkScheduleService::class);
    $scheduleService->createWeeklyRevision($activeEmployee->id, bulkScheduleWeek($shift), '2026-11-01', null, 'Jadwal aktif');
    $scheduleService->createWeeklyRevision($futureEmployee->id, bulkScheduleWeek($shift), '2026-12-01', null, 'Jadwal masa depan');

    $component = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->set('selectedEmployeeIds', [$activeEmployee->id, $futureEmployee->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Periksa bahasa jadwal')
        ->call('previewAssignment')
        ->assertSet('preview.ready_count', 0)
        ->assertSet('preview.blocker_count', 2)
        ->assertSet('preview.can_apply', false)
        ->assertSee('Periksa Jadwal Pegawai')
        ->assertSee('0 Pegawai Bisa Diproses')
        ->assertSee('2 Pegawai Perlu Diperbaiki')
        ->assertSee('Sudah Memiliki Jadwal')
        ->assertSee('Sudah Memiliki Jadwal Mendatang')
        ->assertSee('Lihat Jadwal Pegawai')
        ->assertSee(route('employee-schedules.index'), false);

    $preview = $component->get('preview');

    expect($preview['employees'][0])
        ->toMatchArray([
            'status' => 'active_schedule',
            'status_label' => 'Sudah Memiliki Jadwal',
            'operation' => 'Tidak Bisa Diterapkan',
            'action_url' => route('employee-schedules.index'),
        ])
        ->and($preview['employees'][1])
        ->toMatchArray([
            'status' => 'future_revision',
            'status_label' => 'Sudah Memiliki Jadwal Mendatang',
            'operation' => 'Tidak Bisa Diterapkan',
            'action_url' => route('employee-schedules.index'),
        ])
        ->and($component->html())
        ->not->toContain('Perlu peninjauan')
        ->not->toContain('Diblokir')
        ->not->toContain('Kelola revisi')
        ->not->toContain('Jadwal existing')
        ->not->toContain(' blocker')
        ->toMatch('/wire:click="requestApply"[^>]*disabled/');
});

it('explains employee status and employment period problems in simple language', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift, employmentType: EmploymentType::Teacher);
    $inactive = bulkScheduleEmployee(['is_active' => false]);
    $notStarted = bulkScheduleEmployee(['joined_at' => '2026-12-01']);
    $ended = bulkScheduleEmployee(['ended_at' => '2026-11-25']);
    $staff = bulkScheduleEmployee(['employment_type' => EmploymentType::Staff]);

    $component = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->set('selectedEmployeeIds', [$inactive->id, $notStarted->id, $ended->id, $staff->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Periksa status pegawai')
        ->call('previewAssignment')
        ->assertSee('Pegawai Tidak Aktif')
        ->assertSee('Pegawai ini tidak aktif. Periksa statusnya di Data Pegawai.')
        ->assertSee('Belum Mulai Bekerja')
        ->assertSee('Tanggal mulai jadwal lebih awal daripada tanggal mulai kerja pegawai.')
        ->assertSee('Masa Kerja Berakhir')
        ->assertSee('Pegawai sudah melewati masa kerjanya pada periode yang dipilih.')
        ->assertSee('Jenis Pegawai Tidak Sesuai')
        ->assertSee('Lihat Data Pegawai')
        ->assertSee(route('employees.index'), false);

    expect(collect($component->get('preview.employees'))->pluck('status')->all())->toBe([
        'inactive',
        'not_started',
        'employment_ended',
        'employment_type',
    ])->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('explains unit shift and working hour conflicts without changing their validation results', function () {
    $admin = User::factory()->create();
    $assignedUnit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($assignedUnit)->create();
    $template = bulkScheduleTemplate($shift, $assignedUnit);
    $withoutPlacement = bulkScheduleEmployee();

    Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->set('selectedEmployeeIds', [$withoutPlacement->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Periksa unit')
        ->call('previewAssignment')
        ->assertSet('preview.employees.0.status', 'unit_assignment')
        ->assertSet('preview.employees.0.status_label', 'Unit Tidak Sesuai')
        ->assertSee('Pegawai tidak bertugas di unit yang digunakan oleh jadwal ini.')
        ->assertSee(route('employees.index'), false);

    $withPlacement = bulkScheduleEmployee();
    EmployeeUnit::factory()->create([
        'employee_id' => $withPlacement->id,
        'school_unit_id' => $assignedUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $scheduleService = Mockery::mock(EmployeeWorkScheduleService::class);
    $scheduleService->shouldReceive('validateCreateWeeklyRevision')
        ->once()
        ->andThrow(ValidationException::withMessages([
            'work_shift_id' => 'Shift khusus unit hanya dapat digunakan pada Unit Bertugas yang sama.',
        ]));
    $this->app->instance(EmployeeWorkScheduleService::class, $scheduleService);

    Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->set('selectedEmployeeIds', [$withPlacement->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Periksa shift')
        ->call('previewAssignment')
        ->assertSet('preview.employees.0.status', 'shift_unit')
        ->assertSet('preview.employees.0.status_label', 'Shift Tidak Sesuai')
        ->assertSee('Shift pada template tidak sesuai dengan unit tempat pegawai bertugas.')
        ->assertSee(route('schedule-templates.index'), false);

    $this->app->forgetInstance(EmployeeWorkScheduleService::class);

    $nightShift = WorkShift::factory()->overnight()->create([
        'start_time' => '19:00:00',
        'end_time' => '07:00:00',
    ]);
    $morningShift = WorkShift::factory()->create([
        'code' => 'PAGI-UX',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
    ]);
    $overlappingDays = bulkScheduleWeek($morningShift);
    $overlappingDays[0]['work_shift_id'] = $nightShift->id;
    $overlappingTemplate = app(ScheduleTemplateService::class)->create('Konflik Jam UX', null, null, null, $overlappingDays);
    $overlappingEmployee = bulkScheduleEmployee();

    Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $overlappingTemplate->id)
        ->set('selectedEmployeeIds', [$overlappingEmployee->id])
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Periksa konflik jam')
        ->call('previewAssignment')
        ->assertSet('preview.employees.0.status', 'cross_day_overlap')
        ->assertSet('preview.employees.0.status_label', 'Konflik Jam')
        ->assertSee('Jam kerja bertabrakan dengan jadwal yang sudah ada.')
        ->assertSee(route('schedule-templates.index'), false);

    expect(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('validates the maximum batch size and tampered employee or template IDs', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employees = Employee::factory()->count(51)->create(['joined_at' => '2025-01-01']);
    $service = app(BulkScheduleAssignmentService::class);

    expect(fn () => $service->preview($template->id, $employees->pluck('id')->all(), '2026-11-20', null, 'Lebih dari batas'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->preview($template->id, [999999], '2026-11-20', null, 'ID palsu'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->preview(999999, [$employees->first()->id], '2026-11-20', null, 'Template palsu'))
        ->toThrow(ModelNotFoundException::class);
});

it('keeps one selected employee across pagination despite multiple unit assignments', function () {
    $admin = User::factory()->create();
    $units = SchoolUnit::factory()->count(2)->create();
    $employees = Employee::factory()->count(12)->create(['joined_at' => '2025-01-01']);

    foreach ($units as $unit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employees->first()->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2025-01-01',
        ]);
    }

    $component = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->set('step', 2)
        ->call('selectCurrentPage');

    expect($component->get('selectedEmployeeIds'))->toHaveCount(10)
        ->and($component->viewData('employees')->getCollection()->pluck('id')->unique())->toHaveCount(10);

    $component->call('setPage', 2, 'employeePage')
        ->call('selectCurrentPage');

    expect($component->get('selectedEmployeeIds'))->toHaveCount(12)
        ->and(array_count_values($component->get('selectedEmployeeIds'))[$employees->first()->id])->toBe(1);
});

it('applies all valid employees with actor and reason through copy-on-apply', function () {
    $actor = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employees = collect([bulkScheduleEmployee(), bulkScheduleEmployee()]);
    $units = SchoolUnit::factory()->count(2)->create();

    foreach ($units as $unit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employees->first()->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2025-01-01',
        ]);
    }

    $service = app(BulkScheduleAssignmentService::class);
    $preview = $service->preview($template->id, $employees->pluck('id')->all(), '2026-11-20', null, 'Penetapan massal', $actor->id);

    $result = $service->apply(
        $template->id,
        $preview['template']['version'],
        $employees->pluck('id')->all(),
        '2026-11-20',
        null,
        'Penetapan massal',
        $actor->id,
    );

    expect($result['employee_count'])->toBe(2)
        ->and($result['schedule_row_count'])->toBe(14)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(14)
        ->and(EmployeeWorkSchedule::query()->where('created_by', $actor->id)->count())->toBe(14)
        ->and(EmployeeWorkSchedule::query()->where('change_reason', 'Penetapan massal')->count())->toBe(14)
        ->and(EmployeeWorkSchedule::query()->distinct()->count('employee_id'))->toBe(2);
});

it('rolls back every employee when mutation fails after an earlier employee was created', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employees = collect([bulkScheduleEmployee(), bulkScheduleEmployee()])->sortBy('id')->values();
    $service = app(BulkScheduleAssignmentService::class);
    $preview = $service->preview($template->id, $employees->pluck('id')->all(), '2026-11-20', null, 'Rollback batch');
    $creatingCount = 0;

    EmployeeWorkSchedule::creating(function () use (&$creatingCount): void {
        $creatingCount++;

        if ($creatingCount === 22) {
            throw new RuntimeException('Simulasi kegagalan employee kedua.');
        }
    });

    expect(fn () => $service->apply(
        $template->id,
        $preview['template']['version'],
        $employees->pluck('id')->all(),
        '2026-11-20',
        null,
        'Rollback batch',
    ))->toThrow(RuntimeException::class)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('rejects stale template versions and template changes after preview', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employee = bulkScheduleEmployee();
    $service = app(BulkScheduleAssignmentService::class);
    $preview = $service->preview($template->id, [$employee->id], '2026-11-20', null, 'Versi template');
    $template->update(['name' => 'Template Berubah']);

    expect(fn () => $service->apply(
        $template->id,
        $preview['template']['version'],
        [$employee->id],
        '2026-11-20',
        null,
        'Versi template',
    ))->toThrow(ValidationException::class)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('keeps copied schedules unchanged after the template is edited', function () {
    $shift = WorkShift::factory()->create();
    $newShift = WorkShift::factory()->create(['code' => 'BARU', 'start_time' => '08:00:00', 'end_time' => '17:00:00']);
    $template = bulkScheduleTemplate($shift);
    $employee = bulkScheduleEmployee();
    $bulkService = app(BulkScheduleAssignmentService::class);
    $preview = $bulkService->preview($template->id, [$employee->id], '2026-11-20', null, 'Copy-on-apply');
    $bulkService->apply($template->id, $preview['template']['version'], [$employee->id], '2026-11-20', null, 'Copy-on-apply');

    app(ScheduleTemplateService::class)->update(
        $template->id,
        'Template Baru',
        null,
        null,
        null,
        bulkScheduleWeek($newShift),
    );

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('work_shift_id', $shift->id)->count())->toBe(5)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('work_shift_id', $newShift->id)->count())->toBe(0);
});

it('requires a fresh confirmation and rejects double submit or replay', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employee = bulkScheduleEmployee();

    $component = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->call('toggleEmployee', $employee->id)
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Konfirmasi aman')
        ->call('previewAssignment')
        ->assertSet('preview.can_apply', true)
        ->assertSet('preview.ready_count', 1)
        ->assertSet('preview.blocker_count', 0)
        ->assertSee('1 Pegawai Bisa Diproses')
        ->assertSee('0 Pegawai Perlu Diperbaiki')
        ->assertSee('Bisa Diproses')
        ->call('requestApply')
        ->assertSet('isConfirmationOpen', true)
        ->call('confirmApply')
        ->assertHasNoErrors();

    expect(EmployeeWorkSchedule::query()->count())->toBe(7);

    $component->call('confirmApply')->assertHasErrors(['confirmation']);
    expect(EmployeeWorkSchedule::query()->count())->toBe(7);
});

it('rejects a changed form and stale employee state after confirmation preview', function () {
    $admin = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employee = bulkScheduleEmployee();

    $changedForm = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->call('toggleEmployee', $employee->id)
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Alasan awal')
        ->call('previewAssignment')
        ->call('requestApply')
        ->set('reason', 'Alasan berubah')
        ->call('confirmApply')
        ->assertHasErrors(['confirmation']);

    expect(EmployeeWorkSchedule::query()->count())->toBe(0);

    $staleEmployee = Livewire::actingAs($admin)
        ->test(BulkScheduleAssignmentManagement::class)
        ->call('selectTemplate', $template->id)
        ->call('toggleEmployee', $employee->id)
        ->call('continueToPeriod')
        ->set('effectiveFrom', '2026-11-20')
        ->set('reason', 'Status berubah')
        ->call('previewAssignment')
        ->call('requestApply');
    $employee->update(['is_active' => false]);

    $staleEmployee->call('confirmApply')->assertHasErrors(['employees']);
    expect(EmployeeWorkSchedule::query()->count())->toBe(0);
});

it('keeps preview query work bounded by the server-side batch limit', function () {
    $shift = WorkShift::factory()->create();
    $template = bulkScheduleTemplate($shift);
    $employees = Employee::factory()->count(5)->create([
        'joined_at' => '2025-01-01',
        'employment_type' => EmploymentType::Teacher,
    ]);
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(BulkScheduleAssignmentService::class)->preview(
        $template->id,
        $employees->pluck('id')->all(),
        '2026-11-20',
        null,
        'Query bounded',
    );

    expect(count(DB::getQueryLog()))->toBeLessThan(200)
        ->and(EmployeeWorkSchedule::query()->count())->toBe(0);
});
