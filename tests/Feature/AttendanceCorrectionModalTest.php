<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\SchoolLevel;
use App\Livewire\AttendanceRecap;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceCorrectionService;
use App\Services\AttendanceRecapService;
use App\Services\AttendanceSessionTargetResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-06 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function recap2fActor(string $role = User::ROLE_SUPER_ADMIN, ?SchoolLevel $level = null): User
{
    return User::factory()->create([
        'role' => $role,
        'school_level' => $level,
        'is_active' => true,
    ]);
}

function recap2fEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

function recap2fAssignUnit(
    Employee $employee,
    SchoolUnit $unit,
    string $from = '2025-01-01',
    ?string $until = null,
    bool $primary = true,
): EmployeeUnit {
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => $from,
        'effective_until' => $until,
        'is_primary' => $primary,
    ]);
}

function recap2fSchedule(Employee $employee, WorkShift $shift, int $weekday = 7): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => $weekday,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $shift->school_unit_id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

function recap2fShiftEmployee(Employee $employee): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);

    return $group;
}

function recap2fRegularSetup(?SchoolUnit $unit = null): array
{
    $unit ??= SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $employee = recap2fEmployee(['name' => 'Ustadz Fulan', 'employee_number' => 'NIP-2F']);
    recap2fAssignUnit($employee, $unit);
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    recap2fSchedule($employee, $shift);

    return [$employee, $unit, $shift];
}

it('opens the correction modal for an authorized super admin with a regular virtual session', function () {
    [$employee, $unit] = recap2fRegularSetup();

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSet('isCorrectionOpen', true)
        ->assertSet('selectedOccurrenceKey', EmployeeAttendance::regularOccurrenceKey('2026-12-06'))
        ->assertSee('Koreksi Absensi')
        ->assertSee('Ustadz Fulan')
        ->assertSee('NIP-2F')
        ->assertSee($unit->name)
        ->assertSee('Shift Pagi')
        ->assertSee('Sesi virtual jadwal')
        ->assertSee('Simpan Koreksi Sesi')
        ->assertSee('Simpan Keputusan Harian')
        ->assertDontSee('Mode baca saja')
        ->assertSeeHtml('data-testid="attendance-correction-modal"');
});

it('lets an admin kepegawaian save a trimmed session correction and a daily decision', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor(User::ROLE_ADMIN_KEPEGAWAIAN);

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', '   Dikonfirmasi melalui surat tugas.   ')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Koreksi sesi berhasil disimpan.', type: 'success');

    $session = EmployeeAttendanceSessionCorrection::query()->sole();

    expect($session->employee_id)->toBe($employee->id)
        ->and($session->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($session->reason)->toBe('Dikonfirmasi melalui surat tugas.')
        ->and($session->updated_by)->toBe($actor->id)
        ->and($session->employee_attendance_id)->toBeNull()
        ->and(EmployeeAttendance::query()->count())->toBe(0)
        ->and($component->get('sessionDecisionToken'))->not->toBe('');

    $component
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Izin resmi disetujui.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Keputusan rekap harian berhasil disimpan.', type: 'success');

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and(EmployeeAttendanceDailyDecision::query()->sole()->reason)->toBe('Izin resmi disetujui.')
        ->and($session->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($component->get('dailyDecisionToken'))->not->toBe('');
});

it('keeps TU unit read only for writes while allowing a scoped modal read', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $employee = recap2fEmployee(['name' => 'Guru SD']);
    recap2fAssignUnit($employee, $unit);
    $shift = WorkShift::factory()->forUnit($unit)->create(['name' => 'Shift Pagi']);
    recap2fSchedule($employee, $shift);
    $tuUnit = recap2fActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSet('isCorrectionOpen', true)
        ->assertSee('Guru SD')
        ->assertSee('Mode baca saja')
        ->assertDontSee('Simpan Koreksi Sesi')
        ->assertDontSee('Simpan Keputusan Harian');

    Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('dailyStatus', 'present')
        ->set('dailyReason', 'Percobaan TU Unit.')
        ->call('saveDailyDecision')
        ->assertForbidden();

    Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', 'present')
        ->set('sessionReason', 'Percobaan TU Unit.')
        ->call('saveSessionCorrection')
        ->assertForbidden();

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0);
});

it('denies the recap correction surface to regular admins and employees', function (string $role) {
    Livewire::actingAs(recap2fActor($role))
        ->test(AttendanceRecap::class)
        ->assertForbidden();
})->with([
    'regular admin' => User::ROLE_ADMIN,
    'employee' => User::ROLE_EMPLOYEE,
]);

it('shows original check in and check out evidence with GPS and selfie unchanged', function () {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => '2026-12-06 15:05:00',
        'check_in_latitude' => -6.2000000,
        'check_in_longitude' => 106.8166667,
        'check_in_accuracy_meters' => 8,
        'check_in_distance_meters' => 4,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/original-in.jpg',
        'check_out_latitude' => -6.2001000,
        'check_out_longitude' => 106.8167000,
        'check_out_accuracy_meters' => 6,
        'check_out_distance_meters' => 3,
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => 'attendance/original-out.jpg',
    ]);
    $original = $attendance->getRawOriginal();

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('06.55')
        ->assertSee('15.05')
        ->assertSee('-6.2000000')
        ->assertSee('GPS:')
        ->assertSee('Selfie tersedia')
        ->assertSee('Attendance Aktual')
        ->set('sessionStatus', 'present')
        ->set('sessionReason', 'Bukti asli diverifikasi admin.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $fresh = $attendance->fresh();

    foreach (['check_in_at', 'check_out_at', 'check_in_latitude', 'check_in_longitude', 'check_in_selfie_path', 'check_out_latitude', 'check_out_longitude', 'check_out_selfie_path'] as $field) {
        expect($fresh->getRawOriginal($field))->toBe($original[$field]);
    }
});

it('renders private check in and check out selfie thumbnails with the correct attendance and types', function () {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => '2026-12-06 15:05:00',
        'check_in_latitude' => -6.2000000,
        'check_in_longitude' => 106.8166667,
        'check_in_accuracy_meters' => 8,
        'check_in_distance_meters' => 4,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/check-in-private.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_out_latitude' => -6.2001000,
        'check_out_longitude' => 106.8167000,
        'check_out_accuracy_meters' => 6,
        'check_out_distance_meters' => 3,
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => 'attendance/selfies/check-out-private.jpg',
        'check_out_selfie_mime_type' => 'image/jpeg',
    ]);
    $original = $attendance->getRawOriginal();
    $checkInUrl = route('daily-attendance-monitoring.selfie', ['attendance' => $attendance->id, 'type' => 'check-in']);
    $checkOutUrl = route('daily-attendance-monitoring.selfie', ['attendance' => $attendance->id, 'type' => 'check-out']);

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSeeHtml('data-testid="correction-selfie-check-in"')
        ->assertSeeHtml('data-testid="correction-selfie-check-out"')
        ->assertSee($checkInUrl, false)
        ->assertSee($checkOutUrl, false)
        ->assertSee('alt="Selfie check-in Ustadz Fulan"', false)
        ->assertSee('alt="Selfie check-out Ustadz Fulan"', false)
        ->assertSee('06.55')
        ->assertSee('15.05')
        ->assertSee('-6.2000000')
        ->assertSee('Akurasi 8.00 m')
        ->assertDontSee('attendance/selfies/check-in-private.jpg')
        ->assertDontSee('attendance/selfies/check-out-private.jpg');

    expect($attendance->fresh()->getRawOriginal())->toEqual($original);
});

it('renders an unavailable placeholder when only one side has a selfie', function (string $availableSide) {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 07:00:00',
        'check_out_at' => '2026-12-06 15:00:00',
        $availableSide.'_selfie_disk' => 'local',
        $availableSide.'_selfie_path' => 'attendance/selfies/'.$availableSide.'.jpg',
        $availableSide.'_selfie_mime_type' => 'image/jpeg',
    ]);
    $availableType = str_replace('_', '-', $availableSide);
    $missingType = $availableSide === 'check_in' ? 'check-out' : 'check-in';

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSeeHtml('data-testid="correction-selfie-'.$availableType.'"')
        ->assertSeeHtml('data-testid="correction-selfie-unavailable-'.$missingType.'"')
        ->assertSee('Foto tidak tersedia')
        ->assertSee(route('daily-attendance-monitoring.selfie', [
            'attendance' => $attendance->id,
            'type' => $availableType,
        ]), false)
        ->assertDontSee(route('daily-attendance-monitoring.selfie', [
            'attendance' => $attendance->id,
            'type' => $missingType,
        ]), false);
})->with([
    'only check in' => 'check_in',
    'only check out' => 'check_out',
]);

it('renders separate unavailable placeholders when neither physical attendance selfie exists', function () {
    [$employee] = recap2fRegularSetup();
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 07:00:00',
        'check_out_at' => '2026-12-06 15:00:00',
    ]);

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSeeHtml('data-testid="correction-selfie-unavailable-check-in"')
        ->assertSeeHtml('data-testid="correction-selfie-unavailable-check-out"')
        ->assertDontSee('/kepegawaian/monitoring-absensi/selfie/');
});

it('distinguishes deleted selfies from selfies that were never available', function () {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 07:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/deleted.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_deleted_at' => '2026-12-06 08:00:00',
    ]);

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSeeHtml('data-testid="correction-selfie-deleted-check-in"')
        ->assertSeeHtml('data-testid="correction-selfie-unavailable-check-out"')
        ->assertSee('Foto telah dihapus')
        ->assertSee('Foto tidak tersedia')
        ->assertDontSee(route('daily-attendance-monitoring.selfie', [
            'attendance' => $attendance->id,
            'type' => 'check-in',
        ]), false);
});

it('provides a client side fallback for physically missing private selfie files', function () {
    [$employee] = recap2fRegularSetup();
    EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 07:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/physically-missing.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
    ]);

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSeeHtml('x-on:error="imageFailed = true"')
        ->assertSeeHtml('x-show="imageFailed"')
        ->assertSeeHtml('data-testid="correction-selfie-fallback-check-in"');

    expect($component->html())
        ->toContain('wire:key="correction-evidence-')
        ->toContain('aspect-[4/3]', 'object-cover', 'overflow-hidden', 'rounded-lg', 'w-full');
});

it('switches private selfie URLs with the selected satpam session', function () {
    $employee = recap2fEmployee();
    recap2fShiftEmployee($employee);
    $firstShift = WorkShift::factory()->create(['code' => 'PAGI', 'start_time' => '07:00:00', 'end_time' => '15:00:00']);
    $secondShift = WorkShift::factory()->create(['code' => 'SORE', 'start_time' => '15:00:00', 'end_time' => '23:00:00']);
    $first = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 07:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/first-in.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
    ]);
    $second = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 15:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/second-in.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
    ]);
    $firstUrl = route('daily-attendance-monitoring.selfie', ['attendance' => $first->id, 'type' => 'check-in']);
    $secondUrl = route('daily-attendance-monitoring.selfie', ['attendance' => $second->id, 'type' => 'check-in']);

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSet('selectedOccurrenceKey', $first->occurrence_key)
        ->assertSee($firstUrl, false)
        ->assertDontSee($secondUrl, false);

    $component
        ->call('selectCorrectionSession', $second->occurrence_key)
        ->assertSet('selectedOccurrenceKey', $second->occurrence_key)
        ->assertSee($secondUrl, false)
        ->assertDontSee($firstUrl, false)
        ->assertSet('sessionDecisionToken', '');
});

it('shows a private selfie thumbnail to TU only inside its historical unit scope', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $employee = recap2fEmployee(['name' => 'Guru SD']);
    recap2fAssignUnit($employee, $sd);
    $shift = WorkShift::factory()->forUnit($sd)->create();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'work_shift_id' => $shift->id,
        'school_unit_id' => $sd->id,
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 07:00:00',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/tu-scope.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
    ]);

    Livewire::actingAs(recap2fActor(User::ROLE_TU_UNIT, SchoolLevel::SD))
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee(route('daily-attendance-monitoring.selfie', [
            'attendance' => $attendance->id,
            'type' => 'check-in',
        ]), false)
        ->assertSee('Mode baca saja')
        ->assertDontSee('Simpan Koreksi Sesi');
});

it('shows a missing check out without inventing a check out time', function () {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
    ]);

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('Belum check-out')
        ->set('sessionStatus', 'present')
        ->set('sessionReason', 'Hadir administratif tanpa menutup sesi.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    expect($attendance->fresh()->check_out_at)->toBeNull();
});

it('allows a virtual regular target correction without creating attendance evidence', function () {
    [$employee] = recap2fRegularSetup();

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('Sesi virtual jadwal')
        ->assertSee('Belum ada bukti absensi aktual.')
        ->assertDontSee('/kepegawaian/monitoring-absensi/selfie/')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Jadwal kerja ada, check-in belum tercatat.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $correction = EmployeeAttendanceSessionCorrection::query()->sole();

    expect($correction->employee_attendance_id)->toBeNull()
        ->and($correction->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and(EmployeeAttendance::query()->count())->toBe(0)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0);
});

it('loads each satpam shift with its own token and never mutates the other shift', function () {
    $employee = recap2fEmployee();
    recap2fShiftEmployee($employee);
    $firstShift = WorkShift::factory()->create([
        'code' => 'PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $secondShift = WorkShift::factory()->create([
        'code' => 'SORE',
        'name' => 'Shift Sore',
        'start_time' => '15:00:00',
        'end_time' => '23:00:00',
    ]);
    $firstAttendance = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => '2026-12-06 15:02:00',
    ]);
    $secondAttendance = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-06')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 14:55:00',
        'check_out_at' => '2026-12-06 23:01:00',
    ]);
    $firstOriginal = $firstAttendance->getRawOriginal();
    $secondOriginal = $secondAttendance->getRawOriginal();

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('Shift Pagi')
        ->assertSee('Shift Sore')
        ->assertSee('Sesi 1')
        ->assertSee('Sesi 2');

    $component->call('selectCorrectionSession', $firstAttendance->occurrence_key)
        ->assertSet('selectedOccurrenceKey', $firstAttendance->occurrence_key)
        ->assertSet('sessionDecisionToken', '')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('sessionReason', 'Sakit pada shift pertama.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $firstToken = $component->get('sessionDecisionToken');
    expect($firstToken)->not->toBe('');

    $component->call('selectCorrectionSession', $secondAttendance->occurrence_key)
        ->assertSet('selectedOccurrenceKey', $secondAttendance->occurrence_key)
        ->assertSet('sessionDecisionToken', '')
        ->assertSet('sessionStatus', '')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('sessionReason', 'Izin pada shift kedua.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $secondToken = $component->get('sessionDecisionToken');
    expect($secondToken)->not->toBe('')
        ->and($secondToken)->not->toBe($firstToken);

    $component->call('selectCorrectionSession', $firstAttendance->occurrence_key)
        ->assertSet('sessionDecisionToken', $firstToken)
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Shift pertama diklarifikasi hadir.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $firstCorrection = EmployeeAttendanceSessionCorrection::query()
        ->where('occurrence_key', $firstAttendance->occurrence_key)
        ->sole();
    $secondCorrection = EmployeeAttendanceSessionCorrection::query()
        ->where('occurrence_key', $secondAttendance->occurrence_key)
        ->sole();

    expect($firstCorrection->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($secondCorrection->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(2)
        ->and($firstAttendance->fresh()->getRawOriginal('check_in_at'))->toBe($firstOriginal['check_in_at'])
        ->and($firstAttendance->fresh()->getRawOriginal('check_out_at'))->toBe($firstOriginal['check_out_at'])
        ->and($secondAttendance->fresh()->getRawOriginal('check_in_at'))->toBe($secondOriginal['check_in_at'])
        ->and($secondAttendance->fresh()->getRawOriginal('check_out_at'))->toBe($secondOriginal['check_out_at']);
});

it('updates the grid from the daily decision without deriving it from session status', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();
    $service = app(AttendanceRecapService::class);

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Hadir secara administratif.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $afterSession = collect($service->report($actor, 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $employee->id)['cells']['2026-12-06'];

    expect($afterSession['is_administrative'])->toBeFalse()
        ->and($afterSession['status'])->toBe('not_checked_in');

    $component->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Izin harian resmi.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors()
        ->assertSeeHtml('aria-label="Keputusan admin"')
        ->assertSee('Keputusan admin: Izin');

    $afterDaily = collect($service->report($actor, 2026, 12)['employees']->items())
        ->firstWhere('employee.id', $employee->id)['cells']['2026-12-06'];

    expect($afterDaily['is_administrative'])->toBeTrue()
        ->and($afterDaily['status'])->toBe('administrative_permitted')
        ->and($afterDaily['indicator'])->toBe('I')
        ->and($afterDaily['machine_status'])->toBe('not_checked_in')
        ->and($afterDaily['machine_indicator'])->toBe('B')
        ->and(EmployeeAttendanceSessionCorrection::query()->sole()->administrative_status)
        ->toBe(AdministrativeAttendanceStatus::Present);
});

it('rejects oversized reasons and invalid administrative statuses', function () {
    [$employee] = recap2fRegularSetup();

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', str_repeat('a', 1001))
        ->call('saveSessionCorrection')
        ->assertHasErrors('sessionReason');

    $component->set('sessionReason', 'Alasan valid.')
        ->set('sessionStatus', 'holiday')
        ->call('saveSessionCorrection')
        ->assertHasErrors('sessionStatus');

    $component->set('dailyStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('dailyReason', str_repeat('a', 1001))
        ->call('saveDailyDecision')
        ->assertHasErrors('dailyReason');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0);
});

it('saves session and daily decisions without a reason and normalizes whitespace to null', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', "   \t  ")
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->assertSet('sessionReason', null);

    $session = EmployeeAttendanceSessionCorrection::query()->sole();

    expect($session->reason)->toBeNull()
        ->and($session->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($session->updated_by)->toBe($actor->id)
        ->and($component->get('sessionDecisionToken'))->not->toBe('');

    $component
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', '   ')
        ->call('saveDailyDecision')
        ->assertHasNoErrors()
        ->assertSet('dailyReason', null);

    $daily = EmployeeAttendanceDailyDecision::query()->sole();

    expect($daily->reason)->toBeNull()
        ->and($daily->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($daily->updated_by)->toBe($actor->id)
        ->and($component->get('dailyDecisionToken'))->not->toBe('');
});

it('clears an existing reason to null on edit and refreshes the decision token', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Alasan awal sesi.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $sessionTokenWithReason = $component->get('sessionDecisionToken');

    expect(EmployeeAttendanceSessionCorrection::query()->sole()->reason)->toBe('Alasan awal sesi.');

    $component
        ->set('sessionReason', '')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $session = EmployeeAttendanceSessionCorrection::query()->sole();

    expect($session->reason)->toBeNull()
        ->and($component->get('sessionDecisionToken'))->not->toBe($sessionTokenWithReason);

    $component
        ->set('dailyStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('dailyReason', 'Alasan awal harian.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    $dailyTokenWithReason = $component->get('dailyDecisionToken');

    expect(EmployeeAttendanceDailyDecision::query()->sole()->reason)->toBe('Alasan awal harian.');

    $component
        ->set('dailyReason', '   ')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    expect(EmployeeAttendanceDailyDecision::query()->sole()->reason)->toBeNull()
        ->and($component->get('dailyDecisionToken'))->not->toBe($dailyTokenWithReason);
});

it('renders optional reason labels and responsive action button layout', function () {
    [$employee] = recap2fRegularSetup();

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Alasan untuk memunculkan tombol batal.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Alasan harian untuk memunculkan tombol batal.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    $blade = file_get_contents(resource_path('views/livewire/attendance-recap.blade.php'));

    $component
        ->assertSee('Alasan Koreksi Sesi (Opsional)')
        ->assertSee('Alasan Keputusan Harian (Opsional)')
        ->assertSee('Tambahkan keterangan jika diperlukan...')
        ->assertSee('Batalkan Koreksi Sesi')
        ->assertSee('Simpan Koreksi Sesi')
        ->assertSee('Batalkan Keputusan Harian')
        ->assertSee('Simpan Keputusan Harian');

    expect($blade)
        ->toContain('sm:justify-between')
        ->toContain('flex-col gap-2 pt-1 sm:flex-row')
        ->toContain('w-full rounded-xl border border-error')
        ->toContain('w-full rounded-xl bg-primary')
        ->not->toContain('Alasan Koreksi Sesi <span')
        ->not->toContain('*</span>')
        ->and(substr_count($blade, 'inline-flex shrink-0 whitespace-nowrap'))->toBeGreaterThanOrEqual(2);
});

it('renders the polished modal hierarchy as responsive independent session and daily cards', function () {
    [$employee, $unit] = recap2fRegularSetup();

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('Koreksi Absensi')
        ->assertSee('Ustadz Fulan')
        ->assertSee('NIP')
        ->assertSee('NIP-2F')
        ->assertSee($unit->name)
        ->assertSee('Koreksi sesi tidak mengubah bukti check-in, GPS, selfie, atau jam operasional.')
        ->assertSee('Belum dikoreksi')
        ->assertSee('Bukti Absensi Asli')
        ->assertSee('Koreksi Satu Sesi')
        ->assertSee('Berlaku hanya untuk sesi atau shift yang sedang dipilih.')
        ->assertSee('Status ini menentukan H/I/S/A pada tabel Rekap untuk tanggal tersebut.')
        ->assertSee('Terpisah dari koreksi sesi dan berlaku untuk seluruh hari pegawai.')
        ->assertSee('Belum ada keputusan harian. Rekap masih menggunakan indikator mesin.')
        ->assertSeeHtml('data-testid="correction-two-column-layout"')
        ->assertSeeHtml('data-testid="session-correction-column"')
        ->assertSeeHtml('data-testid="session-correction-form-card"')
        ->assertSeeHtml('data-testid="daily-correction-column"')
        ->assertSeeHtml('data-testid="daily-correction-form-card"');

    $blade = file_get_contents(resource_path('views/livewire/attendance-recap.blade.php'));
    preg_match('/<footer\b[^>]*>(.*?)<\/footer>/s', $blade, $footerMatches);

    expect($blade)
        ->toContain('lg:grid-cols-[minmax(0,1.25fr)_minmax(20rem,0.75fr)]')
        ->toContain('grid min-w-0 gap-2 sm:grid-cols-2')
        ->toContain('min-w-0 rounded-xl border p-3 text-left')
        ->toContain('flex flex-col gap-2 pt-1 sm:flex-row')
        ->toContain('max-h-[92vh]', 'overflow-y-auto', 'overscroll-contain')
        ->and($footerMatches)->toHaveCount(2)
        ->and($footerMatches[1])->toContain('wire:click="closeCorrection"', '>Tutup<')
        ->not->toContain('saveSessionCorrection', 'saveDailyDecision', 'confirmCancelSessionCorrection', 'confirmCancelDailyDecision');
});

it('saves a session and daily decision without any reason through the service', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();
    $service = app(AttendanceCorrectionService::class);

    $session = $service->saveSessionCorrection(
        $actor,
        $employee,
        '2026-12-06',
        EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        AdministrativeAttendanceStatus::Present,
        null,
    );

    $daily = $service->saveDailyDecision(
        $actor,
        $employee,
        '2026-12-06',
        AdministrativeAttendanceStatus::Permitted,
        "   \n ",
    );

    expect($session->reason)->toBeNull()
        ->and($daily->reason)->toBeNull();
});

it('rejects a stale decision token and refreshes the latest decision explicitly', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();
    $otherEditor = recap2fActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $correctionService = app(AttendanceCorrectionService::class);

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('dailyStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('dailyReason', 'Keputusan awal sakit.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    $staleToken = $component->get('dailyDecisionToken');
    expect($staleToken)->not->toBe('');

    $correctionService->saveDailyDecision(
        $otherEditor,
        $employee,
        '2026-12-06',
        AdministrativeAttendanceStatus::Permitted,
        'Perubahan editor lain.',
        $staleToken,
    );

    $component->set('dailyStatus', AdministrativeAttendanceStatus::Absent->value)
        ->set('dailyReason', 'Mencoba menimpa data lama.')
        ->call('saveDailyDecision')
        ->assertHasErrors('expected_decision_token')
        ->assertSee('Muat keputusan terbaru');

    expect(EmployeeAttendanceDailyDecision::query()->sole()->administrative_status)
        ->toBe(AdministrativeAttendanceStatus::Permitted);

    $component->call('refreshCorrectionDecisions')
        ->assertSet('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->assertSet('dailyReason', 'Perubahan editor lain.')
        ->assertHasNoErrors();

    $component->set('dailyStatus', AdministrativeAttendanceStatus::Absent->value)
        ->set('dailyReason', 'Keputusan terbaru setelah refresh.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    expect(EmployeeAttendanceDailyDecision::query()->sole()->administrative_status)
        ->toBe(AdministrativeAttendanceStatus::Absent);
});

it('keeps identical double submits idempotent for sessions and daily decisions', function () {
    [$employee] = recap2fRegularSetup();

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Double submit sesi aman.')
        ->call('saveSessionCorrection')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->set('dailyStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('dailyReason', 'Double submit harian aman.')
        ->call('saveDailyDecision')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and(Schema::hasTable('employee_attendance_correction_histories'))->toBeFalse()
        ->and($component->get('sessionDecisionToken'))->not->toBe('')
        ->and($component->get('dailyDecisionToken'))->not->toBe('');
});

it('cancels session and daily decisions independently without deleting attendance', function () {
    [$employee] = recap2fRegularSetup();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
    ]);

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Koreksi sesi akan dibatalkan.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Keputusan harian akan dibatalkan.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    $component->call('cancelSessionCorrection')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Koreksi sesi berhasil dibatalkan.', type: 'success');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(1);

    $component->set('sessionStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('sessionReason', 'Koreksi sesi dibuat ulang.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->call('cancelDailyDecision')
        ->assertHasNoErrors()
        ->assertDispatched('annur-toast', message: 'Keputusan harian berhasil dibatalkan.', type: 'success');

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(0)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and(EmployeeAttendance::query()->count())->toBe(1)
        ->and($attendance->fresh()->check_in_at)->not->toBeNull();
});

it('shows no invented session for an unresolved satpam but still allows a manual daily decision', function () {
    $employee = recap2fEmployee();
    $group = recap2fShiftEmployee($employee);
    $allowedShift = WorkShift::factory()->create(['name' => 'Shift Cadangan']);
    $group->allowedShifts()->attach($allowedShift->id, ['sort_order' => 1]);

    $component = Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->assertSee('Shift wajib belum dapat dipastikan.')
        ->assertSeeHtml('data-testid="correction-no-session"')
        ->assertSet('selectedOccurrenceKey', '')
        ->assertDontSee('Shift Cadangan')
        ->assertDontSee('/kepegawaian/monitoring-absensi/selfie/')
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Keputusan harian manual tanpa target sesi.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('opens an overnight session on its work date instead of its check out date', function () {
    $employee = recap2fEmployee();
    $shift = WorkShift::factory()->overnight()->create([
        'code' => 'MALAM',
        'name' => 'Shift Malam',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-25 22:55:00',
        'check_out_at' => '2026-12-26 07:02:00',
    ]);

    Livewire::actingAs(recap2fActor())
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-25')
        ->assertSee('Shift Malam')
        ->assertSee('23.00')
        ->assertSee('07.00')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Shift malam diverifikasi.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors();

    $correction = EmployeeAttendanceSessionCorrection::query()->sole();
    $nextDateResolution = app(AttendanceSessionTargetResolver::class)->resolve($employee, '2026-12-26');

    expect($correction->work_date->toDateString())->toBe('2026-12-25')
        ->and($correction->occurrence_key)->toBe($attendance->occurrence_key)
        ->and($correction->scheduled_end_at->format('Y-m-d H:i'))->toBe('2026-12-26 07:00')
        ->and($nextDateResolution->targets)->toBe([])
        ->and($attendance->fresh()->work_date->toDateString())->toBe('2026-12-25');
});

it('scopes modal reads to the TU unit historical assignment', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP An-Nur']);
    $moved = recap2fEmployee(['name' => 'Pegawai Pindah']);
    recap2fAssignUnit($moved, $sd, '2025-01-01', '2026-12-10');
    recap2fAssignUnit($moved, $smp, '2026-12-10');
    $smpOnly = recap2fEmployee(['name' => 'Pegawai SMP']);
    recap2fAssignUnit($smpOnly, $smp);
    $tuUnit = recap2fActor(User::ROLE_TU_UNIT, SchoolLevel::SD);

    Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $moved->id, '2026-12-06')
        ->assertSet('isCorrectionOpen', true)
        ->assertSee('Pegawai Pindah');

    expect(fn () => Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $moved->id, '2026-12-11'))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => Livewire::actingAs($tuUnit)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $smpOnly->id, '2026-12-06'))
        ->toThrow(ModelNotFoundException::class);
});

it('keeps correction detail queries constant regardless of the number of sessions', function () {
    $service = app(AttendanceRecapService::class);
    $actor = recap2fActor();

    $singleEmployee = recap2fEmployee();
    EmployeeAttendance::factory()->selectedShift(
        WorkShift::factory()->create(),
        '2026-12-06',
    )->create(['employee_id' => $singleEmployee->id]);

    $multiEmployee = recap2fEmployee();
    foreach (range(1, 3) as $index) {
        EmployeeAttendance::factory()->selectedShift(
            WorkShift::factory()->create(['code' => 'SESI-'.$index]),
            '2026-12-06',
        )->create(['employee_id' => $multiEmployee->id]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $singleDetail = $service->correctionDetail($actor, $singleEmployee->id, '2026-12-06');
    $singleQueries = count(DB::getQueryLog());
    DB::flushQueryLog();
    $multiDetail = $service->correctionDetail($actor, $multiEmployee->id, '2026-12-06');
    $multiQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($singleDetail['sessions'])->toHaveCount(1)
        ->and($multiDetail['sessions'])->toHaveCount(3)
        ->and($multiQueries)->toBe($singleQueries)
        ->and($singleQueries)->toBeLessThanOrEqual(20);
});

it('shows a custom confirmation modal before cancelling a session correction and can dismiss it safely', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Koreksi sesi untuk diuji konfirmasi.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->call('confirmCancelSessionCorrection')
        ->assertSet('pendingCancellationType', 'session')
        ->assertSee('Batalkan Koreksi Sesi?')
        ->assertSee('Status administratif sesi ini akan dihapus dan kembali menggunakan data absensi asli.')
        ->assertSee('Ya, Batalkan')
        ->assertSee('Kembali');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1);

    $component->call('dismissCancellation')
        ->assertSet('pendingCancellationType', '')
        ->assertDontSee('Batalkan Koreksi Sesi?');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1);

    $component->call('confirmCancelSessionCorrection')
        ->call('executePendingCancellation')
        ->assertHasNoErrors()
        ->assertSet('pendingCancellationType', '')
        ->assertDispatched('annur-toast', message: 'Koreksi sesi berhasil dibatalkan.', type: 'success');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0);
});

it('shows a custom confirmation modal before cancelling a daily decision and keeps it independent from session corrections', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('sessionStatus', AdministrativeAttendanceStatus::Present->value)
        ->set('sessionReason', 'Sesi tetap ada.')
        ->call('saveSessionCorrection')
        ->assertHasNoErrors()
        ->set('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->set('dailyReason', 'Harian akan dibatalkan lewat modal.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors()
        ->call('confirmCancelDailyDecision')
        ->assertSet('pendingCancellationType', 'daily')
        ->assertSee('Batalkan Keputusan Harian?')
        ->assertSee('Status kehadiran akan kembali menggunakan indikator absensi asli. Data GPS, selfie, dan jam absensi tidak berubah.');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(1);

    $component->call('dismissCancellation')
        ->assertSet('pendingCancellationType', '');

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(1);

    $component->call('confirmCancelDailyDecision')
        ->call('executePendingCancellation')
        ->assertHasNoErrors()
        ->assertSet('pendingCancellationType', '')
        ->assertDispatched('annur-toast', message: 'Keputusan harian berhasil dibatalkan.', type: 'success');

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0);
});

it('rejects stale cancellation confirmation and keeps the latest decision after explicit refresh', function () {
    [$employee] = recap2fRegularSetup();
    $actor = recap2fActor();
    $otherEditor = recap2fActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $correctionService = app(AttendanceCorrectionService::class);

    $component = Livewire::actingAs($actor)
        ->test(AttendanceRecap::class)
        ->call('openCorrection', $employee->id, '2026-12-06')
        ->set('dailyStatus', AdministrativeAttendanceStatus::Sick->value)
        ->set('dailyReason', 'Keputusan awal.')
        ->call('saveDailyDecision')
        ->assertHasNoErrors();

    $staleToken = $component->get('dailyDecisionToken');

    $correctionService->saveDailyDecision(
        $otherEditor,
        $employee,
        '2026-12-06',
        AdministrativeAttendanceStatus::Permitted,
        'Perubahan editor lain.',
        $staleToken,
    );

    $component->call('confirmCancelDailyDecision')
        ->assertSet('pendingCancellationType', 'daily')
        ->call('executePendingCancellation')
        ->assertHasErrors('expected_decision_token')
        ->assertSet('pendingCancellationType', '')
        ->assertSee('Muat keputusan terbaru');

    expect(EmployeeAttendanceDailyDecision::query()->sole()->administrative_status)
        ->toBe(AdministrativeAttendanceStatus::Permitted);

    $component->call('refreshCorrectionDecisions')
        ->assertSet('dailyStatus', AdministrativeAttendanceStatus::Permitted->value)
        ->assertSet('dailyReason', 'Perubahan editor lain.');
});

it('routes every correction write through the service without direct model writes in the component or blade', function () {
    $componentSource = file_get_contents(app_path('Livewire/AttendanceRecap.php'));
    $bladeSource = file_get_contents(resource_path('views/livewire/attendance-recap.blade.php'));

    expect($componentSource)->not->toContain(
        '->save(',
        'updateOrCreate',
        'EmployeeAttendanceSessionCorrection::',
        'EmployeeAttendanceDailyDecision::',
    )
        ->and($bladeSource)->not->toContain('::query(', 'DB::', '->save(', 'updateOrCreate', 'window.confirm', 'wire:confirm')
        ->and($componentSource)->not->toContain('window.confirm')
        ->and($bladeSource)->toContain(
            'wire:click="openCorrection',
            'wire:submit="saveSessionCorrection"',
            'wire:submit="saveDailyDecision"',
            'wire:click="confirmCancelSessionCorrection"',
            'wire:click="confirmCancelDailyDecision"',
            'wire:click="executePendingCancellation"',
            'wire:click="dismissCancellation"',
            'data-testid="cancel-confirmation-modal"',
            'data-testid="confirm-cancel-action"',
        );
});
