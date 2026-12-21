<?php

use App\Enums\AttendanceSource;
use App\Enums\SchoolLevel;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'attendance.selfie.disk' => 'local',
        'attendance.selfie.prefix' => 'attendance/selfies',
    ]);
    Storage::fake('local');
});

function gps3bSelfieActor(string $role = User::ROLE_SUPER_ADMIN, ?SchoolLevel $level = null): User
{
    $user = User::factory()->create([
        'role' => $role,
        'school_level' => $level,
        'is_active' => true,
    ]);

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
            'is_active' => true,
        ]);
    }

    return $user;
}

function gps3bSelfieUnit(string $code): SchoolUnit
{
    return SchoolUnit::factory()->create([
        'code' => $code,
        'name' => 'Unit '.$code,
        'is_active' => true,
    ]);
}

function gps3bSelfieAttendance(SchoolUnit $unit, array $overrides = []): EmployeeAttendance
{
    $employee = Employee::factory()->create([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    return EmployeeAttendance::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-02',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-02'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'school_unit_id' => $unit->id,
        'scheduled_start_at' => CarbonImmutable::parse('2026-12-02 07:00:00'),
        'scheduled_end_at' => CarbonImmutable::parse('2026-12-02 15:00:00'),
        'check_in_at' => CarbonImmutable::parse('2026-12-02 07:00:00'),
    ], $overrides));
}

function gps3bPngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
}

it('serves authorized private check-in and check-out selfies without public caching', function (string $type, string $columnPrefix) {
    $path = 'attendance/selfies/session-'.$type.'.png';
    Storage::disk('local')->put($path, gps3bPngBytes());
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'), [
        $columnPrefix.'_selfie_disk' => 'local',
        $columnPrefix.'_selfie_path' => $path,
        $columnPrefix.'_selfie_mime_type' => 'image/png',
        $columnPrefix.'_selfie_size_bytes' => strlen(gps3bPngBytes()),
        $columnPrefix.'_selfie_captured_at' => '2026-12-02 07:00:00',
    ]);

    $this->actingAs(gps3bSelfieActor())
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, $type]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Pragma', 'no-cache')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
})->with([
    'check-in' => ['check-in', 'check_in'],
    'check-out' => ['check-out', 'check_out'],
]);

it('denies direct selfie access from a TU Unit outside the historical primary unit', function () {
    gps3bSelfieUnit('SD');
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SMP'));

    $this->actingAs(gps3bSelfieActor(User::ROLE_TU_UNIT, SchoolLevel::SD))
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertForbidden();
});

it('denies employees and guests from the private selfie endpoint', function () {
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'));
    $url = route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(gps3bSelfieActor(User::ROLE_EMPLOYEE))
        ->get($url)
        ->assertRedirect(route('employee.home'));
});

it('rejects invalid photo types and extra raw path segments', function () {
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'));
    $this->actingAs(gps3bSelfieActor());

    $this->get('/kepegawaian/monitoring-absensi/selfie/'.$attendance->id.'/avatar')->assertNotFound();
    $this->get('/kepegawaian/monitoring-absensi/selfie/'.$attendance->id.'/check-in/../../.env')->assertNotFound();
});

it('rejects arbitrary metadata paths outside the managed selfie prefix', function (string $path) {
    Storage::disk('local')->put($path, gps3bPngBytes());
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'), [
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $path,
        'check_in_selfie_mime_type' => 'image/png',
    ]);

    $this->actingAs(gps3bSelfieActor())
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertNotFound();
})->with([
    'outside prefix' => 'documents/private.png',
    'path traversal' => 'attendance/selfies/../private.png',
]);

it('handles deleted and physically missing selfies as unavailable', function (array $overrides) {
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'), array_merge([
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/unavailable.png',
        'check_in_selfie_mime_type' => 'image/png',
    ], $overrides));

    $this->actingAs(gps3bSelfieActor())
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertNotFound();
})->with([
    'deleted marker' => [['check_in_selfie_deleted_at' => '2026-12-02 08:00:00']],
    'missing file' => [[]],
]);

it('rejects an unexpected disk or MIME mismatch', function (array $overrides) {
    $path = 'attendance/selfies/mismatch.png';
    Storage::disk('local')->put($path, gps3bPngBytes());
    $attendance = gps3bSelfieAttendance(gps3bSelfieUnit('SD'), array_merge([
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $path,
        'check_in_selfie_mime_type' => 'image/png',
    ], $overrides));

    $this->actingAs(gps3bSelfieActor())
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertNotFound();
})->with([
    'unexpected disk' => [['check_in_selfie_disk' => 'public']],
    'stored MIME mismatch' => [['check_in_selfie_mime_type' => 'image/jpeg']],
]);
