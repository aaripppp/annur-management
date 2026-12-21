<?php

use App\Enums\AttendanceScheduleMode;
use App\Livewire\AttendanceGroupWorkScheduleManagement;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupWorkScheduleService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function groupScheduleUiAdmin(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

function groupScheduleUiGroup(string $name = 'Guru'): AttendanceGroup
{
    return AttendanceGroup::factory()->create([
        'name' => $name,
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function groupScheduleUiUnit(string $name = 'SD', bool $isActive = true): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'name' => $name,
        'is_active' => $isActive,
    ]);
}

/** @param array<string, mixed> $overrides */
function groupScheduleUiShift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
    ], $overrides));
}

/** @return list<array{weekday:int,is_working_day:bool,work_shift_id:?int}> */
function groupScheduleUiDays(WorkShift $weekdayShift, ?WorkShift $saturdayShift = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 6,
        'work_shift_id' => $weekday <= 5 ? $weekdayShift->id : ($weekday === 6 ? ($saturdayShift ?? $weekdayShift)->id : null),
    ])->all();
}

/** @param list<array{weekday:int,is_working_day:bool,work_shift_id:?int}> $days */
function groupScheduleUiSave(AttendanceGroup $group, array $days, string $date, ?int $unitId = null, ?User $admin = null): void
{
    $admin ??= groupScheduleUiAdmin();
    $service = app(AttendanceGroupWorkScheduleService::class);
    $preview = $service->preview($group->id, $days, $date, 'Penetapan jam kerja.', $admin->id, $unitId);
    $service->saveRevision($group->id, $days, $date, 'Penetapan jam kerja.', $admin->id, $preview['state_version'], $unitId);
}

it('renders the final master schedule page without the inline detail section', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Pengaturan Jam Kerja')
        ->assertSee('Atur jadwal kerja rutin pegawai berdasarkan kelompok dan unit.')
        ->assertSee('Kelompok Pegawai')
        ->assertSee('Aturan jam kerja untuk kelompok Guru.')
        ->assertSee('Aturan Jam Kerja')
        ->assertSee('Riwayat Perubahan')
        ->assertSee('Tambah Aturan')
        ->assertSee('Detail')
        ->assertSee('Edit')
        ->assertDontSee('Edit/Revisi')
        ->assertSeeHtml('xl:grid-cols-4')
        ->assertDontSee('A. Pilih Kelompok Absensi')
        ->assertDontSee('B. Daftar Aturan Jam Kerja')
        ->assertDontSee('C. Detail 7 Hari')
        ->assertDontSee('D. Riwayat')
        ->assertDontSee('Riwayat Revisi')
        ->assertDontSee('Kelompok Terpilih')
        ->assertDontSee('Daftar Aturan Jam Kerja')
        ->assertDontSee('Detail Jadwal')
        ->assertDontSee('Lihat Detail')
        ->assertDontSee('data-testid="detail-day-1"', false)
        ->assertDontSee('+ Tambah Aturan', false)
        ->assertDontSee('belum digunakan oleh resolver')
        ->assertDontSee('Terapkan Jadwal')
        ->assertDontSee('alert(', false)
        ->assertDontSee('confirm(', false);
});

it('uses the same secondary button style for detail and edit actions', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->html();

    preg_match('/<button[^>]*data-testid="rule-detail-button"[^>]*>/', $html, $detailTag);
    preg_match('/<button[^>]*data-testid="rule-edit-button"[^>]*>/', $html, $editTag);

    expect($detailTag[0] ?? null)->not->toBeNull()
        ->and($editTag[0] ?? null)->not->toBeNull()
        ->and($detailTag[0])->toContain('wire:click="openDetail(null)"')
        ->and($editTag[0])->toContain('wire:click="openScopeForm(null)"');

    preg_match('/class="([^"]+)"/', $detailTag[0], $detailClass);
    preg_match('/class="([^"]+)"/', $editTag[0], $editClass);

    expect($detailClass[1] ?? null)->not->toBeNull()
        ->and($editClass[1] ?? null)->toBe($detailClass[1] ?? null)
        ->and($detailClass[1])->toContain('bg-white')
        ->and($detailClass[1])->toContain('border-outline-variant')
        ->and($detailClass[1])->toContain('h-[44px]')
        ->and($detailClass[1])->not->toContain('border-primary')
        ->and($detailClass[1])->not->toContain('text-primary')
        ->and(preg_match('/\>\s*Detail\s*\<\/button\>/', $html))->toBe(1)
        ->and(preg_match('/\>\s*Edit\s*\<\/button\>/', $html))->toBe(1)
        ->and(preg_match('/\>\s*Edit\/Revisi\s*\<\/button\>/', $html))->toBe(0);
});

it('uses one plus icon and one permanent group list line', function () {
    $group = groupScheduleUiGroup();

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->html();

    expect(substr_count($html, '>add<'))->toBe(1)
        ->and($html)->toContain('data-testid="add-rule-button"')
        ->and($html)->toContain('Tambah Aturan</span>')
        ->and($html)->not->toContain('+ Tambah Aturan')
        ->and($html)->toContain('self-start overflow-hidden rounded-xl border-y border-r border-outline-variant bg-white pb-4')
        ->and(substr_count($html, 'style="border-left: 4px solid #BFC3CB;"'))->toBe(1)
        ->and($html)->toContain('data-testid="group-option-'.$group->id.'" class="w-full px-4 py-3 text-left text-gray-900 transition-colors focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary bg-slate-200 font-semibold"')
        ->and($html)->not->toContain('border-left-width')
        ->and($html)->not->toContain('border-l-2')
        ->and($html)->not->toContain('border-l-4')
        ->and($html)->toContain('aria-current="true"');
});

it('uses the same selected and unselected classes for every attendance group', function () {
    $names = ['Guru', 'TU', 'Direktorat', 'OB', 'Satpam', 'Tidak Wajib Absensi'];
    $groups = collect($names)->map(fn (string $name): AttendanceGroup => groupScheduleUiGroup($name));
    $selected = $groups->first();

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $selected->id)
        ->html();

    expect(substr_count($html, 'style="border-left: 4px solid #BFC3CB;"'))->toBe(1)
        ->and(substr_count($html, 'bg-slate-200 font-semibold'))->toBe(1)
        ->and(substr_count($html, 'bg-white font-normal hover:bg-surface-container-low'))->toBe($groups->count() - 1)
        ->and(substr_count($html, 'aria-current="true"'))->toBe(1)
        ->and($html)->not->toContain('border-left-width')
        ->and($html)->not->toContain('border-l-2')
        ->and($html)->not->toContain('border-l-4');

    foreach ($groups as $group) {
        expect($html)->toContain('data-testid="group-option-'.$group->id.'"');
    }
});

it('keeps the same line and selected styling for all six groups', function () {
    $names = ['Guru', 'TU', 'Direktorat', 'OB', 'Satpam', 'Tidak Wajib Absensi'];
    $groups = collect($names)->map(fn (string $name): AttendanceGroup => groupScheduleUiGroup($name));
    $baseClass = 'w-full px-4 py-3 text-left text-gray-900 transition-colors focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary';

    foreach ($groups as $selected) {
        $html = Livewire::actingAs(groupScheduleUiAdmin())
            ->test(AttendanceGroupWorkScheduleManagement::class)
            ->call('selectGroup', $selected->id)
            ->html();

        $unselected = $groups->firstWhere('id', '!==', $selected->id);

        expect($html)->toContain('data-testid="group-option-'.$selected->id.'" class="'.$baseClass.' bg-slate-200 font-semibold"')
            ->and($html)->toContain('data-testid="group-option-'.$unselected->id.'" class="'.$baseClass.' bg-white font-normal hover:bg-surface-container-low"')
            ->and(substr_count($html, 'bg-slate-200 font-semibold'))->toBe(1)
            ->and(substr_count($html, 'bg-white font-normal hover:bg-surface-container-low'))->toBe($groups->count() - 1)
            ->and(substr_count($html, 'style="border-left: 4px solid #BFC3CB;"'))->toBe(1)
            ->and(substr_count($html, 'aria-current="true"'))->toBe(1);
    }
});

it('does not draw the group line when there are no groups', function () {
    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->html();

    expect($html)->toContain('Belum ada kelompok absensi aktif.')
        ->and($html)->not->toContain('border-left: 4px solid #BFC3CB');
});

it('does not change group or schedule data when switching groups', function () {
    $guru = groupScheduleUiGroup('Guru');
    $direktorat = groupScheduleUiGroup('Direktorat');
    $shift = groupScheduleUiShift();
    groupScheduleUiSave($guru, groupScheduleUiDays($shift), '2026-11-19');

    $groupCount = AttendanceGroup::query()->count();
    $scheduleCount = AttendanceGroupWorkSchedule::query()->count();

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $guru->id)
        ->call('selectGroup', $direktorat->id)
        ->call('selectGroup', $guru->id);

    expect(AttendanceGroup::query()->count())->toBe($groupCount)
        ->and(AttendanceGroupWorkSchedule::query()->count())->toBe($scheduleCount);
});

it('filters the master schedule by selected group', function () {
    $guru = groupScheduleUiGroup('Guru');
    $tu = groupScheduleUiGroup('TU');
    $guruShift = groupScheduleUiShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $tuShift = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
    groupScheduleUiSave($guru, groupScheduleUiDays($guruShift), '2026-11-19');
    groupScheduleUiSave($tu, groupScheduleUiDays($tuShift), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $tu->id)
        ->assertSee('08:00–17:00')
        ->assertDontSee('07:00–15:30');
});

it('shows the global rule with an accurate seven day summary', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $saturday = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '12:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($weekday, $saturday), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Semua Unit')
        ->assertSee('Default')
        ->assertSee('Senin–Jumat')
        ->assertSee('07:00–15:30')
        ->assertSee('Sabtu')
        ->assertSee('08:00–12:00')
        ->assertSee('Minggu')
        ->assertSee('Libur');
});

it('shows a unit specific rule with the unit scope badge', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $unitShift = groupScheduleUiShift([
        'school_unit_id' => $unit->id,
        'start_time' => '07:00:00',
        'end_time' => '14:00:00',
    ]);
    groupScheduleUiSave($group, groupScheduleUiDays($unitShift), '2026-11-19', $unit->id);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('SD')
        ->assertSee('Khusus Unit')
        ->assertSee('07:00–14:00')
        ->assertDontSee('Nonaktifkan Aturan');
});

it('uses one soft blue badge style for Khusus Unit everywhere', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $unitShift = groupScheduleUiShift(['school_unit_id' => $unit->id]);
    groupScheduleUiSave($group, groupScheduleUiDays($unitShift), '2026-11-19', $unit->id);

    $newBadge = 'bg-primary-fixed text-on-primary-fixed-variant';
    $oldBadge = 'bg-tertiary-container text-on-tertiary-container';

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id);

    $pageHtml = $component->html();
    $detailHtml = $component->call('openDetail', $unit->id)->html();
    $confirmationHtml = $component->call('openScopeForm', $unit->id)
        ->set('effectiveFrom', '2026-12-01')
        ->set('changeReason', 'Revisi badge.')
        ->call('preview')
        ->html();

    preg_match_all('/<span[^>]*>\s*Khusus Unit\s*<\/span>/', $pageHtml.$detailHtml.$confirmationHtml, $badgeTags);

    expect(count($badgeTags[0]))->toBeGreaterThan(3)
        ->and($pageHtml)->toContain('Khusus Unit')
        ->and($pageHtml)->toContain($newBadge)
        ->and($pageHtml)->not->toContain($oldBadge)
        ->and($pageHtml)->toContain('bg-secondary-container text-on-secondary-container')
        ->and($pageHtml)->toContain('bg-primary-fixed text-on-primary-fixed"')
        ->and($detailHtml)->toContain($newBadge)
        ->and($detailHtml)->not->toContain($oldBadge)
        ->and($confirmationHtml)->toContain($newBadge)
        ->and($confirmationHtml)->not->toContain($oldBadge);

    foreach ($badgeTags[0] as $badgeTag) {
        expect($badgeTag)->toContain($newBadge)
            ->and($badgeTag)->not->toContain($oldBadge);
    }
});

it('keeps global and unit histories isolated', function () {
    $admin = groupScheduleUiAdmin();
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SMP');
    $weekday = groupScheduleUiShift();
    $unitShift = groupScheduleUiShift(['school_unit_id' => $unit->id]);
    groupScheduleUiSave($group, groupScheduleUiDays($weekday), '2026-11-19', null, $admin);
    groupScheduleUiSave($group, groupScheduleUiDays($unitShift), '2026-11-19', $unit->id, $admin);

    $newWeekday = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $service = app(AttendanceGroupWorkScheduleService::class);
    $days = groupScheduleUiDays($newWeekday);
    $preview = $service->preview($group->id, $days, '2026-12-01', 'Revisi global.', $admin->id);
    $service->saveRevision($group->id, $days, '2026-12-01', 'Revisi global.', $admin->id, $preview['state_version']);

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->whereNull('school_unit_id')->count())->toBe(14)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->where('school_unit_id', $unit->id)->count())->toBe(7)
        ->and(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $unit->id)->first()?->work_shift_id)->toBe($unitShift->id);
});

it('opens the seven day form with focus management and saves a global rule', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();
    $days = groupScheduleUiDays($shift);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->assertSet('isFormOpen', true)
        ->assertSet('isRevisionForm', false)
        ->assertCount('days', 7)
        ->assertSee('Pengaturan Tujuh Hari')
        ->assertSee('role="dialog"', false)
        ->assertSee('@keydown.tab', false)
        ->set('days', $days)
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Penetapan awal kelompok.')
        ->call('preview')
        ->assertSet('isConfirmationOpen', true)
        ->call('confirm')
        ->assertSet('isFormOpen', false);

    expect(AttendanceGroupWorkSchedule::query()->whereNull('school_unit_id')->count())->toBe(7);
});

it('renders a compact create modal with a single unit scope field', function () {
    $group = groupScheduleUiGroup();

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->html();

    expect($html)->toContain('data-testid="schedule-form-modal"')
        ->and($html)->toContain('Tambah Aturan Jam Kerja')
        ->and($html)->not->toContain('Edit Aturan Jam Kerja')
        ->and($html)->toContain('Tentukan scope, tanggal berlaku, dan jadwal tujuh hari.')
        ->and($html)->toContain('Kelompok Pegawai')
        ->and($html)->toContain('Unit Sekolah')
        ->and($html)->toContain('Semua Unit')
        ->and($html)->not->toContain('Scope Terpilih')
        ->and($html)->not->toContain('Berlaku Untuk')
        ->and($html)->not->toContain('Kelompok Absensi')
        ->and(substr_count($html, 'data-testid="scope-select"'))->toBe(1)
        ->and($html)->toContain('Tanggal Mulai Berlaku')
        ->and($html)->toContain('Alasan Perubahan')
        ->and($html)->toContain('data-testid="seven-day-section"')
        ->and($html)->toContain('Atur jadwal kerja setiap hari. Sabtu dan Minggu bisa berbeda.')
        ->and($html)->not->toContain('Sabtu diatur tersendiri. Minggu boleh Libur.')
        ->and($html)->not->toContain('Hari Libur tidak boleh memiliki shift.')
        ->and($html)->toContain('data-testid="form-footer"')
        ->and($html)->toContain('sticky bottom-0 z-10')
        ->and($html)->toContain('Simpan &amp; Preview');
});

it('renders the edit modal with contextual title and relevant copy buttons', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift();
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    $editHtml = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openScopeForm', null)
        ->html();

    expect($editHtml)->toContain('Edit Aturan Jam Kerja')
        ->and($editHtml)->not->toContain('Tambah Aturan Jam Kerja')
        ->and($editHtml)->toContain('Riwayat aturan tetap dipertahankan.')
        ->and($editHtml)->toContain('data-testid="copy-weekday-button"')
        ->and($editHtml)->not->toContain('data-testid="copy-global-button"');

    $unitHtml = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->html();

    expect($unitHtml)->toContain('data-testid="copy-weekday-button"')
        ->and($unitHtml)->toContain('data-testid="copy-global-button"')
        ->and($unitHtml)->toContain('Salin dari Semua Unit');
});

it('keeps seven compact day rows with aligned columns', function () {
    $group = groupScheduleUiGroup();

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->html();

    expect(substr_count($html, 'data-testid="form-day-'))->toBe(7)
        ->and($html)->toContain('data-testid="day-row-header"')
        ->and($html)->toContain('>HARI<')
        ->and($html)->toContain('>STATUS<')
        ->and($html)->toContain('>SHIFT<')
        ->and($html)->not->toContain('>TOLERANSI<')
        ->and($html)->toContain('flex flex-col gap-2 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 sm:flex-row sm:items-center sm:gap-2')
        ->and($html)->toContain('min-w-0 flex-1')
        ->and($html)->toContain('w-24 shrink-0')
        ->and($html)->not->toContain('data-testid="saturday-badge"')
        ->and($html)->not->toContain('absolute')
        ->and($html)->toContain('wire:model="days.0.weekday"')
        ->and($html)->toContain('wire:model.live="days.0.is_working_day"')
        ->and($html)->toContain('wire:model.live="days.0.work_shift_id"')
        ->and($html)->not->toContain('wire:model="days.0.late_tolerance_minutes"')
        ->and($html)->not->toContain('aria-label="Toleransi Minggu"');
});

it('shows read-only tolerance from the selected master shift and updates when it changes', function () {
    $group = groupScheduleUiGroup();
    $zero = groupScheduleUiShift(['late_tolerance_minutes' => 0]);
    $twenty = groupScheduleUiShift(['late_tolerance_minutes' => 20]);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.is_working_day', true)
        ->set('days.0.work_shift_id', (string) $zero->id)
        ->assertSee('Toleransi: 0 menit')
        ->assertSeeHtml('data-testid="day-tolerance-1"');

    $component->set('days.0.work_shift_id', (string) $twenty->id)
        ->assertSee('Toleransi: 20 menit')
        ->assertDontSee('Toleransi: 0 menit');
});

it('does not render tolerance for nonworking days', function () {
    $group = groupScheduleUiGroup();

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->html();

    expect($html)->not->toContain('data-testid="day-tolerance-')
        ->and($html)->not->toContain('Toleransi:');
});

it('ignores forged tolerance fields in the draft when saving from the form', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift(['late_tolerance_minutes' => 20]);
    $days = groupScheduleUiDays($shift);

    foreach ($days as $index => $day) {
        $days[$index]['late_tolerance_minutes'] = $day['is_working_day'] ? 999 : 555;
    }

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', $days)
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Payload toleransi palsu.')
        ->call('preview')
        ->call('confirm');

    expect(AttendanceGroupWorkSchedule::query()->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20]);
});

it('rejects a confirmation when the master tolerance changes after preview', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift(['late_tolerance_minutes' => 10]);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Preview toleransi awal.')
        ->call('preview');

    $shift->update(['late_tolerance_minutes' => 20]);

    $component->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(0);
});

it('keeps historical detail on the stored snapshot while previewing the current master', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift(['late_tolerance_minutes' => 0]);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    $shift->update(['late_tolerance_minutes' => 20]);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openDetail', null)
        ->assertSee('Toleransi 0 menit')
        ->call('closeDetail')
        ->call('openScopeForm', null)
        ->set('effectiveFrom', '2026-12-01')
        ->set('changeReason', 'Revisi toleransi terbaru.')
        ->call('preview')
        ->assertSee('Toleransi 20 menit');

    expect(AttendanceGroupWorkSchedule::query()
        ->where('attendance_group_id', $group->id)
        ->whereDate('effective_from', '2026-11-19')
        ->pluck('late_tolerance_minutes')
        ->unique()
        ->all())->toBe([0]);
});

it('saves a copied unit draft with the current master tolerance', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift(['late_tolerance_minutes' => 20]);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->call('copyFromGlobal')
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Salin jadwal global ke unit.')
        ->call('preview')
        ->call('confirm');

    expect(AttendanceGroupWorkSchedule::query()
        ->where('school_unit_id', $unit->id)
        ->where('is_working_day', true)
        ->pluck('late_tolerance_minutes')
        ->unique()
        ->all())->toBe([20]);
});

it('does not copy the old global snapshot tolerance into a unit draft', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift(['late_tolerance_minutes' => 0]);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');

    $shift->update(['late_tolerance_minutes' => 20]);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->call('copyFromGlobal')
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Salin jadwal global ke unit.')
        ->call('preview')
        ->call('confirm');

    expect(AttendanceGroupWorkSchedule::query()
        ->where('school_unit_id', $unit->id)
        ->where('is_working_day', true)
        ->pluck('late_tolerance_minutes')
        ->unique()
        ->all())->toBe([20]);
});

it('renders shift options with name and working hours without duplicate codes', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift([
        'code' => 'GR-01',
        'name' => 'Guru Reguler',
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);
    $saturday = groupScheduleUiShift([
        'code' => 'GR-S-01',
        'name' => 'Guru Sabtu',
        'start_time' => '08:00:00',
        'end_time' => '12:00:00',
    ]);
    $overnight = groupScheduleUiShift([
        'code' => 'MALAM-01',
        'name' => 'Shift Malam',
        'start_time' => '22:00:00',
        'end_time' => '07:00:00',
        'ends_next_day' => true,
    ]);

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.work_shift_id', (string) $weekday->id)
        ->html();

    expect($html)->toContain('Guru Reguler · 07:00–15:30')
        ->and($html)->toContain('Guru Sabtu · 08:00–12:00')
        ->and($html)->toContain('Shift Malam · 22:00–07:00 (besok)')
        ->and($html)->toContain('value="'.$weekday->id.'" selected>Guru Reguler · 07:00–15:30</option>')
        ->and($html)->not->toContain('GR-01')
        ->and($html)->not->toContain('GR-S-01')
        ->and($html)->not->toContain('MALAM-01')
        ->and($html)->not->toContain('Guru Reguler — Guru Reguler')
        ->and($html)->not->toContain('Masuk 07:00 · Pulang 15:30')
        ->and($html)->not->toContain('Lintas Hari');
});

it('keeps selected shift labels in sync after copying weekdays', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift([
        'name' => 'Guru Reguler',
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);
    $saturday = groupScheduleUiShift([
        'name' => 'Guru Sabtu',
        'start_time' => '08:00:00',
        'end_time' => '12:00:00',
    ]);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.is_working_day', true)
        ->set('days.0.work_shift_id', (string) $weekday->id)
        ->set('days.5.is_working_day', true)
        ->set('days.5.work_shift_id', (string) $saturday->id)
        ->call('copyMondayToWeekdays');

    $html = $component->html();

    expect($component->get('days.1.work_shift_id'))->toBe((string) $weekday->id)
        ->and($component->get('days.5.work_shift_id'))->toBe((string) $saturday->id)
        ->and($html)->toContain('value="'.$weekday->id.'" selected>Guru Reguler · 07:00–15:30</option>')
        ->and($html)->toContain('value="'.$saturday->id.'" selected>Guru Sabtu · 08:00–12:00</option>')
        ->and(substr_count($html, 'value="'.$weekday->id.'" selected>'))->toBe(5)
        ->and(substr_count($html, 'value="'.$saturday->id.'" selected>'))->toBe(1);
});

it('shows the copied global shift labels in the seven day form', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $global = groupScheduleUiShift([
        'name' => 'Guru Reguler',
        'start_time' => '07:00:00',
        'end_time' => '15:30:00',
    ]);
    groupScheduleUiSave($group, groupScheduleUiDays($global), '2026-11-19');

    $html = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->call('copyFromGlobal')
        ->html();

    $daySection = strstr($html, 'data-testid="seven-day-section"');
    $daySection = $daySection === false ? '' : strstr($daySection, 'data-testid="form-footer"', true);

    expect($daySection)->toContain('value="'.$global->id.'" selected>Guru Reguler · 07:00–15:30</option>')
        ->and(substr_count((string) $daySection, 'value="'.$global->id.'" selected>'))->toBe(6);
});

it('adds a rule for an active unit from the database', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift(['school_unit_id' => $unit->id]);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Aturan khusus SD.')
        ->call('preview')
        ->call('confirm');

    expect(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $unit->id)->count())->toBe(7);
});

it('refuses duplicate scopes and points the admin to edit or revision', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift(['school_unit_id' => $unit->id]);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19', $unit->id);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Duplikat aturan SD.')
        ->call('preview')
        ->assertHasErrors('formUnitId');

    expect(AttendanceGroupWorkSchedule::query()->where('school_unit_id', $unit->id)->count())->toBe(7);
});

it('copies the global schedule into a unit draft without saving it', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');
    $before = AttendanceGroupWorkSchedule::query()->count();

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->call('copyFromGlobal');

    expect($component->get('days.0.work_shift_id'))->toBe((string) $shift->id)
        ->and($component->get('days.5.work_shift_id'))->toBe((string) $shift->id)
        ->and($component->get('days.6.is_working_day'))->toBeFalse()
        ->and($component->get('copyMessage'))->toContain('draft unit')
        ->and(AttendanceGroupWorkSchedule::query()->count())->toBe($before);
});

it('validates global shifts before copying them to a unit draft', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('SD');
    $shift = groupScheduleUiShift();
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19');
    $shift->update(['is_active' => false]);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('formUnitId', $unit->id)
        ->call('copyFromGlobal')
        ->assertHasErrors('work_shift_id');
});

it('copies Monday to Tuesday through Friday only', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift();
    $other = groupScheduleUiShift(['start_time' => '09:00:00', 'end_time' => '13:00:00']);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.is_working_day', true)
        ->set('days.0.work_shift_id', (string) $weekday->id)
        ->set('days.1.work_shift_id', (string) $other->id)
        ->set('days.4.work_shift_id', (string) $other->id)
        ->call('copyMondayToWeekdays');

    expect($component->get('days.1.work_shift_id'))->toBe((string) $weekday->id)
        ->and($component->get('days.4.work_shift_id'))->toBe((string) $weekday->id)
        ->and(array_keys($component->get('days.1')))->toBe(['weekday', 'is_working_day', 'work_shift_id']);
});

it('does not overwrite Saturday when copying Monday through Friday', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift();
    $saturday = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '12:00:00']);

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.is_working_day', true)
        ->set('days.0.work_shift_id', (string) $weekday->id)
        ->set('days.5.is_working_day', true)
        ->set('days.5.work_shift_id', (string) $saturday->id)
        ->call('copyMondayToWeekdays');

    expect($component->get('days.5.work_shift_id'))->toBe((string) $saturday->id)
        ->and($component->get('copyMessage'))->toContain('Sabtu dan Minggu tidak diubah');
});

it('does not overwrite Sunday when copying Monday through Friday', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift();

    $component = Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days.0.is_working_day', true)
        ->set('days.0.work_shift_id', (string) $weekday->id)
        ->set('days.6.is_working_day', false)
        ->call('copyMondayToWeekdays');

    expect($component->get('days.6.is_working_day'))->toBeFalse()
        ->and($component->get('days.6.work_shift_id'))->toBe('');
});

it('requires exactly seven normalized days', function () {
    $group = groupScheduleUiGroup();

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', array_slice(groupScheduleUiDays(groupScheduleUiShift()), 0, 6))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Jadwal tidak lengkap.')
        ->call('preview')
        ->assertHasErrors('days');
});

it('creates a revision without overwriting the old schedule', function () {
    $group = groupScheduleUiGroup();
    $oldShift = groupScheduleUiShift();
    $newShift = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($oldShift), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openScopeForm', null)
        ->assertSet('isRevisionForm', true)
        ->set('days', groupScheduleUiDays($newShift))
        ->set('effectiveFrom', '2026-12-01')
        ->set('changeReason', 'Jam kerja Desember.')
        ->call('preview')
        ->call('confirm')
        ->assertDispatched('annur-toast', message: 'Jam kerja berhasil diperbarui.', type: 'success');

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(14)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->distinct()->pluck('revision_key')->count())->toBe(2);
});

it('preserves history with actor reason and status', function () {
    $group = groupScheduleUiGroup();
    $oldShift = groupScheduleUiShift();
    $newShift = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($oldShift), '2026-11-19');

    $service = app(AttendanceGroupWorkScheduleService::class);
    $admin = groupScheduleUiAdmin();
    $days = groupScheduleUiDays($newShift);
    $preview = $service->preview($group->id, $days, '2026-12-01', 'Jam kerja Desember.', $admin->id);
    $service->saveRevision($group->id, $days, '2026-12-01', 'Jam kerja Desember.', $admin->id, $preview['state_version']);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Riwayat Perubahan')
        ->assertSee('Penetapan jam kerja.')
        ->assertSee('Jam kerja Desember.')
        ->assertSee('Default')
        ->assertSee($admin->name);

    expect(AttendanceGroupWorkSchedule::query()
        ->where('attendance_group_id', $group->id)
        ->whereDate('effective_from', '2026-11-19')
        ->whereNotNull('effective_until')
        ->count())->toBe(7);
});

it('labels future revisions as akan berlaku and current revisions as aktif', function () {
    $group = groupScheduleUiGroup();
    $oldShift = groupScheduleUiShift();
    $newShift = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($oldShift), '2026-11-19');

    $service = app(AttendanceGroupWorkScheduleService::class);
    $admin = groupScheduleUiAdmin();
    $days = groupScheduleUiDays($newShift);
    $preview = $service->preview($group->id, $days, '2026-12-01', 'Jadwal Desember.', $admin->id);
    $service->saveRevision($group->id, $days, '2026-12-01', 'Jadwal Desember.', $admin->id, $preview['state_version']);

    Livewire::actingAs($admin)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Aktif')
        ->assertSee('Akan Berlaku');
});

it('uses effective_from when reporting the current status', function () {
    $group = groupScheduleUiGroup();
    groupScheduleUiSave($group, groupScheduleUiDays(groupScheduleUiShift()), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Aktif')
        ->assertDontSee('Akan Berlaku');
});

it('does not display a school unit code twice', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('Sekolah Dasar');
    expect($unit->code)->not->toBe('Sekolah Dasar');

    groupScheduleUiSave($group, groupScheduleUiDays(groupScheduleUiShift()), '2026-11-19');
    groupScheduleUiSave($group, groupScheduleUiDays(groupScheduleUiShift()), '2026-11-19', $unit->id);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Sekolah Dasar')
        ->assertDontSee($unit->code.' · Sekolah Dasar')
        ->assertDontSee($unit->code.' (Sekolah Dasar)')
        ->assertDontSee($unit->code.' — Sekolah Dasar');
});

it('shows inactive unit history but blocks new configuration for it', function () {
    $group = groupScheduleUiGroup();
    $unit = groupScheduleUiUnit('TK');
    $shift = groupScheduleUiShift(['school_unit_id' => $unit->id]);
    groupScheduleUiSave($group, groupScheduleUiDays($shift), '2026-11-19', $unit->id);

    $unit->update(['is_active' => false]);

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('TK')
        ->assertSee('Unit Nonaktif')
        ->assertDontSee('Nonaktifkan Aturan')
        ->call('openForm')
        ->assertDontSee('>TK</option>', false)
        ->call('openScopeForm', $unit->id)
        ->assertHasErrors('formUnitId');
});

it('protects the page with the attendance schedule policy', function () {
    $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);

    Livewire::actingAs($employee)
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->assertForbidden();

    groupScheduleUiGroup('Guru');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->assertOk()
        ->assertSee('Tambah Aturan');
});

it('does not mutate schedules when the form is cancelled', function () {
    $group = groupScheduleUiGroup();
    $oldShift = groupScheduleUiShift();
    $newShift = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($oldShift), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openScopeForm', null)
        ->set('days', groupScheduleUiDays($newShift))
        ->set('changeReason', 'Perubahan dibatalkan.')
        ->call('closeForm')
        ->assertSet('isFormOpen', false);

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(7)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->first()?->work_shift_id)->toBe($oldShift->id);
});

it('rejects a second confirmation from a double submit', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Penetapan awal.')
        ->call('preview')
        ->call('confirm')
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(7);
});

it('rejects a stale preview after the form draft changes', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Alasan awal.')
        ->call('preview')
        ->set('changeReason', 'Alasan sudah diubah.')
        ->call('confirm')
        ->assertHasErrors('confirmation');

    expect(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(0);
});

it('dispatches a success toast after saving', function () {
    $group = groupScheduleUiGroup();
    $shift = groupScheduleUiShift();

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->call('openForm')
        ->set('days', groupScheduleUiDays($shift))
        ->set('effectiveFrom', '2026-11-19')
        ->set('changeReason', 'Penetapan awal kelompok.')
        ->call('preview')
        ->call('confirm')
        ->assertDispatched('annur-toast', message: 'Jam kerja berhasil disimpan.', type: 'success');
});

it('keeps legacy global schedules rendering as default rules', function () {
    $group = groupScheduleUiGroup();
    groupScheduleUiSave($group, groupScheduleUiDays(groupScheduleUiShift()), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee('Default')
        ->assertSee('Semua Unit')
        ->assertDontSee('Khusus Unit');

    expect(AttendanceGroupWorkSchedule::query()->whereNull('school_unit_id')->count())->toBe(7);
});

it('shows the complete seven day detail for the selected scope', function () {
    $group = groupScheduleUiGroup();
    $weekday = groupScheduleUiShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $saturday = groupScheduleUiShift(['start_time' => '08:00:00', 'end_time' => '12:00:00']);
    groupScheduleUiSave($group, groupScheduleUiDays($weekday, $saturday), '2026-11-19');

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertDontSee('Detail Jadwal')
        ->call('openDetail', null)
        ->assertSet('isDetailOpen', true)
        ->assertSeeHtml('data-testid="schedule-detail-modal"')
        ->assertSeeHtml('data-testid="modal-detail-day-1"')
        ->assertSeeHtml('data-testid="modal-detail-day-6"')
        ->assertSeeHtml('data-testid="modal-detail-day-7"')
        ->assertSee('Senin')
        ->assertSee('Selasa')
        ->assertSee('Rabu')
        ->assertSee('Kamis')
        ->assertSee('Jumat')
        ->assertSee('Sabtu')
        ->assertSee('Minggu')
        ->assertSee('Toleransi 15 menit')
        ->assertSee('Sabtu diatur terpisah dari Senin–Jumat.');
});

it('keeps group listing queries bounded as group count grows', function () {
    $admin = groupScheduleUiAdmin();
    groupScheduleUiGroup('Guru Satu');

    $countQueries = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($admin)->test(AttendanceGroupWorkScheduleManagement::class)->html();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))->count();
    };

    $oneGroupQueries = $countQueries();
    AttendanceGroup::factory()->count(10)->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);

    expect($oneGroupQueries)->toBe($countQueries());
});

it('does not offer regular schedule forms to shift or non attendance groups', function (array $attributes, string $message) {
    $group = AttendanceGroup::factory()->create(array_merge(['is_active' => true], $attributes));

    Livewire::actingAs(groupScheduleUiAdmin())
        ->test(AttendanceGroupWorkScheduleManagement::class)
        ->call('selectGroup', $group->id)
        ->assertSee($message)
        ->assertDontSee('Atur Jam Kerja')
        ->assertDontSee('Tambah Aturan');
})->with([
    'shift' => [['schedule_mode' => AttendanceScheduleMode::Shift, 'is_attendance_required' => true], 'Mengikuti jadwal shift pegawai.'],
    'non attendance' => [['schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => false], 'Tidak diwajibkan melakukan absensi.'],
]);
