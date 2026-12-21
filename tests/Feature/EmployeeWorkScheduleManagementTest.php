<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Enums\ScheduleExceptionType;
use App\Enums\SchoolLevel;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use App\Services\EmployeeWorkScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function uiScheduleDays(WorkShift $shift, array $working = [1, 2, 3, 4, 5], ?SchoolUnit $unit = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => in_array($weekday, $working, true),
        'work_shift_id' => in_array($weekday, $working, true) ? (string) $shift->id : '',
        'school_unit_id' => $unit === null ? '' : (string) $unit->id,
    ])->all();
}

function uiCreateRegularSchedule(Employee $employee, WorkShift $shift): void
{
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        collect(uiScheduleDays($shift))->map(fn (array $day): array => [
            'weekday' => $day['weekday'],
            'is_working_day' => $day['is_working_day'],
            'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'],
            'school_unit_id' => null,
        ])->all(),
        '2026-11-18',
        null,
        'Jadwal reguler',
    );
}

function uiCreateGroupSchedule(AttendanceGroup $group, WorkShift $shift, string $effectiveFrom = '2026-01-01'): void
{
    $revisionKey = (string) Str::uuid();

    foreach (range(1, 7) as $weekday) {
        AttendanceGroupWorkSchedule::factory()->create([
            'attendance_group_id' => $group->id,
            'weekday' => $weekday,
            'is_working_day' => true,
            'work_shift_id' => $shift->id,
            'effective_from' => $effectiveFrom,
            'revision_key' => $revisionKey,
        ]);
    }
}

/** @return Collection<int, EmployeeWorkSchedule> */
function uiCreateScheduleRevision(Employee $employee, WorkShift $shift, string $effectiveFrom, ?string $effectiveUntil = null): Collection
{
    return app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        collect(uiScheduleDays($shift))->map(fn (array $day): array => [
            'weekday' => $day['weekday'],
            'is_working_day' => $day['is_working_day'],
            'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'],
            'school_unit_id' => null,
        ])->all(),
        $effectiveFrom,
        $effectiveUntil,
        'Jadwal reguler',
    );
}

function uiRevisionKey(Employee $employee, ?string $effectiveFrom = null): string
{
    return (string) EmployeeWorkSchedule::query()
        ->where('employee_id', $employee->id)
        ->when($effectiveFrom !== null, fn ($query): mixed => $query->whereDate('effective_from', $effectiveFrom))
        ->orderBy('id')
        ->value('revision_key');
}

function scheduleDialogCount(string $html): int
{
    return substr_count($html, 'role="dialog"');
}

/** @return array{selected:?string, options:list<string>} */
function renderedWeeklySelect(string $html, string $testId): array
{
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $select = $xpath->query('//select[@data-testid="'.$testId.'"]')->item(0);

    if (! $select instanceof DOMElement) {
        return ['selected' => null, 'options' => []];
    }

    $selected = null;
    $options = [];

    foreach ($select->getElementsByTagName('option') as $option) {
        $options[] = $option->getAttribute('value');

        if ($option->hasAttribute('selected')) {
            $selected = $option->getAttribute('value');
        }
    }

    return ['selected' => $selected, 'options' => $options];
}

it('protects schedule routes for admin roles only', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('employee-schedules.index'))->assertRedirect(route('login'));

        return;
    }

    $user = User::factory()->create([
        'role' => $actor,
        'school_level' => $actor === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create(['user_id' => $user->id, 'joined_at' => '2025-01-01']);
    }

    $response = $this->actingAs($user)->get(route('employee-schedules.index'));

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

it('creates seven weekly rows with nonworking weekend through preview confirmation', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Jadwal guru Senin sampai Jumat')
        ->call('previewWeekly')
        ->assertSet('isWeeklyPreviewOpen', true)
        ->call('saveWeekly')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Jadwal berhasil dibuat.', type: 'success');

    $rows = EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->get();
    expect($rows)->toHaveCount(7)
        ->and($rows->where('is_working_day', false))->toHaveCount(2)
        ->and($rows->pluck('revision_key')->unique())->toHaveCount(1);
});

it('revises weekly schedule and retains old rows and actor history', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $oldShift = WorkShift::factory()->create(['code' => 'LAMA']);
    $newShift = WorkShift::factory()->create(['code' => 'BARU']);
    uiCreateRegularSchedule($employee, $oldShift);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($newShift, [1, 2, 3, 4, 5, 6]))
        ->set('effectiveFrom', '2026-12-01')
        ->set('weeklyReason', 'Mulai masuk Sabtu')
        ->call('previewWeekly')
        ->call('saveWeekly')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Jadwal berhasil diubah.', type: 'success');

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(14)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->whereDate('effective_until', '2026-12-01')->count())->toBe(7)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('created_by', $admin->id)->count())->toBe(7);
});

it('shows service validation for overlap and unit shift manipulation without partial rows', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $otherUnit->id,
        'effective_from' => '2026-01-01',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift, [1, 2, 3, 4, 5], $otherUnit))
        ->set('effectiveFrom', '2026-12-01')
        ->set('weeklyReason', 'Manipulasi unit')
        ->call('previewWeekly');

    $component->call('saveWeekly')->assertHasErrors(['weeklyDays.0.work_shift_id']);
    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $global = WorkShift::factory()->create();
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        collect(uiScheduleDays($global))->map(fn (array $day): array => [
            'weekday' => $day['weekday'], 'is_working_day' => $day['is_working_day'], 'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'], 'school_unit_id' => null,
        ])->all(),
        '2026-12-01',
        '2027-01-01',
        'Future',
    );

    $overlap = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($global))
        ->set('effectiveFrom', '2026-12-15')
        ->set('effectiveUntil', '2027-01-15')
        ->set('weeklyReason', 'Overlap')
        ->call('previewWeekly');

    $overlap->call('saveWeekly')->assertHasErrors(['effective_from']);
    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('does not duplicate a weekly schedule for a multi unit employee', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    foreach (SchoolUnit::factory()->count(2)->create() as $unit) {
        EmployeeUnit::factory()->create(['employee_id' => $employee->id, 'school_unit_id' => $unit->id, 'effective_from' => '2026-01-01']);
    }
    $shift = WorkShift::factory()->create();

    Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Tetap satu jadwal')->call('previewWeekly')->call('saveWeekly');

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('creates Saturday additional replace day off and overnight exception previews', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $regular = WorkShift::factory()->create();
    $replacement = WorkShift::factory()->create(['code' => 'GANTI', 'start_time' => '10:00:00', 'end_time' => '18:00:00']);
    uiCreateRegularSchedule($employee, $regular);
    $component = Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openExceptionEditor')
        ->set('exceptionDate', '2026-11-21')
        ->set('exceptionType', ScheduleExceptionType::Additional->value)
        ->set('exceptionUsesCustomTime', true)
        ->set('exceptionStartTime', '23:00')
        ->set('exceptionEndTime', '07:00')
        ->set('exceptionEndsNextDay', true)
        ->set('exceptionReason', 'Sabtu guru pilihan')
        ->call('previewException')
        ->assertSet('exceptionBeforePreview.is_working_day', false)
        ->assertSet('exceptionAfterPreview.is_working_day', true)
        ->call('saveException');

    $component->call('openExceptionEditor')
        ->set('exceptionDate', '2026-11-23')
        ->set('exceptionType', ScheduleExceptionType::Replace->value)
        ->set('exceptionShiftId', (string) $replacement->id)
        ->set('exceptionReason', 'Pergantian shift satpam')
        ->call('previewException')->call('saveException');

    $component->call('openExceptionEditor')
        ->set('exceptionDate', '2026-11-24')
        ->set('exceptionType', ScheduleExceptionType::DayOff->value)
        ->set('exceptionReason', 'Hari libur khusus')
        ->call('previewException')->call('saveException');

    expect(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(3)
        ->and(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-21')['scheduled_end_at']->toDateTimeString())->toBe('2026-11-22 07:00:00')
        ->and(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-23')['work_shift_id'])->toBe($replacement->id)
        ->and(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-24')['is_working_day'])->toBeFalse();
});

it('supersedes an active exception instead of creating two active obligations', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    $original = ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)->call('openExceptionEditor')
        ->set('exceptionDate', '2026-11-23')->set('exceptionType', ScheduleExceptionType::Replace->value)
        ->set('exceptionShiftId', (string) $shift->id)->set('exceptionReason', 'Tetap masuk')
        ->call('previewException')->call('saveException');

    expect($original->fresh()?->voided_at)->not->toBeNull()
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->active()->count())->toBe(1);
});

it('filters searches paginates previews and keeps list queries bounded', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create(['code' => 'FILTER']);
    $target = Employee::factory()->create(['name' => 'Nama Target', 'employee_number' => 'TARGET-01', 'employment_type' => EmploymentType::Teacher, 'joined_at' => '2025-01-01']);
    EmployeeUnit::factory()->create(['employee_id' => $target->id, 'school_unit_id' => $unit->id, 'effective_from' => '2026-01-01', 'is_primary' => true]);
    Employee::factory()->count(12)->create(['joined_at' => '2025-01-01']);
    $component = Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class)
        ->set('search', 'TARGET-01')->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('unitFilter', (string) $unit->id)->assertSee('Nama Target');
    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->call('$refresh');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($component->viewData('employees')->total())->toBe(1)
        ->and(Livewire::actingAs($admin)->test(EmployeeWorkScheduleManagement::class)->viewData('employees')->perPage())->toBe(10)
        ->and($component->viewData('resolvedSchedules')->get($target->id)['source_type'])->toBe('none')
        ->and($queryCount)->toBeLessThanOrEqual(20);
});

it('shows schedule navigation only to admin roles and rejects direct employee actions', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employeeUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
    Employee::factory()->create(['user_id' => $employeeUser->id, 'joined_at' => '2025-01-01']);

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertSee('href="'.route('employee-schedules.index').'"', false)
        ->assertSee('href="'.route('work-shifts.index').'"', false);
    $this->actingAs($employeeUser)->get(route('employee.home'))
        ->assertDontSee('Jadwal Kerja', false)
        ->assertDontSee('Master Shift', false);

    Livewire::actingAs($employeeUser)
        ->test(EmployeeWorkScheduleManagement::class)
        ->assertForbidden();
});

it('groups routine template and bulk navigation while individual changes stay on calendar dates', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    $beforeSchedules = EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->orderBy('id')->get()->toArray();
    $beforeExceptions = ScheduleException::query()->where('employee_id', $employee->id)->orderBy('id')->get()->toArray();

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSeeHtml('data-testid="special-schedule-menu"')
        ->assertSee('Jadwal Khusus')
        ->assertSee('Jadwal Rutin')
        ->assertSee('Atur pola mingguan berulang.')
        ->assertDontSeeHtml('data-testid="special-schedule-individual"')
        ->assertDontSee('Ubah jadwal pada tanggal tertentu.')
        ->assertSee('Alat Bantu Jadwal Rutin')
        ->assertSee('Template Jadwal')
        ->assertSee('Simpan pola untuk digunakan lagi.')
        ->assertSee('Terapkan ke Banyak Pegawai')
        ->assertSee('Terapkan template ke beberapa pegawai.')
        ->assertSee('href="'.route('schedule-templates.index').'"', false)
        ->assertSee('href="'.route('bulk-schedule-assignments.index').'"', false)
        ->assertSeeHtml('w-[min(22rem,calc(100vw-2rem))]')
        ->assertDontSeeHtml('min-w-[22rem]')
        ->call('setActiveSection', 'routine')
        ->assertSet('activeSection', 'routine')
        ->assertSet('isWeeklyFormOpen', false)
        ->assertSet('isExceptionFormOpen', false)
        ->assertSee('Atur Jadwal Rutin')
        ->call('openWeeklyEditor')
        ->assertSet('isWeeklyFormOpen', true)
        ->assertSet('isExceptionFormOpen', false)
        ->assertSeeHtml('data-testid="schedule-modal"');

    expect(scheduleDialogCount($component->html()))->toBe(1);

    $component
        ->call('closeScheduleModal')
        ->call('setActiveSection', 'calendar')
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSet('selectedDate', '2026-11-20')
        ->assertSet('isWeeklyFormOpen', false)
        ->assertSet('isExceptionFormOpen', false)
        ->assertSee('Ganti Shift')
        ->assertSee('Libur Khusus')
        ->call('openExceptionEditor', 'replace')
        ->assertSet('isWeeklyFormOpen', false)
        ->assertSet('isExceptionFormOpen', true)
        ->assertSet('exceptionDate', '2026-11-20')
        ->assertSee('Ganti Shift')
        ->assertSeeHtml('data-testid="schedule-modal"');

    expect(scheduleDialogCount($component->html()))->toBe(1);

    $component
        ->call('closeScheduleModal')
        ->call('setActiveSection', 'special')
        ->assertSet('activeSection', 'special')
        ->assertSee('Jadwal Individu')
        ->assertSee('Pilih tanggal pada tab Kalender')
        ->call('setActiveSection', 'history')
        ->assertSet('activeSection', 'history')
        ->assertSee('Riwayat Perubahan');

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->orderBy('id')->get()->toArray())->toBe($beforeSchedules)
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->orderBy('id')->get()->toArray())->toBe($beforeExceptions)
        ->and(app(EmployeeScheduleResolver::class)->resolve($employee, '2026-11-20')['source_type'])->toBe('weekly_schedule');
});

it('renders a monday first monthly calendar and navigates months and selected dates', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id);

    $calendarDays = $component->viewData('calendarDays');

    expect($calendarDays)->toHaveCount(42)
        ->and($calendarDays->first()['date'])->toBe('2026-10-26')
        ->and($calendarDays->last()['date'])->toBe('2026-12-06');

    $component
        ->call('selectCalendarDate', '2026-11-21')
        ->assertSet('selectedDate', '2026-11-21')
        ->call('nextMonth')
        ->assertSet('calendarMonth', '2026-12')
        ->assertSet('selectedDate', '2026-12-01')
        ->call('previousMonth')
        ->assertSet('calendarMonth', '2026-11');
});

it('distinguishes working regular off unscheduled and special calendar labels', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-21',
    ]);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-24',
        'exception_type' => ScheduleExceptionType::DayOff,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('Masuk')
        ->assertSee('Libur')
        ->assertSee('Jadwal Khusus · Rutin')
        ->assertSee('Jadwal Khusus · Individu (Jadwal Tambahan)')
        ->assertSee('Jadwal Khusus · Individu (Libur Khusus)');
    $days = $component->viewData('calendarDays')->keyBy('date');

    expect($days['2026-11-18']['status_label'])->toBe('Masuk')
        ->and($days['2026-11-18']['source_label'])->toBe('Jadwal Khusus · Rutin')
        ->and($days['2026-11-21']['status_label'])->toBe('Masuk')
        ->and($days['2026-11-21']['source_label'])->toBe('Jadwal Khusus · Individu (Jadwal Tambahan)')
        ->and($days['2026-11-22']['status_label'])->toBe('Libur')
        ->and($days['2026-11-24']['status_label'])->toBe('Libur')
        ->and($days['2026-11-24']['source_label'])->toBe('Jadwal Khusus · Individu (Libur Khusus)');

    $withoutSchedule = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unscheduled = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $withoutSchedule->id)
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSee('Belum Dijadwalkan')
        ->call('openExceptionEditor')
        ->assertHasErrors(['selectedDate']);

    $unscheduledDays = $unscheduled->viewData('calendarDays')->keyBy('date');

    expect($unscheduledDays['2026-11-20']['status_key'])->toBe('unscheduled')
        ->and($unscheduledDays['2026-11-20']['status_label'])->toBe('Belum Dijadwalkan')
        ->and($unscheduledDays['2026-11-20']['status_label'])->not->toBe('Libur');

    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($unscheduled->html());
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);

    foreach (['calendar-status-legend-badge', 'calendar-status-badge', 'agenda-status-badge', 'selected-date-status-badge'] as $testId) {
        $badges = $xpath->query('//*[@data-testid="'.$testId.'"]');

        expect($badges->length)->toBeGreaterThan(0);

        foreach ($badges as $badge) {
            $classes = ' '.$badge->attributes?->getNamedItem('class')?->nodeValue.' ';

            expect($classes)
                ->toContain(' inline-flex ')
                ->toContain(' items-center ')
                ->toContain(' whitespace-nowrap ')
                ->not->toContain(' truncate ')
                ->not->toContain(' overflow-x-auto ');
        }
    }

    expect($unscheduled->get('isExceptionFormOpen'))->toBeFalse();
});

it('shows effective group metadata and schedule sources without changing resolver fallback', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create(['name' => 'Yayasan']);
    $employee = Employee::factory()->create([
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2025-01-01',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'is_primary' => true,
        'effective_from' => '2025-01-01',
    ]);
    $group = AttendanceGroup::factory()->create([
        'name' => 'Guru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);
    $groupShift = WorkShift::factory()->create();
    $individualShift = WorkShift::factory()->create();
    uiCreateGroupSchedule($group, $groupShift);
    uiCreateScheduleRevision($employee, $individualShift, '2026-11-18', '2026-11-20');
    AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'work_date' => '2026-11-21',
        'rule_type' => AttendanceGroupDateRuleType::Holiday,
    ]);
    $before = [
        'group_schedules' => AttendanceGroupWorkSchedule::query()->orderBy('id')->get()->toArray(),
        'individual_schedules' => EmployeeWorkSchedule::query()->orderBy('id')->get()->toArray(),
        'date_rules' => AttendanceGroupDateRule::query()->orderBy('id')->get()->toArray(),
    ];

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSee('JENIS PEGAWAI')
        ->assertSee('Karyawan')
        ->assertSee('UNIT UTAMA')
        ->assertSee('Yayasan')
        ->assertSee('KELOMPOK ABSENSI')
        ->assertSee('Guru')
        ->call('selectCalendarDate', '2026-11-18')
        ->assertSee('Jadwal Khusus · Rutin')
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSee('Jadwal Kelompok · Guru')
        ->call('selectCalendarDate', '2026-11-21')
        ->assertSee('Jadwal Kelompok · Aturan Tanggal · Guru')
        ->assertDontSee('Jadwal Khusus · Individu (Libur Khusus)');
    $days = $component->viewData('calendarDays')->keyBy('date');

    expect($days['2026-11-18']['source_label'])->toBe('Jadwal Khusus · Rutin')
        ->and($days['2026-11-20']['source_label'])->toBe('Jadwal Kelompok')
        ->and($days['2026-11-20']['status_label'])->toBe('Masuk')
        ->and($days['2026-11-21']['source_label'])->toBe('Jadwal Kelompok · Aturan Tanggal')
        ->and($days['2026-11-21']['status_label'])->toBe('Libur')
        ->and([
            'group_schedules' => AttendanceGroupWorkSchedule::query()->orderBy('id')->get()->toArray(),
            'individual_schedules' => EmployeeWorkSchedule::query()->orderBy('id')->get()->toArray(),
            'date_rules' => AttendanceGroupDateRule::query()->orderBy('id')->get()->toArray(),
        ])->toBe($before);
});

it('explains regular groups without effective schedules but not shift groups', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $regularEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $regularGroup = AttendanceGroup::factory()->create([
        'name' => 'TU',
        'schedule_mode' => AttendanceScheduleMode::Regular,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $regularEmployee->id,
        'attendance_group_id' => $regularGroup->id,
        'effective_from' => '2026-01-01',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $regularEmployee->id)
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSee('Kelompok Absensi TU belum memiliki Jadwal Kelompok efektif pada tanggal terpilih.')
        ->assertSee('Belum Dijadwalkan');

    $shiftEmployee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shiftGroup = AttendanceGroup::factory()->shift()->create(['name' => 'Satpam']);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $shiftEmployee->id,
        'attendance_group_id' => $shiftGroup->id,
        'effective_from' => '2026-01-01',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $shiftEmployee->id)
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSee('KELOMPOK ABSENSI')
        ->assertSee('Satpam')
        ->assertSee('Belum Dijadwalkan')
        ->assertDontSee('Kelompok Absensi Satpam belum memiliki Jadwal Kelompok efektif pada tanggal terpilih.')
        ->assertDontSee('Jadwal Kelompok · Satpam');
});

it('uses the historical effective attendance group for the selected calendar date', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $oldGroup = AttendanceGroup::factory()->create([
        'name' => 'Kelompok Lama',
        'schedule_mode' => AttendanceScheduleMode::Regular,
    ]);
    $newGroup = AttendanceGroup::factory()->create([
        'name' => 'Kelompok Baru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $oldGroup->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-11-20',
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $newGroup->id,
        'effective_from' => '2026-11-20',
    ]);
    uiCreateGroupSchedule($oldGroup, WorkShift::factory()->create());
    uiCreateGroupSchedule($newGroup, WorkShift::factory()->create());

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-18')
        ->assertSee('Jadwal Kelompok · Kelompok Lama')
        ->call('selectCalendarDate', '2026-11-20')
        ->assertSee('Jadwal Kelompok · Kelompok Baru');
});

it('shows overnight and replacement details in the calendar', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $regular = WorkShift::factory()->create();
    $night = WorkShift::factory()->overnight()->create([
        'code' => 'MALAM',
        'name' => 'Shift Malam',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    uiCreateRegularSchedule($employee, $regular);
    ScheduleException::factory()->replaceWithShift($night)->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
    ]);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-23')
        ->assertSee('Perubahan Shift')
        ->assertSee('Shift Malam')
        ->assertSee('Lintas Hari');
});

it('builds a before and after weekly preview and rejects changed confirmation payloads', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['name' => 'Reguler']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Jadwal awal')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationAction', 'weekly');

    expect($component->get('weeklyComparison'))->toHaveCount(7)
        ->and($component->get('weeklyComparison.0.before'))->toBe('Belum Dijadwalkan')
        ->and($component->get('weeklyComparison.0.after'))->toContain('Unit: Global')
        ->and($component->get('weeklyComparison.0.after'))->toContain('Shift: '.$shift->code.' — Reguler')
        ->and($component->get('weeklyComparison.0.after'))->toContain('Jam: 07:00–16:00');

    $component
        ->set('weeklyReason', 'Payload diubah setelah preview')
        ->call('saveWeekly')
        ->assertHasErrors(['confirmation']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('consumes confirmation once and rejects a duplicate weekly submit', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Satu kali simpan')
        ->call('previewWeekly')
        ->call('saveWeekly')
        ->assertHasNoErrors();

    $component->call('saveWeekly')->assertHasErrors(['confirmation']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('loads grouped bounded history only when the history tab is active', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id);

    expect($component->viewData('scheduleHistory'))->toBeEmpty();

    $component->call('setActiveSection', 'history');
    $history = $component->viewData('scheduleHistory');

    expect($history)->toHaveCount(7)
        ->and($history->groupBy('revision_key'))->toHaveCount(1);

    for ($revision = 1; $revision <= 10; $revision++) {
        app(EmployeeWorkScheduleService::class)->reviseWeeklySchedule(
            $employee->id,
            collect(uiScheduleDays($shift))->map(fn (array $day): array => [
                'weekday' => $day['weekday'],
                'is_working_day' => $day['is_working_day'],
                'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'],
                'school_unit_id' => null,
            ])->all(),
            CarbonImmutable::parse('2026-11-18')->addDays($revision)->toDateString(),
            null,
            'Perubahan '.$revision,
            $admin->id,
        );
    }

    $component->call('$refresh');

    expect($component->viewData('scheduleHistory'))->toHaveCount(70)
        ->and($component->viewData('scheduleHistory')->groupBy('revision_key'))->toHaveCount(10);
});

it('keeps a full calendar render query bounded and provides a mobile agenda', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->assertSeeHtml('md:hidden')
        ->assertDontSeeHtml('min-w-[820px]');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->call('$refresh');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($component->viewData('calendarDays'))->toHaveCount(42)
        ->and($queryCount)->toBeLessThanOrEqual(25);
});

it('shows Unit Bertugas before Shift Kerja and only offers units covering the schedule period', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $validUnit = SchoolUnit::factory()->create(['code' => 'VALID']);
    $endingUnit = SchoolUnit::factory()->create(['code' => 'ENDING']);
    $futureUnit = SchoolUnit::factory()->create(['code' => 'FUTURE']);
    $unassignedUnit = SchoolUnit::factory()->create(['code' => 'OTHER']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $validUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $endingUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-01',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $futureUnit->id,
        'effective_from' => '2027-01-01',
        'effective_until' => null,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('effectiveFrom', '2026-11-19')
        ->set('effectiveUntil', '')
        ->assertSeeInOrder(['UNIT BERTUGAS', 'SHIFT KERJA'])
        ->assertSee('Semua Unit')
        ->assertSee($validUnit->name)
        ->assertDontSee('VALID — '.$validUnit->name);

    expect($component->viewData('weeklyUnits')->pluck('id')->all())->toBe([$validUnit->id]);
});

it('filters shifts by Unit Bertugas while keeping global shifts available', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP']);
    $sma = SchoolUnit::factory()->create(['code' => 'SMA']);
    foreach ([$smp, $sma] as $unit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
        ]);
    }
    $globalShift = WorkShift::factory()->create(['code' => 'GLOBAL', 'name' => 'Shift Global']);
    $smpShift = WorkShift::factory()->forUnit($smp)->create(['code' => 'SMP-SHIFT', 'name' => 'Shift SMP']);
    $smaShift = WorkShift::factory()->forUnit($sma)->create(['code' => 'SMA-SHIFT', 'name' => 'Shift SMA']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays.0.school_unit_id', (string) $smp->id)
        ->assertSee($globalShift->code.' · Shift Global · 07:00–16:00')
        ->assertSee($smpShift->code.' · Shift SMP · 07:00–16:00')
        ->assertDontSee($smaShift->code.' · Shift SMA · 07:00–16:00');

    $component
        ->set('weeklyDays.0.school_unit_id', '')
        ->assertSee($globalShift->code.' · Shift Global · 07:00–16:00')
        ->assertDontSee($smpShift->code.' · Shift SMP · 07:00–16:00')
        ->assertDontSee($smaShift->code.' · Shift SMA · 07:00–16:00')
        ->assertSee('Pilih unit terlebih dahulu untuk melihat shift unit yang tersedia.');
});

it('resets an incompatible shift after unit changes and preserves a compatible shift', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    foreach ([$firstUnit, $secondUnit] as $unit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $unit->id,
            'effective_from' => '2026-01-01',
        ]);
    }
    $unitShift = WorkShift::factory()->forUnit($firstUnit)->create();
    $globalShift = WorkShift::factory()->create();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays.0.school_unit_id', (string) $firstUnit->id)
        ->set('weeklyDays.0.work_shift_id', (string) $unitShift->id)
        ->set('weeklyDays.0.school_unit_id', (string) $secondUnit->id)
        ->assertSet('weeklyDays.0.work_shift_id', '')
        ->assertSet('weeklyDayNotices.0', 'Shift dikosongkan karena tidak tersedia untuk Unit Bertugas yang dipilih.')
        ->set('weeklyDays.0.work_shift_id', (string) $globalShift->id)
        ->set('weeklyDays.0.school_unit_id', (string) $firstUnit->id)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $globalShift->id);
});

it('copies unit and shift only to checked working days without saving', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $otherShift = WorkShift::factory()->create();
    $days = uiScheduleDays($otherShift, [1, 2, 4, 5]);
    $days[0]['school_unit_id'] = (string) $unit->id;
    $days[0]['work_shift_id'] = (string) $shift->id;
    $days[2]['school_unit_id'] = '';
    $days[2]['work_shift_id'] = (string) $otherShift->id;

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', $days)
        ->set('effectiveFrom', '2026-11-19')
        ->set('effectiveUntil', '')
        ->set('weeklyReason', 'Belum disimpan')
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $shift->id)
        ->assertSet('weeklyDays.1.work_shift_id', (string) $shift->id)
        ->assertSet('weeklyDays.2.is_working_day', false)
        ->assertSet('weeklyDays.2.school_unit_id', '')
        ->assertSet('weeklyDays.2.work_shift_id', (string) $otherShift->id)
        ->assertSet('weeklyDays.3.school_unit_id', (string) $unit->id)
        ->assertSet('weeklyDays.4.work_shift_id', (string) $shift->id)
        ->assertSet('effectiveFrom', '2026-11-19')
        ->assertSet('weeklyReason', 'Belum disimpan')
        ->assertSee('Klik Simpan Jadwal untuk memeriksa konfirmasi.')
        ->call('$refresh')
        ->assertSet('weeklyDays.1.work_shift_id', (string) $shift->id);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('rejects copying from a nonworking day or without a compatible shift', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $otherUnitShift = WorkShift::factory()->forUnit($otherUnit)->create();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->call('copyWeeklyDayToWorkingDays', 6)
        ->assertHasErrors(['weeklyDays.6.is_working_day'])
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->assertHasErrors(['weeklyDays.0.work_shift_id'])
        ->set('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->set('weeklyDays.0.work_shift_id', (string) $otherUnitShift->id)
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->assertHasErrors(['weeklyDays.0.work_shift_id']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('rejects a copied or manipulated unit that does not cover the full period', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $endingUnit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $endingUnit->id,
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-01',
    ]);
    $shift = WorkShift::factory()->create();

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('effectiveFrom', '2026-11-19')
        ->set('effectiveUntil', '')
        ->set('weeklyDays.0.school_unit_id', (string) $endingUnit->id)
        ->set('weeklyDays.0.work_shift_id', (string) $shift->id)
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->assertHasErrors(['weeklyDays.0.school_unit_id']);
});

it('previews copied unit shift and hours then saves only after confirmation', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP Annur']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '06:30:00',
        'end_time' => '14:30:00',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->set('weeklyDays.0.work_shift_id', (string) $shift->id)
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Salin jadwal hari kerja')
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true);

    expect($component->get('weeklyComparison.0.after'))->toContain('Unit: SMP — SMP Annur')
        ->and($component->get('weeklyComparison.0.after'))->toContain('Shift: PAGI — Shift Pagi')
        ->and($component->get('weeklyComparison.0.after'))->toContain('Jam: 06:30–14:30')
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component->call('saveWeekly')->assertHasNoErrors();

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('is_working_day', true)->count())->toBe(5)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('school_unit_id', $unit->id)->count())->toBe(5);
});

it('keeps an existing unit selection when reopening and rerendering a single unit schedule', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $shift = WorkShift::factory()->forUnit($unit)->create();
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        collect(uiScheduleDays($shift, [1, 2, 3, 4, 5], $unit))->map(fn (array $day): array => [
            'weekday' => $day['weekday'],
            'is_working_day' => $day['is_working_day'],
            'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'],
            'school_unit_id' => (int) $day['school_unit_id'],
        ])->all(),
        '2026-11-01',
        null,
        'Jadwal existing',
    );

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->assertSet('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->call('$refresh')
        ->assertSet('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $shift->id)
        ->assertDontSeeHtml('min-w-[820px]');
});

it('renders copied unit and shift selections for every working day before preview', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $otherUnit = SchoolUnit::factory()->create(['code' => 'SMA']);

    foreach ([$unit, $otherUnit] as $assignedUnit) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $assignedUnit->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    $globalShift = WorkShift::factory()->create(['code' => 'GLOBAL']);
    $sourceShift = WorkShift::factory()->forUnit($unit)->create(['code' => 'TEST-PAGI']);
    $incompatibleShift = WorkShift::factory()->forUnit($otherUnit)->create(['code' => 'SMA-PAGI']);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->set('weeklyDays.0.work_shift_id', (string) $sourceShift->id)
        ->call('copyWeeklyDayToWorkingDays', 0);

    foreach (range(0, 4) as $index) {
        $weekday = $index + 1;
        $unitSelect = renderedWeeklySelect($component->html(), 'weekly-unit-'.$weekday);
        $shiftSelect = renderedWeeklySelect($component->html(), 'weekly-shift-'.$weekday);

        $component
            ->assertSet("weeklyDays.$index.school_unit_id", (string) $unit->id)
            ->assertSet("weeklyDays.$index.work_shift_id", (string) $sourceShift->id);
        expect($unitSelect['selected'])->toBe((string) $unit->id)
            ->and($shiftSelect['selected'])->toBe((string) $sourceShift->id)
            ->and($shiftSelect['options'])->toContain((string) $globalShift->id, (string) $sourceShift->id)
            ->and($shiftSelect['options'])->not->toContain((string) $incompatibleShift->id);
    }

    foreach ([5, 6] as $index) {
        $component
            ->assertSet("weeklyDays.$index.is_working_day", false)
            ->assertSet("weeklyDays.$index.school_unit_id", '')
            ->assertSet("weeklyDays.$index.work_shift_id", '');
    }

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component
        ->set('weeklyReason', 'Sinkronisasi tampilan salin')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true)
        ->call('cancelConfirmation')
        ->assertSet('isWeeklyFormOpen', true);

    foreach (range(0, 4) as $index) {
        $weekday = $index + 1;

        expect(renderedWeeklySelect($component->html(), 'weekly-unit-'.$weekday)['selected'])->toBe((string) $unit->id)
            ->and(renderedWeeklySelect($component->html(), 'weekly-shift-'.$weekday)['selected'])->toBe((string) $sourceShift->id)
            ->and($component->get("weeklyComparison.$index.after"))->toContain('Unit: SMP')
            ->and($component->get("weeklyComparison.$index.after"))->toContain('Shift: TEST-PAGI');
    }
});

it('renders a complete weekly confirmation snapshot with employee period and seven day details', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create([
        'name' => 'Ahmad Testing',
        'employee_number' => 'TEST001',
        'joined_at' => '2025-01-01',
    ]);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP Annur']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $oldShift = WorkShift::factory()->create(['code' => 'LAMA', 'name' => 'Shift Lama']);
    $newShift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'TEST-PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    uiCreateRegularSchedule($employee, $oldShift);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($newShift, [1, 2, 3, 4, 5], $unit))
        ->set('effectiveFrom', '2026-12-01')
        ->set('effectiveUntil', '2027-01-01')
        ->set('weeklyReason', 'Penetapan jadwal rutin')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.title', 'Simpan Jadwal Rutin?')
        ->assertSet('confirmationSummary.employee', 'Ahmad Testing (TEST001)')
        ->assertSet('confirmationSummary.period', '01-12-2026 — 01-01-2027')
        ->assertSet('confirmationSummary.reason', 'Penetapan jadwal rutin')
        ->assertSee('Rincian Senin–Minggu')
        ->assertSee('Ahmad Testing (TEST001)')
        ->assertSee('TEST-PAGI — Shift Pagi')
        ->assertSee('Jam: 07:00–15:00')
        ->assertSee('Penetapan jadwal rutin')
        ->assertSeeHtml('max-h-[calc(100dvh-2rem)]')
        ->assertSeeHtml('overflow-y-auto')
        ->assertSeeHtml('overflow-x-hidden');

    $details = $component->get('confirmationSummary.details');

    expect($details)->toHaveCount(7)
        ->and($details[0]['day'])->toBe('Senin')
        ->and($details[0]['before'])->toContain('Shift: LAMA — Shift Lama')
        ->and($details[0]['after'])->toContain('Unit: SMP — SMP Annur')
        ->and($details[0]['after'])->toContain('Shift: TEST-PAGI — Shift Pagi')
        ->and($details[0]['after'])->toContain('Jam: 07:00–15:00')
        ->and($details[5]['after'])->toBe('Libur Reguler')
        ->and($details[6]['after'])->toBe('Libur Reguler')
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('renders actual special schedule confirmation details without mutating the database', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create([
        'name' => 'Satpam Testing',
        'employee_number' => 'SAT001',
        'joined_at' => '2025-01-01',
    ]);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP Annur']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $regularShift = WorkShift::factory()->create(['code' => 'REG', 'name' => 'Reguler']);
    $replacementShift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'MALAM',
        'name' => 'Shift Malam',
        'start_time' => '19:00:00',
        'end_time' => '07:00:00',
        'ends_next_day' => true,
    ]);
    uiCreateRegularSchedule($employee, $regularShift);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('selectCalendarDate', '2026-11-23')
        ->call('openExceptionEditor', ScheduleExceptionType::Replace->value)
        ->set('exceptionUnitId', (string) $unit->id)
        ->set('exceptionShiftId', (string) $replacementShift->id)
        ->set('exceptionReason', 'Pergantian jaga malam')
        ->call('previewException')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.title', 'Simpan Jadwal Khusus?')
        ->assertSet('confirmationSummary.employee', 'Satpam Testing (SAT001)')
        ->assertSet('confirmationSummary.change_type', 'Ganti Shift')
        ->assertSet('confirmationSummary.unit', 'SMP — SMP Annur')
        ->assertSet('confirmationSummary.shift', 'MALAM — Shift Malam')
        ->assertSee('Pergantian jaga malam')
        ->assertSee('19:00')
        ->assertSee('07:00');

    expect($component->get('confirmationSummary.before'))->toContain('Bekerja · Global · REG — Reguler')
        ->and($component->get('confirmationSummary.after'))->toContain('Perubahan Shift · SMP — SMP Annur · MALAM — Shift Malam')
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('renders the cancelled exception and effective weekly schedule in void confirmation', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create([
        'name' => 'Pegawai Void',
        'employee_number' => 'VOID001',
        'joined_at' => '2025-01-01',
    ]);
    $regularShift = WorkShift::factory()->create(['code' => 'REG', 'name' => 'Reguler']);
    $replacementShift = WorkShift::factory()->create(['code' => 'GANTI', 'name' => 'Shift Pengganti']);
    uiCreateRegularSchedule($employee, $regularShift);
    $exception = ScheduleException::factory()->replaceWithShift($replacementShift)->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
        'reason' => 'Pergantian sementara',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('requestVoidException', $exception->id)
        ->assertSet('isVoidFormOpen', true)
        ->set('voidReason', 'Kembali ke jadwal rutin')
        ->call('previewVoidException')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.title', 'Batalkan Jadwal Khusus?')
        ->assertSet('confirmationSummary.employee', 'Pegawai Void (VOID001)')
        ->assertSet('confirmationSummary.change_type', 'Ganti Shift')
        ->assertSee('JADWAL YANG DIBATALKAN')
        ->assertSee('SETELAH PEMBATALAN')
        ->assertSee('Kembali ke jadwal rutin');

    expect($component->get('confirmationSummary.before'))->toContain('GANTI — Shift Pengganti')
        ->and($component->get('confirmationSummary.after'))->toContain('REG — Reguler')
        ->and($exception->fresh()?->voided_at)->toBeNull();
});

it('does not open confirmation when weekly preview validation fails', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyReason', '')
        ->call('previewWeekly')
        ->assertHasErrors(['weeklyReason'])
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('confirmationSummary', []);
});

it('rejects saving when the server confirmation snapshot is empty', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Snapshot wajib tersedia')
        ->call('previewWeekly');
    $token = $component->get('confirmationToken');
    $sessionKey = 'schedule-confirmation.'.$admin->id.'.'.$token;
    $snapshot = session()->get($sessionKey);
    $snapshot['summary'] = [];
    session()->put($sessionKey, $snapshot);

    $component
        ->call('saveWeekly')
        ->assertHasErrors(['confirmation'])
        ->assertSet('isConfirmationOpen', false)
        ->assertSee('Pratinjau jadwal tidak tersedia. Silakan periksa kembali jadwal.');

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('rejects an expired confirmation token and requires a new preview', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Token kedaluwarsa')
        ->call('previewWeekly');
    $token = $component->get('confirmationToken');
    $sessionKey = 'schedule-confirmation.'.$admin->id.'.'.$token;
    $snapshot = session()->get($sessionKey);
    $snapshot['expires_at'] = now()->subSecond()->timestamp;
    session()->put($sessionKey, $snapshot);

    $component
        ->call('saveWeekly')
        ->assertHasErrors(['confirmation'])
        ->assertSet('confirmationToken', null)
        ->assertSet('isConfirmationOpen', false);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});

it('uses Simpan Jadwal to open confirmation without rendering the large inline preview', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create([
        'name' => 'Pegawai Alur Ringkas',
        'employee_number' => 'RINGKAS01',
        'joined_at' => '2025-01-01',
    ]);
    $shift = WorkShift::factory()->create(['code' => 'PAGI', 'name' => 'Shift Pagi']);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->assertSee('Simpan Jadwal')
        ->assertSeeHtml('wire:click="previewWeekly"')
        ->assertDontSee('Preview & Konfirmasi')
        ->assertDontSee('Preview Perubahan Jadwal')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Alur simpan yang lebih ringkas')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.employee', 'Pegawai Alur Ringkas (RINGKAS01)')
        ->assertSee('Simpan Jadwal Rutin?')
        ->assertSee('Alur simpan yang lebih ringkas')
        ->assertDontSee('Preview Perubahan Jadwal');

    expect($component->get('weeklyComparison'))->toHaveCount(7)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component
        ->call('cancelConfirmation')
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $shift->id);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component
        ->call('previewWeekly')
        ->call('saveWeekly')
        ->assertHasNoErrors();

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('offers Edit Akhiri and Hapus only for revisions supported by the service contract', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateScheduleRevision($employee, $shift, '2026-11-18', '2026-12-01');
    uiCreateScheduleRevision($employee, $shift, '2026-12-01');
    $activeKey = uiRevisionKey($employee, '2026-11-18');
    $futureKey = uiRevisionKey($employee, '2026-12-01');

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->assertSee('Edit Jadwal')
        ->assertSee('Akhiri Jadwal')
        ->assertSee('Hapus Jadwal');

    $revisions = $component->viewData('routineRevisions')->keyBy('revision_key');

    expect($revisions[$activeKey]['can_edit'])->toBeTrue()
        ->and($revisions[$activeKey]['can_end'])->toBeTrue()
        ->and($revisions[$activeKey]['can_cancel'])->toBeFalse()
        ->and($revisions[$futureKey]['can_edit'])->toBeTrue()
        ->and($revisions[$futureKey]['can_end'])->toBeFalse()
        ->and($revisions[$futureKey]['can_cancel'])->toBeTrue();
});

it('rejects a stale edit preview when the revision changes after preview', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $oldShift = WorkShift::factory()->create(['code' => 'LAMA']);
    $newShift = WorkShift::factory()->create(['code' => 'BARU']);
    uiCreateRegularSchedule($employee, $oldShift);
    $revisionKey = uiRevisionKey($employee);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($newShift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Perubahan baru')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true);

    app(EmployeeWorkScheduleService::class)->endRevision(
        $employee->id,
        $revisionKey,
        '2026-11-20',
        'Perubahan dari proses lain',
    );

    $component->call('saveWeekly')->assertHasErrors(['confirmation']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('work_shift_id', $newShift->id)->count())->toBe(0);
});

it('rejects an edit whose start date falls outside the revision being edited', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateScheduleRevision($employee, $shift, '2026-12-01', '2026-12-03');
    $revisionKey = uiRevisionKey($employee);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('editRevision', $revisionKey)
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-12-03')
        ->set('weeklyReason', 'Di luar periode')
        ->call('previewWeekly')
        ->assertHasErrors(['effectiveFrom']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('rejects cross employee revision keys for edit end and hapus actions', function (string $action) {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $owner = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $other = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($owner, $shift);
    uiCreateScheduleRevision($other, $shift, '2026-12-01');
    $otherKey = uiRevisionKey($other);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $owner->id)
        ->call($action, $otherKey)
        ->assertForbidden();
})->with([
    'edit' => ['editRevision'],
    'akhiri' => ['openEndEditor'],
    'hapus' => ['openCancelEditor'],
]);

it('ends an open ended revision forward only and keeps exceptions and history', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
        'exception_type' => ScheduleExceptionType::DayOff,
        'reason' => 'Libur khusus tetap berlaku',
    ]);
    $revisionKey = uiRevisionKey($employee);
    $resolver = app(EmployeeScheduleResolver::class);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->call('openEndEditor', $revisionKey)
        ->assertSet('endEffectiveUntil', '2026-11-19')
        ->set('endReason', 'Kontrak jadwal selesai')
        ->call('previewEnd')
        ->assertSet('confirmationAction', 'end')
        ->assertSee('Berhenti mulai')
        ->assertSee('23-11-2026')
        ->assertSee('Jadwal Khusus tetap dapat berlaku')
        ->call('confirmEnd')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Jadwal berhasil diakhiri.', type: 'success');

    $rows = EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->get();

    expect($rows)->toHaveCount(7)
        ->and($rows->every(fn (EmployeeWorkSchedule $row): bool => $row->effective_until->toDateString() === '2026-11-19'))->toBeTrue()
        ->and($rows->every(fn (EmployeeWorkSchedule $row): bool => $row->ended_by === $admin->id))->toBeTrue()
        ->and($rows->every(fn (EmployeeWorkSchedule $row): bool => $row->cancellation_reason === 'Kontrak jadwal selesai'))->toBeTrue()
        ->and($resolver->resolve($employee, '2026-11-18')['work_shift_id'])->toBe($shift->id)
        ->and($resolver->resolve($employee, '2026-11-20')['source_type'])->toBe('none')
        ->and($resolver->resolve($employee, '2026-11-23')['source_type'])->toBe('day_off')
        ->and(ScheduleException::query()->where('employee_id', $employee->id)->active()->count())->toBe(1);
});

it('explains the earliest valid stop date and prevents ending a revision twice', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    $revisionKey = uiRevisionKey($employee);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openEndEditor', $revisionKey)
        ->set('endEffectiveUntil', '2026-11-18')
        ->set('endReason', 'Terlalu awal')
        ->call('previewEnd')
        ->assertHasErrors(['endEffectiveUntil'])
        ->assertSee('Jadwal paling cepat dapat dihentikan mulai besok.');

    $component
        ->set('endEffectiveUntil', '2026-11-19')
        ->set('endReason', 'Mulai besok')
        ->call('previewEnd')
        ->assertSet('confirmationAction', 'end')
        ->call('confirmEnd')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Jadwal berhasil diakhiri.', type: 'success');

    $component->call('openEndEditor', $revisionKey)->assertHasErrors(['managedRevision']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7);
});

it('cancels only a future revision and keeps history while independent exceptions still apply', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateScheduleRevision($employee, $shift, '2026-11-18', '2026-12-01');
    $future = uiCreateScheduleRevision($employee, $shift, '2026-12-01');
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-05',
        'exception_type' => ScheduleExceptionType::DayOff,
        'reason' => 'Libur khusus mandiri',
    ]);
    $futureKey = $future->first()->revision_key;
    $resolver = app(EmployeeScheduleResolver::class);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->call('openCancelEditor', $futureKey)
        ->assertSee('Hapus Jadwal')
        ->assertSee('05-12-2026')
        ->assertSee('Jadwal Khusus tetap dapat berlaku')
        ->set('cancelReason', 'Rencana dibatalkan')
        ->call('previewCancel')
        ->assertSet('confirmationAction', 'cancel')
        ->call('confirmCancel')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Jadwal berhasil dibatalkan.', type: 'success');

    $cancelled = EmployeeWorkSchedule::query()->where('revision_key', $futureKey)->get();
    $active = EmployeeWorkSchedule::query()->whereDate('effective_from', '2026-11-18')->get();

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(14)
        ->and($cancelled->every(fn (EmployeeWorkSchedule $row): bool => $row->cancelled_at !== null))->toBeTrue()
        ->and($cancelled->every(fn (EmployeeWorkSchedule $row): bool => $row->cancelled_by === $admin->id))->toBeTrue()
        ->and($cancelled->every(fn (EmployeeWorkSchedule $row): bool => $row->cancellation_reason === 'Rencana dibatalkan'))->toBeTrue()
        ->and($active->every(fn (EmployeeWorkSchedule $row): bool => $row->cancelled_at === null))->toBeTrue()
        ->and($resolver->resolve($employee, '2026-12-03')['source_type'])->toBe('none')
        ->and($resolver->resolve($employee, '2026-12-05')['source_type'])->toBe('day_off');
});

it('refuses to hapus active or ended revisions', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create();
    $activeOwner = Employee::factory()->create(['joined_at' => '2025-01-01']);
    uiCreateRegularSchedule($activeOwner, $shift);

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $activeOwner->id)
        ->call('openCancelEditor', uiRevisionKey($activeOwner))
        ->assertHasErrors(['managedRevision']);

    $endedOwner = Employee::factory()->create(['joined_at' => '2025-01-01']);
    uiCreateScheduleRevision($endedOwner, $shift, '2026-11-01', '2026-11-10');

    Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $endedOwner->id)
        ->call('openCancelEditor', uiRevisionKey($endedOwner))
        ->assertHasErrors(['managedRevision']);
});

it('rejects replayed and repeated hapus confirmations', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $future = uiCreateScheduleRevision($employee, $shift, '2026-12-01');

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openCancelEditor', $future->first()->revision_key)
        ->set('cancelReason', 'Dibatalkan sekali')
        ->call('previewCancel')
        ->call('confirmCancel')
        ->assertHasNoErrors();

    $component->call('confirmCancel')->assertHasErrors(['cancelReason']);
    $component->set('cancelReason', 'Percobaan ulang')->call('confirmCancel')->assertHasErrors(['managedRevision']);
    $component->set('cancelReason', 'Percobaan ulang')->call('previewCancel')->assertHasErrors(['managedRevision']);

    expect(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7)
        ->and(EmployeeWorkSchedule::query()->where('revision_key', $future->first()->revision_key)->whereNotNull('cancelled_at')->count())->toBe(7);
});

it('renders routine revisions as compact cards with nowrap badges and horizontal icon actions', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create([
        'code' => 'PAGI',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    uiCreateScheduleRevision($employee, $shift, '2026-11-18', '2026-12-01');
    uiCreateScheduleRevision($employee, $shift, '2026-12-01');

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->assertSeeHtml('data-testid="routine-card"')
        ->assertSeeHtml('data-testid="routine-actions"')
        ->assertSeeHtml('flex shrink-0 items-center gap-2')
        ->assertSeeHtml('whitespace-nowrap')
        ->assertDontSeeHtml('min-w-[720px]')
        ->assertSee('Mulai 18 November 2026')
        ->assertSee('Tanpa batas akhir')
        ->assertSee('Senin–Jumat')
        ->assertSee('Libur Rutin')
        ->assertSee('Dibuat oleh')
        ->assertSee('Aktif')
        ->assertSee('Akan Datang')
        ->assertSee('aria-label="Edit jadwal', false)
        ->assertSee('title="Edit Jadwal"', false)
        ->assertSee('title="Akhiri Jadwal"', false)
        ->assertSee('title="Hapus Jadwal"', false);

    expect(scheduleDialogCount($component->html()))->toBe(0)
        ->and($component->viewData('routineRevisions'))->toHaveCount(2)
        ->and($component->viewData('routineRevisions')->first()['day_groups'])->toHaveCount(2);
});

it('opens Atur Jadwal Rutin in a single responsive modal instead of an inline seven day form', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->assertSeeHtml('wire:click="openWeeklyEditor"')
        ->call('openWeeklyEditor')
        ->assertSet('isWeeklyFormOpen', true)
        ->assertSet('isConfirmationOpen', false)
        ->assertSee('Atur Jadwal Rutin')
        ->assertSeeHtml('data-testid="schedule-modal"')
        ->assertSeeHtml('data-testid="weekly-day-grid"')
        ->assertSeeHtml('grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4')
        ->assertSeeHtml('h-[100dvh]')
        ->assertSeeHtml('max-h-[calc(100dvh-2rem)]')
        ->assertSeeHtml('overflow-y-auto')
        ->assertSeeHtml('overflow-x-hidden')
        ->assertSeeHtml('wire:click="closeScheduleModal"')
        ->assertSeeHtml('wire:click="previewWeekly"')
        ->assertSee('Salin ke Semua Hari Kerja')
        ->assertSeeInOrder(['UNIT BERTUGAS', 'SHIFT KERJA'])
        ->assertDontSeeHtml('min-w-[720px]');

    expect(scheduleDialogCount($component->html()))->toBe(1);

    $component->call('closeScheduleModal')
        ->assertSet('isWeeklyFormOpen', false)
        ->assertSet('isConfirmationOpen', false);

    expect(scheduleDialogCount($component->html()))->toBe(0);
});

it('loads an existing seven day pattern into the edit modal without changing the database', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $shift = WorkShift::factory()->forUnit($unit)->create(['code' => 'TEST-PAGI']);
    app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
        $employee->id,
        collect(uiScheduleDays($shift, [1, 2, 3, 4, 5], $unit))->map(fn (array $day): array => [
            'weekday' => $day['weekday'],
            'is_working_day' => $day['is_working_day'],
            'work_shift_id' => $day['work_shift_id'] === '' ? null : (int) $day['work_shift_id'],
            'school_unit_id' => (int) $day['school_unit_id'],
        ])->all(),
        '2026-11-01',
        null,
        'Jadwal existing',
    );
    $revisionKey = uiRevisionKey($employee);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->call('editRevision', $revisionKey)
        ->assertSet('editingRevisionKey', $revisionKey)
        ->assertSet('isWeeklyFormOpen', true)
        ->assertSet('isEndFormOpen', false)
        ->assertSet('isCancelFormOpen', false)
        ->assertSet('weeklyReason', 'Jadwal existing')
        ->assertSet('weeklyDays.0.school_unit_id', (string) $unit->id)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $shift->id)
        ->assertSet('weeklyDays.5.is_working_day', false)
        ->assertSee('Edit Jadwal Rutin');

    expect(renderedWeeklySelect($component->html(), 'weekly-unit-1')['selected'])->toBe((string) $unit->id)
        ->and(renderedWeeklySelect($component->html(), 'weekly-shift-1')['selected'])->toBe((string) $shift->id)
        ->and(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(7)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->where('work_shift_id', $shift->id)->count())->toBe(5);
});

it('opens Hapus Jadwal Rutin with a required reason and no mutation until confirmation', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    $future = uiCreateScheduleRevision($employee, $shift, '2026-12-01');
    $revisionKey = $future->first()->revision_key;

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->call('openCancelEditor', $revisionKey)
        ->assertSet('isCancelFormOpen', true)
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('cancelReason', '')
        ->assertSee('Hapus Jadwal Rutin?')
        ->assertSee('Jadwal ini belum berlaku. Seluruh penetapan jadwal akan dibatalkan. Riwayat tetap disimpan.')
        ->assertSee('Alasan Penghapusan')
        ->assertSeeHtml('wire:click="previewCancel"')
        ->assertSeeHtml('bg-error');

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('revision_key', $revisionKey)->whereNotNull('cancelled_at')->count())->toBe(0);

    $component->call('closeScheduleModal')
        ->assertSet('isCancelFormOpen', false);

    expect(scheduleDialogCount($component->html()))->toBe(0)
        ->and(EmployeeWorkSchedule::query()->where('revision_key', $revisionKey)->whereNotNull('cancelled_at')->count())->toBe(0);
});

it('opens Akhiri Jadwal Rutin with the stop date and exception warning without mutating', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateRegularSchedule($employee, $shift);
    ScheduleException::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-23',
        'exception_type' => ScheduleExceptionType::DayOff,
        'reason' => 'Libur khusus tetap berlaku',
    ]);
    $revisionKey = uiRevisionKey($employee);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->call('openEndEditor', $revisionKey)
        ->assertSet('isEndFormOpen', true)
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('endEffectiveUntil', '2026-11-19')
        ->assertSee('Akhiri Jadwal Rutin?')
        ->assertSee('sehari sebelum tanggal berhenti')
        ->assertSee('Jadwal Khusus tetap dapat berlaku')
        ->assertSeeHtml('wire:click="previewEnd"');

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->whereNotNull('effective_until')->count())->toBe(0);
});

it('keeps one modal shell through weekly preview and returns to the editor when cancelled', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create(['code' => 'PAGI']);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', 'Alur modal tunggal')
        ->call('previewWeekly')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('isWeeklyFormOpen', true)
        ->assertSee('Simpan Jadwal Rutin?')
        ->assertSee('Rincian Senin–Minggu');

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component->call('cancelConfirmation')
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('isWeeklyFormOpen', true)
        ->assertSet('weeklyDays.0.work_shift_id', (string) $shift->id);

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component->call('closeScheduleModal')
        ->assertSet('isWeeklyFormOpen', false);

    expect(scheduleDialogCount($component->html()))->toBe(0);
});

it('does not show a success toast when modal validation fails and exposes the close handler', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', uiScheduleDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('weeklyReason', '')
        ->call('previewWeekly')
        ->assertHasErrors(['weeklyReason'])
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('isWeeklyFormOpen', true)
        ->assertNotDispatched('annur-toast')
        ->assertSee('closeScheduleModal', false);

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $component->call('closeScheduleModal')
        ->assertSet('isWeeklyFormOpen', false);

    expect(scheduleDialogCount($component->html()))->toBe(0);
});

it('keeps ended and cancelled routine revisions read-only', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $shift = WorkShift::factory()->create();
    uiCreateScheduleRevision($employee, $shift, '2026-11-01', '2026-11-10');
    $future = uiCreateScheduleRevision($employee, $shift, '2026-12-01');
    app(EmployeeWorkScheduleService::class)->cancelFutureRevision(
        $employee->id,
        $future->first()->revision_key,
        'Rencana dibatalkan',
        $admin->id,
    );

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('setActiveSection', 'routine')
        ->assertSee('Berakhir')
        ->assertSee('Dibatalkan')
        ->assertDontSeeHtml('data-testid="routine-action-edit"')
        ->assertDontSeeHtml('data-testid="routine-action-end"')
        ->assertDontSeeHtml('data-testid="routine-action-cancel"');

    $revisions = $component->viewData('routineRevisions');

    foreach ($revisions as $revision) {
        expect($revision['can_edit'])->toBeFalse()
            ->and($revision['can_end'])->toBeFalse()
            ->and($revision['can_cancel'])->toBeFalse();
    }
});

it('keeps copy to working days safe inside the modal without saving', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    $unit = SchoolUnit::factory()->create();
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2026-01-01',
    ]);
    $unitShift = WorkShift::factory()->forUnit($unit)->create();
    $otherShift = WorkShift::factory()->create();
    $days = uiScheduleDays($otherShift, [1, 2, 4, 5]);
    $days[0]['school_unit_id'] = (string) $unit->id;
    $days[0]['work_shift_id'] = (string) $unitShift->id;

    $component = Livewire::actingAs($admin)
        ->test(EmployeeWorkScheduleManagement::class)
        ->call('selectEmployee', $employee->id)
        ->call('openWeeklyEditor')
        ->set('weeklyDays', $days)
        ->call('copyWeeklyDayToWorkingDays', 0)
        ->assertSet('weeklyDays.1.school_unit_id', (string) $unit->id)
        ->assertSet('weeklyDays.1.work_shift_id', (string) $unitShift->id)
        ->assertSet('weeklyDays.2.is_working_day', false)
        ->assertSet('isConfirmationOpen', false)
        ->assertSee('Klik Simpan Jadwal untuk memeriksa konfirmasi.');

    expect(scheduleDialogCount($component->html()))->toBe(1)
        ->and(EmployeeWorkSchedule::query()->where('employee_id', $employee->id)->count())->toBe(0);
});
