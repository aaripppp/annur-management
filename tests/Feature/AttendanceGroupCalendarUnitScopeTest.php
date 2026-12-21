<?php

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Livewire\AttendanceGroupCalendarManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-20 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function g44Admin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function g44Group(string $name = 'Guru'): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'name' => $name,
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function g44Unit(string $name, bool $isActive = true): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'code' => $name,
        'name' => $name,
        'is_active' => $isActive,
    ]);
}

/** @param array<string, mixed> $overrides */
function g44Shift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ], $overrides));
}

function g44Rule(
    AttendanceGroup $group,
    string $date,
    ?SchoolUnit $unit = null,
    AttendanceGroupDateRuleType|string $type = AttendanceGroupDateRuleType::Holiday,
    ?WorkShift $shift = null,
): AttendanceGroupDateRule {
    return AttendanceGroupDateRule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $unit?->id,
        'work_date' => $date,
        'rule_type' => $type,
        'work_shift_id' => $shift?->id,
    ]);
}

function g44Weekly(
    AttendanceGroup $group,
    WorkShift $shift,
    ?int $schoolUnitId = null,
    string $date = '2026-11-21',
): AttendanceGroupWorkSchedule {
    return AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $schoolUnitId,
        'weekday' => CarbonImmutable::parse($date)->dayOfWeekIso,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

/** @return array{actionType:string,workShiftId:string,reason:string} */
function g44ValidatedAction(string $type = 'holiday', string $shiftId = ''): array
{
    return [
        'actionType' => $type,
        'workShiftId' => $shiftId,
        'reason' => 'Libur kegiatan bersama.',
    ];
}

/** @return mixed */
function g44CalendarTest(User $admin)
{
    return Livewire::actingAs($admin)->test(AttendanceGroupCalendarManagement::class);
}

/** @return Collection<string, array<string, mixed>> */
function g44CalendarDays($component)
{
    return collect($component->viewData('calendarDays'))->keyBy('date');
}

it('defaults the scope to global', function () {
    g44Group();

    g44CalendarTest(g44Admin())
        ->assertSet('schoolUnitId', null)
        ->assertSee('Berlaku untuk')
        ->assertSee('Semua Unit');
});

it('loads selectable units from the database and hides inactive units', function () {
    g44Group();
    g44Unit('SD');
    g44Unit('SMP');
    g44Unit('TK', false);

    g44CalendarTest(g44Admin())
        ->assertSee('SD')
        ->assertSee('SMP')
        ->assertDontSee('TK');
});

it('shows a single unit label without a duplicated code and name', function () {
    g44Group();
    SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD', 'is_active' => true]);

    g44CalendarTest(g44Admin())
        ->assertSee('SD')
        ->assertDontSee('SD — SD');
});

it('rejects an inactive or missing unit for writing', function () {
    g44Group();
    $inactive = g44Unit('TK', false);

    Livewire::actingAs(g44Admin())->test(AttendanceGroupCalendarManagement::class)
        ->call('selectSchoolUnit', $inactive->id)
        ->assertHasErrors('school_unit_id');

    Livewire::actingAs(g44Admin())->test(AttendanceGroupCalendarManagement::class)
        ->call('selectSchoolUnit', 999999)
        ->assertHasErrors('school_unit_id');
});

it('resets dates and confirmation when the group changes', function () {
    $first = g44Group('Guru');
    $second = g44Group('TU');

    $component = g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan bersama.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    expect($component->get('confirmationToken'))->not->toBeNull();

    $component->call('selectGroup', $second->id)
        ->assertSet('selectedDates', [])
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('confirmationToken', null)
        ->assertSet('isActionModalOpen', false);
});

it('resets dates and confirmation when the scope changes', function () {
    g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');

    $component = g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan bersama.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $component->call('selectSchoolUnit', $sd->id)
        ->assertSet('schoolUnitId', $sd->id)
        ->assertSet('selectedDates', [])
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('confirmationToken', null);

    $component->call('selectSchoolUnit', $smp->id)
        ->assertSet('schoolUnitId', $smp->id)
        ->assertSet('selectedDates', []);
});

it('resets dates and confirmation when the calendar month changes', function () {
    g44Group();

    g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan bersama.')
        ->call('preview')
        ->call('nextMonth')
        ->assertSet('calendarMonth', '2026-12')
        ->assertSet('selectedDates', [])
        ->assertSet('isConfirmationOpen', false)
        ->assertSet('confirmationToken', null);
});

it('shows a global rule as a global date rule', function () {
    $group = g44Group();
    g44Rule($group, '2026-11-21');

    $day = g44CalendarDays(g44CalendarTest(g44Admin()))->get('2026-11-21');

    expect($day['status'])->toBe('Libur')
        ->and($day['is_special'])->toBeTrue()
        ->and($day['scope_caption'])->toBe('Aturan Bersama · Semua Unit');
});

it('shows a unit rule as a unit date rule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    g44Rule($group, '2026-11-21', $sd);

    $day = g44CalendarDays(
        g44CalendarTest(g44Admin())->call('selectSchoolUnit', $sd->id)
    )->get('2026-11-21');

    expect($day['status'])->toBe('Libur')
        ->and($day['is_special'])->toBeTrue()
        ->and($day['scope_caption'])->toBe('Aturan Bersama · SD');
});

it('shows a global fallback under a unit scope without relabelling it as unit', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    g44Rule($group, '2026-11-21');

    $day = g44CalendarDays(
        g44CalendarTest(g44Admin())->call('selectSchoolUnit', $sd->id)
    )->get('2026-11-21');

    expect($day['status'])->toBe('Libur')
        ->and($day['scope_caption'])->toBe('Aturan Bersama · Semua Unit')
        ->and($day['scope_caption'])->not->toContain('SD');
});

it('does not present another unit rule as the selected unit rule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');
    g44Rule($group, '2026-11-21', $smp);

    $day = g44CalendarDays(
        g44CalendarTest(g44Admin())->call('selectSchoolUnit', $sd->id)
    )->get('2026-11-21');

    expect($day['status'])->toBe('Tidak Ada Jadwal')
        ->and($day['is_special'])->toBeFalse()
        ->and($day['scope_caption'])->toBeNull();
});

it('distinguishes no schedule from an explicit holiday', function () {
    $group = g44Group();
    g44Rule($group, '2026-11-28');

    $days = g44CalendarDays(g44CalendarTest(g44Admin()));

    expect($days->get('2026-11-21')['status'])->toBe('Tidak Ada Jadwal')
        ->and($days->get('2026-11-21')['source_caption'])->toBeNull()
        ->and($days->get('2026-11-28')['status'])->toBe('Libur')
        ->and($days->get('2026-11-28')['scope_caption'])->toBe('Aturan Bersama · Semua Unit');
});

it('labels the routine schedule source accurately', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $globalShift = g44Shift(['start_time' => '07:00:00']);
    $sdShift = g44Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00']);
    g44Weekly($group, $globalShift);
    g44Weekly($group, $sdShift, $sd->id);

    $component = g44CalendarTest(g44Admin());

    expect(g44CalendarDays($component)->get('2026-11-21')['source_caption'])->toBe('Jadwal rutin · Semua Unit');

    $day = g44CalendarDays($component->call('selectSchoolUnit', $sd->id))->get('2026-11-21');

    expect($day['status'])->toBe('Masuk')
        ->and($day['is_special'])->toBeFalse()
        ->and($day['source_caption'])->toBe('Jadwal rutin · SD');
});

it('offers only global shifts for the global scope', function () {
    g44Group();
    $global = g44Shift(['start_time' => '07:00:00']);
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');
    g44Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00']);
    g44Shift(['school_unit_id' => $smp->id, 'start_time' => '09:00:00']);

    $ids = collect(g44CalendarTest(g44Admin())->viewData('shiftOptions'))->pluck('id')->all();

    expect($ids)->toBe([$global->id]);
});

it('offers global and own unit shifts for a unit scope', function () {
    g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');
    $global = g44Shift(['start_time' => '07:00:00']);
    $sdShift = g44Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00']);
    $smpShift = g44Shift(['school_unit_id' => $smp->id, 'start_time' => '09:00:00']);

    $ids = collect(g44CalendarTest(g44Admin())->call('selectSchoolUnit', $sd->id)->viewData('shiftOptions'))->pluck('id')->all();

    expect($ids)->toContain($global->id)
        ->and($ids)->toContain($sdShift->id)
        ->and($ids)->not->toContain($smpShift->id);
});

it('changes shift options when the scope changes', function () {
    g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');
    $sdShift = g44Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00']);
    $smpShift = g44Shift(['school_unit_id' => $smp->id, 'start_time' => '09:00:00']);

    $component = g44CalendarTest(g44Admin())->call('selectSchoolUnit', $sd->id);

    expect(collect($component->viewData('shiftOptions'))->pluck('id')->all())->toContain($sdShift->id)
        ->and(collect($component->viewData('shiftOptions'))->pluck('id')->all())->not->toContain($smpShift->id);

    $component->call('selectSchoolUnit', $smp->id);

    expect(collect($component->viewData('shiftOptions'))->pluck('id')->all())->toContain($smpShift->id)
        ->and(collect($component->viewData('shiftOptions'))->pluck('id')->all())->not->toContain($sdShift->id);
});

it('prefills the default shift from the selected scope routine schedule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $globalShift = g44Shift(['start_time' => '07:00:00']);
    $sdShift = g44Shift(['school_unit_id' => $sd->id, 'start_time' => '08:00:00']);
    g44Weekly($group, $globalShift);
    g44Weekly($group, $sdShift, $sd->id);

    g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'working')
        ->assertSet('workShiftId', (string) $sdShift->id);
});

it('labels overnight shifts with tomorrow', function () {
    g44Group();
    g44Shift(['start_time' => '22:00:00', 'end_time' => '07:00:00', 'ends_next_day' => true]);

    $option = collect(g44CalendarTest(g44Admin())->viewData('shiftOptions'))->first();

    expect($option['label'])->toContain('22:00–07:00 (besok)');
});

it('previews a global rule with a visible global scope', function () {
    g44Group();

    g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan yayasan.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true)
        ->assertSet('confirmationSummary.school_unit_id', null)
        ->assertSet('confirmationSummary.group_name', 'Guru')
        ->assertSee('Berlaku untuk')
        ->assertSee('Semua Unit');
});

it('previews a unit rule with a visible unit scope', function () {
    g44Group();
    $sd = g44Unit('SD');

    g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur kegiatan SD.')
        ->call('preview')
        ->assertSet('confirmationSummary.school_unit_id', $sd->id)
        ->assertSet('confirmationSummary.date_count', 1)
        ->assertSee('Berlaku untuk')
        ->assertSee('SD')
        ->assertSee('21 November 2026')
        ->assertSee('Libur kegiatan SD.');
});

it('applies a unit rule without voiding the global rule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $globalRule = g44Rule($group, '2026-11-21');

    g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur khusus SD.')
        ->call('preview')
        ->call('confirm');

    $globalRule->refresh();
    $unitRule = AttendanceGroupDateRule::query()->where('school_unit_id', $sd->id)->firstOrFail();

    expect($globalRule->voided_at)->toBeNull()
        ->and($unitRule->voided_at)->toBeNull()
        ->and($unitRule->reason)->toBe('Libur khusus SD.');
});

it('applies a global rule without voiding a unit rule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $unitRule = g44Rule($group, '2026-11-21', $sd);

    g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur semua unit.')
        ->call('preview')
        ->call('confirm');

    $unitRule->refresh();
    $globalRule = AttendanceGroupDateRule::query()->whereNull('school_unit_id')->firstOrFail();

    expect($unitRule->voided_at)->toBeNull()
        ->and($globalRule->voided_at)->toBeNull();
});

it('passes the selected scope through preview and apply into the created rule', function () {
    $group = g44Group();
    $sd = g44Unit('SD');

    g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur khusus SD.')
        ->call('preview')
        ->assertSet('confirmationSummary.school_unit_id', $sd->id)
        ->call('confirm');

    expect(AttendanceGroupDateRule::query()->firstOrFail()->school_unit_id)->toBe($sd->id);
});

it('voids only the selected unit rule scope', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $admin = g44Admin();
    $globalRule = g44Rule($group, '2026-11-21');
    $unitRule = g44Rule($group, '2026-11-21', $sd);
    $service = app(AttendanceGroupDateRuleService::class);
    $preview = $service->preview($group->id, ['2026-11-21'], 'holiday', null, 'Batalkan SD.', $admin->id, $sd->id);

    $service->voidFutureRules($group->id, ['2026-11-21'], 'Batalkan SD.', $admin->id, $preview['state_version'], $sd->id);

    $globalRule->refresh();
    $unitRule->refresh();

    expect($unitRule->voided_at)->not->toBeNull()
        ->and($globalRule->voided_at)->toBeNull()
        ->and(AttendanceGroupDateRule::query()->count())->toBe(2);
});

it('keeps historic dates read only', function () {
    g44Group();

    g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-19')
        ->assertSet('selectedDates', []);

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('keeps authorization enforced for the scope selector', function () {
    g44Group();
    $sd = g44Unit('SD');
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);

    Livewire::actingAs($employee)->test(AttendanceGroupCalendarManagement::class)->assertForbidden();

    expect(AttendanceGroupDateRule::query()->count())->toBe(0)
        ->and($sd->is_active)->toBeTrue();
});

it('cannot confirm a unit preview after switching to another unit', function () {
    g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $component->call('selectSchoolUnit', $smp->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SMP.')
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('cannot confirm a global preview after switching to a unit', function () {
    g44Group();
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur semua unit.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $component->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('cannot confirm after changing the group', function () {
    g44Group('Guru');
    $other = g44Group('TU');
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur Guru SD.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $component->call('selectGroup', $other->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur TU SD.')
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('cannot confirm after changing the selected dates', function () {
    g44Group();
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur dua tanggal.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $component->call('selectDate', '2026-11-28')
        ->assertSet('selectedDates', ['2026-11-21', '2026-11-28'])
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('rejects a stale state version and does not mutate rules', function () {
    $group = g44Group();
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    g44Rule($group, '2026-11-21', $sd);

    $component->call('confirm')->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(1);
});

it('rejects an expired confirmation token', function () {
    g44Group();
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true);

    $token = $component->get('confirmationToken');
    $key = 'attendance-group-calendar-confirmation.'.$token;
    session()->put($key, array_merge(session()->get($key), ['expires_at' => now()->subMinute()->timestamp]));

    $component->call('confirm')->assertHasErrors('confirmation');

    expect(AttendanceGroupDateRule::query()->count())->toBe(0);
});

it('consumes the confirmation token once', function () {
    g44Group();
    $sd = g44Unit('SD');

    $component = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('preview');

    $token = $component->get('confirmationToken');
    expect($token)->not->toBeNull();

    $component->call('confirm');

    expect($component->get('confirmationToken'))->toBeNull()
        ->and(session()->has('attendance-group-calendar-confirmation.'.$token))->toBeFalse()
        ->and(AttendanceGroupDateRule::query()->count())->toBe(1);
});

it('includes the scope in the action fingerprint', function () {
    $group = g44Group();
    $sd = g44Unit('SD');
    $smp = g44Unit('SMP');
    $component = app(AttendanceGroupCalendarManagement::class);
    $component->selectedGroupId = $group->id;
    $component->selectedDates = ['2026-11-21'];
    $method = new ReflectionMethod($component, 'actionFingerprint');

    $fingerprints = collect([null, $sd->id, $smp->id])->map(function (?int $unitId) use ($component, $method): string {
        $component->schoolUnitId = $unitId;

        return $method->invoke($component, g44ValidatedAction());
    })->unique();

    expect($fingerprints)->toHaveCount(3);
});

it('includes the scope in the session confirmation payload', function () {
    $group = g44Group();
    $sd = g44Unit('SD');

    $globalComponent = g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur semua unit.')
        ->call('preview');
    $globalPayload = session()->get('attendance-group-calendar-confirmation.'.$globalComponent->get('confirmationToken'));

    $unitComponent = g44CalendarTest(g44Admin())
        ->call('selectSchoolUnit', $sd->id)
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur SD.')
        ->call('preview');
    $unitPayload = session()->get('attendance-group-calendar-confirmation.'.$unitComponent->get('confirmationToken'));

    expect($globalPayload['school_unit_id'])->toBe('global')
        ->and($unitPayload['school_unit_id'])->toBe('unit:'.$sd->id);
});

it('keeps the legacy global-only behavior compatible', function () {
    $group = g44Group();
    $employee = Employee::factory()->create(['joined_at' => '2025-01-01']);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);
    $globalRule = g44Rule($group, '2026-11-21');

    g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday')
        ->set('reason', 'Libur bersama.')
        ->call('preview')
        ->call('confirm');

    $globalRule->refresh();

    expect($globalRule->voided_at)->not->toBeNull()
        ->and(AttendanceGroupDateRule::query()->whereNull('school_unit_id')->active()->count())->toBe(1)
        ->and(AttendanceGroupDateRule::query()->whereNotNull('school_unit_id')->count())->toBe(0);
});

it('keeps responsive selector and scrollable modal markup', function () {
    g44Group();

    g44CalendarTest(g44Admin())
        ->assertSeeHtml('w-full sm:w-auto')
        ->assertSeeHtml('min-w-[44rem]');

    $component = g44CalendarTest(g44Admin())
        ->call('selectDate', '2026-11-21')
        ->call('openAction', 'holiday');

    $component->assertSeeHtml('max-h-[calc(100vh-4rem)] w-full max-w-xl overflow-y-auto');
});
