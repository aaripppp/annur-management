<?php

use App\Enums\SchoolLevel;
use App\Livewire\WorkShiftManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplateDay;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

it('protects the master shift route by role', function (string $actor, string $expected) {
    if ($actor === 'guest') {
        $this->get(route('work-shifts.index'))->assertRedirect(route('login'));

        return;
    }

    $user = User::factory()->create([
        'role' => $actor,
        'school_level' => $actor === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);

    if ($actor === User::ROLE_EMPLOYEE) {
        Employee::factory()->create(['user_id' => $user->id, 'joined_at' => '2025-01-01']);
    }

    $response = $this->actingAs($user)->get(route('work-shifts.index'));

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

it('creates global and multiple unit shifts through the service boundary', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create();
    $component = Livewire::actingAs($admin)->test(WorkShiftManagement::class);

    $component->call('openCreate')
        ->set('name', 'Reguler Global')
        ->set('startTime', '07:00')
        ->set('endTime', '16:00')
        ->call('save')
        ->assertHasNoErrors();

    foreach ([['S1', '06:00', '14:00', false], ['S2', '14:00', '22:00', false], ['S3', '22:00', '06:00', true]] as [$code, $start, $end, $overnight]) {
        $component->call('openCreate')
            ->set('schoolUnitId', (string) $unit->id)
            ->set('name', 'Shift '.$code)
            ->set('startTime', $start)
            ->set('endTime', $end)
            ->set('endsNextDay', $overnight)
            ->call('save')
            ->assertHasNoErrors();
    }

    expect(WorkShift::query()->whereNull('school_unit_id')->where('code', 'REGULER-GLOBAL')->exists())->toBeTrue()
        ->and(WorkShift::query()->where('school_unit_id', $unit->id)->count())->toBe(3)
        ->and(WorkShift::query()->where('school_unit_id', $unit->id)->pluck('code')->all())->toBe(['SHIFT-S1', 'SHIFT-S2', 'SHIFT-S3']);
});

it('shows a responsive late tolerance field with a fifteen minute create default and a table column', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['late_tolerance_minutes' => 20]);
    $component = Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('openCreate')
        ->assertSet('lateToleranceMinutes', '15')
        ->assertSee('Toleransi Terlambat (menit)')
        ->assertSeeHtml('data-testid="work-shift-late-tolerance-input"')
        ->assertSee('Toleransi')
        ->assertSee('20 menit');
    $blade = file_get_contents(resource_path('views/livewire/work-shift-management.blade.php'));

    expect(strpos($blade, 'Toleransi Terlambat (menit)'))
        ->toBeGreaterThan(strpos($blade, 'Jam Pulang'))
        ->toBeLessThan(strpos($blade, 'Jam pulang berada pada hari berikutnya'))
        ->and($blade)->toContain(
            'type="number" min="0" max="1440" step="1"',
            'class="w-full rounded-lg',
            'max-w-full overflow-x-auto',
        );
});

it('creates global and unit shifts with the submitted late tolerance', function (int $tolerance, bool $withUnit) {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = $withUnit ? SchoolUnit::factory()->create() : null;

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('openCreate')
        ->set('schoolUnitId', $unit === null ? '' : (string) $unit->id)
        ->set('name', 'Shift Toleransi '.$tolerance)
        ->set('startTime', '07:00')
        ->set('endTime', '16:00')
        ->set('lateToleranceMinutes', (string) $tolerance)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('isFormOpen', false);

    $shift = WorkShift::query()->sole();

    expect($shift->late_tolerance_minutes)->toBe($tolerance)
        ->and($shift->school_unit_id)->toBe($unit?->id);
})->with([
    'global zero' => [0, false],
    'unit ten' => [10, true],
    'global fifteen' => [15, false],
    'unit twenty' => [20, true],
    'maximum' => [1440, false],
]);

it('rejects invalid late tolerance in the Livewire form without creating a shift', function (string $tolerance, string $rule) {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('openCreate')
        ->set('name', 'Shift Invalid')
        ->set('startTime', '07:00')
        ->set('endTime', '16:00')
        ->set('lateToleranceMinutes', $tolerance)
        ->call('save')
        ->assertHasErrors(['lateToleranceMinutes' => $rule])
        ->assertSet('isFormOpen', true);

    expect(WorkShift::query()->count())->toBe(0);
})->with([
    'negative' => ['-1', 'between'],
    'decimal' => ['10.5', 'integer'],
    'non numeric' => ['sepuluh', 'integer'],
    'empty' => ['', 'required'],
    'over maximum' => ['1441', 'between'],
]);

it('edits every field on a shift with only attendance history while preserving the attendance snapshot', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create();
    $otherUnit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'SHIFT-LAMA',
        'name' => 'Shift Lama',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'late_tolerance_minutes' => 15,
    ]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->assertSet('lateToleranceMinutes', '15')
        ->set('name', 'Shift Baru')
        ->set('code', 'SHIFT-BARU')
        ->set('lateToleranceMinutes', '20')
        ->set('schoolUnitId', (string) $otherUnit->id)
        ->set('startTime', '09:00')
        ->set('endTime', '18:00')
        ->set('endsNextDay', false)
        ->call('save')
        ->assertHasNoErrors();

    $shift->refresh();

    expect($shift->name)->toBe('Shift Baru')
        ->and($shift->code)->toBe('SHIFT-BARU')
        ->and($shift->late_tolerance_minutes)->toBe(20)
        ->and($shift->school_unit_id)->toBe($otherUnit->id)
        ->and($shift->start_time)->toBe('09:00')
        ->and($shift->end_time)->toBe('18:00')
        ->and($shift->ends_next_day)->toBeFalse()
        ->and($attendance->fresh()?->late_tolerance_minutes)->toBe(15);
});

it('allows an authorized admin to edit tolerance on an inactive shift', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create([
        'is_active' => false,
        'late_tolerance_minutes' => 15,
    ]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('lateToleranceMinutes', '20')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->fresh()?->late_tolerance_minutes)->toBe(20)
        ->and($shift->fresh()?->is_active)->toBeFalse();
});

it('keeps duplicate names safe and rejects an invalid shift range', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $component = Livewire::actingAs($admin)->test(WorkShiftManagement::class);

    foreach (['07:00', '14:00'] as $startTime) {
        $component
            ->call('openCreate')
            ->set('name', 'Pagi')
            ->set('startTime', $startTime)
            ->set('endTime', $startTime === '07:00' ? '14:00' : '22:00')
            ->call('save')
            ->assertHasNoErrors();
    }

    $component
        ->call('openCreate')
        ->set('name', 'Rentang Tidak Valid')
        ->set('startTime', '19:00')
        ->set('endTime', '07:00')
        ->set('endsNextDay', false)
        ->call('save')
        ->assertHasErrors(['endTime']);

    expect(WorkShift::query()->where('name', 'Pagi')->pluck('code')->all())->toBe(['PAGI', 'PAGI-2']);
});

it('opens edit with the existing code and editable code field', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'SD-SHIF-12-JAM', 'name' => 'SD - Shif 12 Jam']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->assertSet('name', 'SD - Shif 12 Jam')
        ->assertSet('code', 'SD-SHIF-12-JAM')
        ->assertSeeHtml('data-testid="work-shift-code-input"')
        ->assertSee('Kode maksimal 30 karakter');
});

it('edits shift name and code independently', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'SD-SHIF-12-JAM', 'name' => 'SD - Shif 12 Jam']);

    $component = Livewire::actingAs($admin)->test(WorkShiftManagement::class);
    $component
        ->call('edit', $shift->id)
        ->set('name', 'SD - Shif Pagi Malam')
        ->set('code', 'SD-SHIF-PAGI-MALAM')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->name)->toBe('SD - Shif Pagi Malam')
        ->and($shift->code)->toBe('SD-SHIF-PAGI-MALAM');

    $component
        ->call('edit', $shift->id)
        ->set('code', 'SD-SHIF-BARU')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->name)->toBe('SD - Shif Pagi Malam')
        ->and($shift->code)->toBe('SD-SHIF-BARU');

    $component
        ->call('edit', $shift->id)
        ->set('name', 'Nama Saja Berubah')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->name)->toBe('Nama Saja Berubah')
        ->and($shift->code)->toBe('SD-SHIF-BARU');
});

it('normalizes an edited code to trimmed uppercase', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'KODE-LAMA']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('code', '  sd-shif-pagi  ')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->code)->toBe('SD-SHIF-PAGI');
});

it('rejects empty oversized and noncanonical edited codes without closing the modal', function (string $code, string $rule) {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'KODE-LAMA']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('code', $code)
        ->call('save')
        ->assertHasErrors(['code' => $rule])
        ->assertSet('isFormOpen', true);

    expect($shift->refresh()->code)->toBe('KODE-LAMA');
})->with([
    'empty' => ['', 'required'],
    'over 30 characters' => [str_repeat('A', 31), 'max'],
    'middle whitespace' => ['KODE BARU', 'regex'],
    'underscore' => ['KODE_BARU', 'regex'],
    'special character' => ['KODE@BARU', 'regex'],
    'leading hyphen' => ['-KODE-BARU', 'regex'],
    'trailing hyphen' => ['KODE-BARU-', 'regex'],
    'repeated hyphen' => ['KODE--BARU', 'regex'],
]);

it('rejects duplicate codes in the same scope and allows the same code in another unit', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    WorkShift::factory()->forUnit($firstUnit)->create(['code' => 'DUPLIKAT']);
    $sameScope = WorkShift::factory()->forUnit($firstUnit)->create(['code' => 'KODE-LAMA']);
    $otherScope = WorkShift::factory()->forUnit($secondUnit)->create(['code' => 'KODE-LAIN']);
    $globalScope = WorkShift::factory()->create(['code' => 'KODE-GLOBAL']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $sameScope->id)
        ->set('code', 'DUPLIKAT')
        ->call('save')
        ->assertHasErrors(['code'])
        ->assertSet('isFormOpen', true);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $otherScope->id)
        ->set('code', 'DUPLIKAT')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $globalScope->id)
        ->set('code', 'DUPLIKAT')
        ->call('save')
        ->assertHasNoErrors();

    expect($sameScope->refresh()->code)->toBe('KODE-LAMA')
        ->and($otherScope->refresh()->code)->toBe('DUPLIKAT')
        ->and($globalScope->refresh()->code)->toBe('DUPLIKAT');
});

it('allows a name-only edit when an existing legacy code is noncanonical', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'LEGACY_CODE', 'name' => 'Nama Lama']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('name', 'Nama Baru')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->refresh()->name)->toBe('Nama Baru')
        ->and($shift->code)->toBe('LEGACY_CODE');
});

it('cancels edited metadata without persisting it', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'KODE-LAMA', 'name' => 'Nama Lama']);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('name', 'Nama Batal')
        ->set('code', 'KODE-BATAL')
        ->call('closeForm')
        ->assertSet('isFormOpen', false);

    expect($shift->refresh()->name)->toBe('Nama Lama')
        ->and($shift->code)->toBe('KODE-LAMA');
});

it('preserves shift identity configuration and historical relations after metadata edit', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'KODE-LAMA',
        'name' => 'Nama Lama',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'ends_next_day' => false,
        'is_active' => false,
    ]);
    $schedule = EmployeeWorkSchedule::factory()->create([
        'school_unit_id' => $unit->id,
        'work_shift_id' => $shift->id,
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create();
    $group = AttendanceGroup::factory()->shift()->create();
    $group->allowedShifts()->attach($shift->id, ['sort_order' => 7]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('name', 'Nama Baru')
        ->set('code', 'KODE-BARU')
        ->call('save')
        ->assertHasNoErrors();

    $shift->refresh();

    expect($shift->id)->toBe($schedule->work_shift_id)
        ->and($shift->school_unit_id)->toBe($unit->id)
        ->and($shift->start_time)->toBe('07:00:00')
        ->and($shift->end_time)->toBe('16:00:00')
        ->and($shift->ends_next_day)->toBeFalse()
        ->and($shift->is_active)->toBeFalse()
        ->and($shift->name)->toBe('Nama Baru')
        ->and($shift->code)->toBe('KODE-BARU')
        ->and($schedule->fresh()->work_shift_id)->toBe($shift->id)
        ->and($attendance->fresh()->work_shift_id)->toBe($shift->id)
        ->and(DB::table('attendance_group_allowed_shifts')
            ->where('attendance_group_id', $group->id)
            ->where('work_shift_id', $shift->id)
            ->value('sort_order'))->toBe(7);
});

it('reauthorizes metadata edits when they are saved', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['code' => 'KODE-LAMA']);
    $component = Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('code', 'KODE-BARU');
    $admin->update(['is_active' => false]);

    $component->call('save')->assertForbidden();

    expect($shift->refresh()->code)->toBe('KODE-LAMA');
});

it('confirms shift status changes without changing historical schedules or attendance', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $schedule = EmployeeWorkSchedule::factory()->create();
    $shift = $schedule->workShift;
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-11-18')->create();
    $originalCode = $shift->code;

    $component = Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('name', 'Nama Baru')
        ->call('save')
        ->call('openStatusConfirmation', $shift->id)
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSet('statusWorkShiftId', $shift->id)
        ->assertSee('Nonaktifkan Shift')
        ->assertSee('Nama Baru')
        ->assertSee('Riwayat penggunaan shift tetap tersimpan.')
        ->assertSeeHtml('data-testid="work-shift-status-modal"')
        ->assertSeeHtml('w-full max-w-lg')
        ->assertSeeHtml('flex flex-col-reverse gap-3');

    expect($shift->refresh()->is_active)->toBeTrue();

    $component->call('closeStatusConfirmation')->assertSet('isStatusConfirmationOpen', false);

    expect($shift->refresh()->is_active)->toBeTrue();

    $component
        ->call('openStatusConfirmation', $shift->id)
        ->call('confirmStatusChange')
        ->assertHasNoErrors()
        ->assertSet('isStatusConfirmationOpen', false);

    expect($shift->refresh()->code)->toBe($originalCode)
        ->and($shift->start_time)->toBe('07:00:00')
        ->and($shift->end_time)->toBe('16:00:00')
        ->and($shift->is_active)->toBeFalse()
        ->and($schedule->fresh())->not->toBeNull()
        ->and($attendance->fresh())->not->toBeNull();

    $component
        ->call('openStatusConfirmation', $shift->id)
        ->assertSee('Aktifkan Shift')
        ->assertSee('Shift ini akan diaktifkan kembali')
        ->call('confirmStatusChange')
        ->call('confirmStatusChange')
        ->assertHasNoErrors();

    expect($shift->refresh()->is_active)->toBeTrue()
        ->and(EmployeeWorkSchedule::query()->whereKey($schedule)->exists())->toBeTrue()
        ->and(EmployeeAttendance::query()->whereKey($attendance)->exists())->toBeTrue();
});

it('rejects stale shift status confirmation', function () {
    $shift = WorkShift::factory()->create(['is_active' => true]);
    $component = Livewire::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->test(WorkShiftManagement::class)
        ->call('openStatusConfirmation', $shift->id);

    WorkShift::query()->whereKey($shift)->update(['is_active' => false]);

    $component
        ->call('confirmStatusChange')
        ->assertHasErrors(['status'])
        ->assertSet('isStatusConfirmationOpen', true)
        ->assertSee('Status shift telah berubah');

    expect($shift->refresh()->is_active)->toBeFalse();
});

it('reauthorizes shift status changes when they are confirmed', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['is_active' => true]);
    $component = Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('openStatusConfirmation', $shift->id);

    $admin->update(['is_active' => false]);

    $component->call('confirmStatusChange')->assertForbidden();

    expect($shift->refresh()->is_active)->toBeTrue();
});

it('uses a custom modal instead of native confirmation for shift status actions', function () {
    $shift = WorkShift::factory()->create();
    $html = Livewire::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->test(WorkShiftManagement::class)
        ->html();

    expect($html)
        ->toContain('wire:click="openStatusConfirmation('.$shift->id.')"')
        ->not->toMatch('/data-testid="work-shift-status-action-'.$shift->id.'"[^>]*wire:confirm/');
});

it('filters shift list and paginates without loading all rows', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create(['code' => 'TARGET']);
    WorkShift::factory()->forUnit($unit)->create(['code' => 'TARGET-SHIFT', 'name' => 'Shift Target']);
    WorkShift::factory()->count(12)->create();

    $component = Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->set('search', 'Target')
        ->set('unitFilter', (string) $unit->id)
        ->set('statusFilter', 'active')
        ->assertSee('Shift Target');

    expect($component->viewData('shifts')->total())->toBe(1)
        ->and(Livewire::actingAs($admin)->test(WorkShiftManagement::class)->viewData('shifts')->perPage())->toBe(10);
});

it('orders active shifts before inactive shifts prior to pagination and numbers rows across pages', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $firstNewest = WorkShift::factory()->create([
        'name' => 'Newest Lower ID',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    $secondNewest = WorkShift::factory()->create([
        'name' => 'Newest Higher ID',
        'created_at' => '2026-11-18 07:00:00',
    ]);
    WorkShift::factory()->count(8)->create([
        'is_active' => true,
        'created_at' => '2026-11-17 07:00:00',
    ]);
    $newestInactive = WorkShift::factory()->create([
        'name' => 'Newest Inactive',
        'is_active' => false,
        'created_at' => '2026-11-19 07:00:00',
    ]);

    $component = Livewire::actingAs($admin)->test(WorkShiftManagement::class);
    $firstPage = $component->viewData('shifts');

    expect($firstPage->pluck('id')->take(2)->all())->toBe([$secondNewest->id, $firstNewest->id])
        ->and($firstPage->pluck('is_active')->unique()->all())->toBe([true])
        ->and($firstPage->pluck('id'))->not->toContain($newestInactive->id)
        ->and($component->html())->toMatch('/data-testid="work-shift-row-number-'.$secondNewest->id.'"[^>]*>1<\/td>/');

    $component->call('gotoPage', 2);

    expect($component->viewData('shifts')->first()->id)->toBe($newestInactive->id)
        ->and($component->viewData('shifts')->firstItem())->toBe(11)
        ->and($component->html())->toMatch('/data-testid="work-shift-row-number-'.$newestInactive->id.'"[^>]*>11<\/td>/');

    $component
        ->set('search', 'shift-that-does-not-exist')
        ->assertSee('Belum ada shift yang sesuai filter.');
});

it('rejects direct Livewire access and actions from TU Unit', function () {
    $tu = User::factory()->create(['role' => User::ROLE_TU_UNIT, 'school_level' => SchoolLevel::SD]);

    Livewire::actingAs($tu)
        ->test(WorkShiftManagement::class)
        ->assertForbidden();
});

it('rejects a time change on a shift referenced by schedule configuration with a friendly error', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $schedule = EmployeeWorkSchedule::factory()->create();
    $shift = $schedule->workShift;

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('startTime', '09:00')
        ->set('endTime', '18:00')
        ->call('save')
        ->assertHasErrors(['startTime']);

    expect($shift->fresh()->start_time)->toBe('07:00:00');
});

it('rejects moving a shift to a unit that is incompatible with its schedule dependencies', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unitA = SchoolUnit::factory()->create();
    $unitB = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unitA)->create([
        'code' => 'SHIFT-UNIT',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
    ]);
    EmployeeWorkSchedule::factory()->create([
        'school_unit_id' => $unitA->id,
        'work_shift_id' => $shift->id,
    ]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('schoolUnitId', (string) $unitB->id)
        ->call('save')
        ->assertHasErrors(['schoolUnitId']);

    expect($shift->fresh()->school_unit_id)->toBe($unitA->id);
});

it('allows moving a shift to global scope when only attendance history references it', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'SHIFT-UNIT',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
    ]);
    EmployeeAttendance::factory()->selectedShift($shift)->create();

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('schoolUnitId', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($shift->fresh()->school_unit_id)->toBeNull();
});

it('keeps the time range guard for schedule template days', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $shift = WorkShift::factory()->create(['start_time' => '07:00:00', 'end_time' => '16:00:00']);
    ScheduleTemplateDay::factory()->create(['work_shift_id' => $shift->id]);

    Livewire::actingAs($admin)
        ->test(WorkShiftManagement::class)
        ->call('edit', $shift->id)
        ->set('startTime', '09:00')
        ->set('endTime', '18:00')
        ->call('save')
        ->assertHasErrors(['startTime']);

    expect($shift->fresh()->start_time)->toBe('07:00:00');
});
