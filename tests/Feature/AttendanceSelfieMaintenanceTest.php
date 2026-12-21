<?php

use App\Console\Commands\CleanupExpiredAttendanceSelfies;
use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Livewire\AttendanceSelfieMaintenance;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\User;
use App\Services\AttendanceSelfieCleanupCoordinator;
use App\Services\AttendanceSelfieRetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'attendance.selfie.disk' => 'local',
        'attendance.selfie.prefix' => 'attendance/selfies',
        'attendance.selfie.retention_hours' => 720,
        'attendance.selfie.retention_chunk_size' => 2,
        'attendance.selfie.preview_ttl_seconds' => 300,
        'attendance.selfie.cleanup_lock_seconds' => 3600,
    ]);
    CarbonImmutable::setTestNow('2026-12-09 12:00:00 Asia/Jakarta');
    Storage::fake('local');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function gps6e1User(string $role, bool $isActive = true): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => $isActive,
    ]);
}

function gps6e1SelfiePath(Employee $employee, ?CarbonImmutable $capturedAt, string $side = 'check-in'): string
{
    $month = $capturedAt instanceof CarbonImmutable ? $capturedAt->format('Y/m') : '2026/11';

    return 'attendance/selfies/'.$employee->id.'/'.$month.'/'.$side.'-'.Str::uuid().'.jpg';
}

/**
 * @return array{0:EmployeeAttendance,1:Employee,2:string}
 */
function gps6e1Attendance(
    ?CarbonImmutable $capturedAt,
    bool $storeFile = true,
    string $employeeName = 'Pegawai Uji',
    array $overrides = [],
): array {
    $employee = Employee::factory()->create(['name' => $employeeName]);
    $path = gps6e1SelfiePath($employee, $capturedAt);

    $attendance = EmployeeAttendance::factory()->create(array_replace([
        'employee_id' => $employee->id,
        'work_date' => '2026-11-09',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-11-09'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'scheduled_start_at' => '2026-11-09 07:00:00',
        'scheduled_end_at' => '2026-11-09 15:00:00',
        'check_in_at' => '2026-11-09 07:00:00',
        'check_in_latitude' => '-6.2000000',
        'check_in_longitude' => '106.8166667',
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $path,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_size_bytes' => 10,
        'check_in_selfie_captured_at' => $capturedAt,
    ], $overrides));

    if ($storeFile) {
        Storage::disk('local')->put($path, 'fake-jpeg');
    }

    return [$attendance, $employee, $path];
}

function gps6e1LivewireSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

function gps6e2HoldCleanupLock(): Lock
{
    $lock = Cache::lock(AttendanceSelfieCleanupCoordinator::LOCK_KEY, 3600);

    expect($lock->get())->toBeTrue();

    return $lock;
}

/**
 * @return array{deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int,scanned:int,candidates:int}
 */
function gps6e2Summary(array $overrides = []): array
{
    return array_replace([
        'scanned' => 1,
        'candidates' => 1,
        'deleted' => 1,
        'reconciled' => 0,
        'would_delete' => 1,
        'would_reconcile' => 0,
        'skipped' => 0,
        'failed' => 0,
    ], $overrides);
}

it('lets authorized roles open the selfie maintenance page', function (string $role) {
    $this->actingAs(gps6e1User($role))
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertOk()
        ->assertSee('Pembersihan Foto Absensi')
        ->assertSee('Cek Foto Kedaluwarsa')
        ->assertSee('720 jam')
        ->assertSee('Manual dengan konfirmasi')
        ->assertSee('Hapus Foto Kedaluwarsa');
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('shows the menu for super admins and admin kepegawaian only', function () {
    $this->actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Pembersihan Foto Absensi')
        ->assertSee(route('attendance-selfie-maintenance.index'), false);

    $this->actingAs(gps6e1User(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->get(route('employees.index'))
        ->assertOk()
        ->assertSee('Pembersihan Foto Absensi')
        ->assertSee(route('attendance-selfie-maintenance.index'), false);

    $this->actingAs(gps6e1User(User::ROLE_ADMIN))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('Pembersihan Foto Absensi')
        ->assertDontSee(route('attendance-selfie-maintenance.index'), false);

    $this->actingAs(gps6e1User(User::ROLE_TU_UNIT))
        ->get(route('tu.pending'))
        ->assertOk()
        ->assertDontSee('Pembersihan Foto Absensi')
        ->assertDontSee(route('attendance-selfie-maintenance.index'), false);
});

it('rejects inactive authorized roles', function (string $role) {
    $inactive = gps6e1User($role, false);

    $this->actingAs($inactive)
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertRedirect(route('login'));

    Livewire::actingAs($inactive)
        ->test(AttendanceSelfieMaintenance::class)
        ->assertForbidden();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('blocks TU Unit from the page and the livewire action', function () {
    $this->actingAs(gps6e1User(User::ROLE_TU_UNIT))
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertRedirect(route('tu.pending'));

    Livewire::actingAs(gps6e1User(User::ROLE_TU_UNIT))
        ->test(AttendanceSelfieMaintenance::class)
        ->assertForbidden();
});

it('blocks employees from the page and the livewire action', function () {
    $employeeUser = gps6e1User(User::ROLE_EMPLOYEE);
    Employee::factory()->create([
        'user_id' => $employeeUser->id,
        'is_active' => true,
        'joined_at' => '2020-01-01',
        'ended_at' => null,
    ]);

    $this->actingAs($employeeUser)
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertRedirect(route('employee.home'));

    Livewire::actingAs($employeeUser)
        ->test(AttendanceSelfieMaintenance::class)
        ->assertForbidden();
});

it('redirects guests to the login page', function () {
    $this->get(route('attendance-selfie-maintenance.index'))
        ->assertRedirect(route('login'));
});

it('runs a dry-run preview for authorized roles', function (string $role) {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(720));

    $component = Livewire::actingAs(gps6e1User($role))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('errorMessage', '')
        ->assertSet('preview.scanned', 1)
        ->assertSet('preview.candidates', 1)
        ->assertSet('preview.would_delete', 1)
        ->assertSet('preview.would_reconcile', 0)
        ->assertSet('preview.skipped', 0)
        ->assertSet('preview.failed', 0)
        ->assertSee('Terakhir dicek:')
        ->assertSee('Jumlah dapat berubah ketika pemeriksaan berikutnya dijalankan.');

    expect($component->get('lastCheckedAt'))->toBe('09/12/2026 12.00 WIB');
    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('allows admin kepegawaian through the real livewire update endpoint', function () {
    $adminKepegawaian = gps6e1User(User::ROLE_ADMIN_KEPEGAWAIAN);
    $page = $this->actingAs($adminKepegawaian)
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertOk();
    $snapshot = gps6e1LivewireSnapshot($page->getContent());

    $response = $this->actingAs($adminKepegawaian)
        ->withHeader('X-Livewire', 'true')
        ->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => 'checkExpiredSelfies', 'params' => []]],
            ]],
        ])->assertOk();

    expect($response->json('components.0.effects.html'))
        ->toContain('Tidak ada foto kedaluwarsa.');
});

it('keeps livewire public action names distinct from public property names', function () {
    $reflection = new ReflectionClass(AttendanceSelfieMaintenance::class);
    $publicProperties = collect($reflection->getProperties(ReflectionProperty::IS_PUBLIC))
        ->filter(fn (ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === AttendanceSelfieMaintenance::class)
        ->map(fn (ReflectionProperty $property): string => $property->getName())
        ->values()
        ->all();
    $publicActions = collect($reflection->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === AttendanceSelfieMaintenance::class)
        ->map(fn (ReflectionMethod $method): string => $method->getName())
        ->values()
        ->all();
    $view = file_get_contents(resource_path('views/livewire/attendance-selfie-maintenance.blade.php'));

    expect($publicProperties)
        ->toContain('preview')
        ->and($publicActions)
        ->toContain('checkExpiredSelfies')
        ->not->toContain('preview')
        ->and(array_intersect($publicProperties, $publicActions))->toBe([])
        ->and($view)->toContain('wire:click="checkExpiredSelfies"')
        ->not->toContain('wire:click="preview"', 'wire:target="preview"')
        ->and(substr_count($view, 'wire:target="checkExpiredSelfies"'))->toBe(5);
});

it('summarizes eligible, missing, and skipped selfies', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(720), true);
    gps6e1Attendance(CarbonImmutable::now()->subHours(800), false);
    gps6e1Attendance(CarbonImmutable::now()->subHours(719), true);
    gps6e1Attendance(null, true, 'Tanggal Kosong', ['check_in_selfie_captured_at' => null]);
    gps6e1Attendance(CarbonImmutable::now()->addHour(), true, 'Tanggal Masa Depan');

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.scanned', 4)
        ->assertSet('preview.candidates', 2)
        ->assertSet('preview.would_delete', 1)
        ->assertSet('preview.would_reconcile', 1)
        ->assertSet('preview.skipped', 2)
        ->assertSet('preview.failed', 0)
        ->assertSet('preview.deleted', 0)
        ->assertSet('preview.reconciled', 0);
});

it('does not delete files or change marker and timestamps during preview', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(720));
    $updatedAt = $attendance->updated_at;

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies');

    Storage::disk('local')->assertExists($path);

    $fresh = $attendance->fresh();

    expect($fresh->check_in_selfie_deleted_at)->toBeNull()
        ->and($fresh->check_out_selfie_deleted_at)->toBeNull()
        ->and($fresh->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('does not consider a selfie younger than 720 hours as eligible', function () {
    [, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(719));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.scanned', 0)
        ->assertSet('preview.candidates', 0)
        ->assertSet('preview.would_delete', 0)
        ->assertSet('preview.would_reconcile', 0);

    Storage::disk('local')->assertExists($path);
});

it('considers a selfie at exactly 720 hours as eligible', function () {
    [, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(720));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 1)
        ->assertSet('preview.would_delete', 1);

    Storage::disk('local')->assertExists($path);
});

it('reports missing eligible files as reconciliation candidates', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(900), false);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 1)
        ->assertSet('preview.would_delete', 0)
        ->assertSet('preview.would_reconcile', 1);
});

it('shows a safe error message without leaking exception details', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(720));

    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')
        ->once()
        ->andThrow(new RuntimeException('Gagal membaca /var/www/private/attendance/selfies/rahasia.jpg'));
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview', [])
        ->assertSet('lastCheckedAt', '')
        ->assertSee('Pemeriksaan foto kedaluwarsa gagal dijalankan. Silakan coba lagi.')
        ->assertDontSee('/var/www/private')
        ->assertDontSee('rahasia.jpg');
});

it('does not expose employee identity, attendance ids, or storage paths', function () {
    [, $employee, $path] = gps6e1Attendance(
        CarbonImmutable::now()->subHours(720),
        true,
        'RAHASIA-PEGAWAI-XYZ',
    );
    $employee->update(['employee_number' => 'NIP-RAHASIA-6E1']);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSee('Kandidat Kedaluwarsa')
        ->assertDontSee('RAHASIA-PEGAWAI-XYZ')
        ->assertDontSee('NIP-RAHASIA-6E1')
        ->assertDontSee($path)
        ->assertDontSee('check-in-');
});

it('reauthorizes on the preview action when the role changes after mount', function () {
    $superAdmin = gps6e1User(User::ROLE_SUPER_ADMIN);

    $component = Livewire::actingAs($superAdmin)->test(AttendanceSelfieMaintenance::class);

    $superAdmin->update(['role' => User::ROLE_ADMIN]);

    $component->call('checkExpiredSelfies')->assertForbidden();
});

it('locks the preview summary against client-side tampering', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(720));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies');

    expect(fn () => $component->set('preview', ['would_delete' => 999]))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($component->get('preview')['would_delete'])->toBe(1);
});

it('keeps the existing attendance navigation and routes reachable for super admins', function () {
    $superAdmin = gps6e1User(User::ROLE_SUPER_ADMIN);

    $this->actingAs($superAdmin)->get(route('daily-attendance-monitoring.index'))->assertOk();
    $this->actingAs($superAdmin)->get(route('attendance-recap.index'))->assertOk();
    $this->actingAs($superAdmin)
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertOk()
        ->assertSee(route('daily-attendance-monitoring.index'), false)
        ->assertSee(route('attendance-recap.index'), false);
});

it('renders responsive markup for the maintenance page', function () {
    $this->actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->get(route('attendance-selfie-maintenance.index'))
        ->assertOk()
        ->assertSee('sm:grid-cols-2', false)
        ->assertSee('md:flex-row', false);

    gps6e1Attendance(CarbonImmutable::now()->subHours(720));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSee('lg:grid-cols-3', false);
});

it('clearly distinguishes the unchecked state from a completed preview', function () {
    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->assertSee('Belum ada pemeriksaan foto.')
        ->assertSee('Klik Cek Foto Kedaluwarsa untuk mengetahui jumlah foto yang sudah mencapai 720 jam.')
        ->assertSee('Tombol hapus belum aktif karena foto belum diperiksa.')
        ->assertDontSee('Tidak ada foto kedaluwarsa.');

    expect($component->html())->toMatch('/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/');
});

it('shows a completed empty preview with zero candidates', function () {
    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 0)
        ->assertSet('preview.would_delete', 0)
        ->assertSet('preview.would_reconcile', 0)
        ->assertSee('Tidak ada foto kedaluwarsa.')
        ->assertSee('Saat ini belum ada foto selfie yang memenuhi syarat penghapusan 720 jam.')
        ->assertSee('Kandidat Kedaluwarsa')
        ->assertSee('Tombol hapus tidak aktif karena tidak ada kandidat yang perlu dihapus atau direkonsiliasi.')
        ->assertDontSee('Belum ada pemeriksaan foto.');

    expect($component->html())->toMatch('/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/');
});

it('shows candidate details and enables cleanup for a valid preview', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721), true);
    gps6e1Attendance(CarbonImmutable::now()->subHours(721), false);

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 2)
        ->assertSet('preview.would_delete', 1)
        ->assertSet('preview.would_reconcile', 1)
        ->assertSet('preview.skipped', 0)
        ->assertSet('preview.failed', 0)
        ->assertSee('Ditemukan foto kedaluwarsa.')
        ->assertSee('Kandidat Kedaluwarsa')
        ->assertSee('Akan Dihapus')
        ->assertSee('File Hilang / Rekonsiliasi')
        ->assertSee('Dilewati')
        ->assertSee('Gagal')
        ->assertSee('Tombol hapus aktif. Konfirmasi tetap diperlukan');

    expect($component->html())->not->toMatch('/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/');
});

it('treats a missing eligible file as a cleanup candidate', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721), false);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 1)
        ->assertSet('preview.would_delete', 0)
        ->assertSet('preview.would_reconcile', 1)
        ->assertSee('Ditemukan foto kedaluwarsa.');
});

it('deletes eligible selfies after preview and server-side confirmation', function (string $role) {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User($role))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.would_delete', 1)
        ->assertSet('confirmationOpen', false)
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', true)
        ->assertSee('Konfirmasi Hapus Foto Kedaluwarsa')
        ->assertSee('Ya, Hapus Foto Kedaluwarsa')
        ->call('executeCleanup')
        ->assertSet('confirmationOpen', false)
        ->assertSet('errorMessage', '')
        ->assertSet('preview', [])
        ->assertSet('lastCheckedAt', '')
        ->assertSet('lastResult.deleted', 1)
        ->assertSet('lastResult.reconciled', 0)
        ->assertSet('lastResult.failed', 0)
        ->assertSee('Berhasil Dihapus')
        ->assertSee('Pembersihan foto kedaluwarsa selesai.')
        ->assertSee('Waktu Eksekusi');

    $result = $component->get('lastResult');

    expect($result['duration_seconds'])->toBeFloat()->toBeGreaterThanOrEqual(0.0);

    Storage::disk('local')->assertMissing($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->not->toBeNull();
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN],
]);

it('refuses to open the confirmation without a preview', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', false)
        ->assertSee('Jalankan pratinjau foto kedaluwarsa sebelum menghapus.');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('requires server-side confirmation before running cleanup', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('executeCleanup')
        ->assertSet('confirmationOpen', false)
        ->assertSet('lastResult', [])
        ->assertSet('preview.would_delete', 1)
        ->assertSee('Konfirmasi penghapusan diperlukan sebelum menjalankan pembersihan.');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('rejects cleanup when the preview is stale', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', true);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));

    $component->call('executeCleanup')
        ->assertSet('confirmationOpen', false)
        ->assertSet('preview', [])
        ->assertSee('Pratinjau sudah kedaluwarsa. Silakan cek foto kembali.');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('rejects opening the confirmation for a stale preview', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies');

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));

    $component->call('openConfirmation')
        ->assertSet('confirmationOpen', false)
        ->assertSet('preview', [])
        ->assertSee('Pratinjau sudah kedaluwarsa. Silakan cek foto kembali.');
});

it('shows an expired preview status and disables cleanup before an action is attempted', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies');

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));

    $component->call('$refresh')
        ->assertSee('Pratinjau sudah kedaluwarsa.')
        ->assertSee('Silakan cek foto kembali.')
        ->assertSee('data-testid="attendance-selfie-maintenance-status-stale"', false);

    expect($component->html())->toMatch('/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/');
});

it('does not enable cleanup when the preview fails', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')
        ->once()
        ->andThrow(new RuntimeException('Gagal membaca /var/www/private/attendance/selfies/rahasia.jpg'));
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview', [])
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', false)
        ->assertSee('Jalankan pratinjau foto kedaluwarsa sebelum menghapus.')
        ->assertDontSee('/var/www/private');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('shows a safe failed-preview state with a retry action', function () {
    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')
        ->once()
        ->andThrow(new RuntimeException('Rahasia internal /srv/private/selfie.jpg'));
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview', [])
        ->assertSee('Pemeriksaan foto belum berhasil.')
        ->assertSee('Pemeriksaan foto kedaluwarsa gagal dijalankan. Silakan coba lagi.')
        ->assertSee('Cek Ulang Foto Kedaluwarsa')
        ->assertDontSee('/srv/private')
        ->assertDontSee('selfie.jpg');

    expect($component->html())->toMatch('/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/');
});

it('keeps selfies younger than 720 hours and refuses cleanup without candidates', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(719));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.candidates', 0)
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', false)
        ->assertSee('Tidak ada foto kedaluwarsa.')
        ->assertSee('Tidak ada foto kedaluwarsa yang perlu dihapus atau direkonsiliasi.');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('reports the actual cleanup result including reconciliation', function () {
    [$stored, , $storedPath] = gps6e1Attendance(CarbonImmutable::now()->subHours(900));
    [$missing] = gps6e1Attendance(CarbonImmutable::now()->subHours(900), false);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.would_delete', 1)
        ->assertSet('preview.would_reconcile', 1)
        ->call('openConfirmation')
        ->call('executeCleanup')
        ->assertSet('lastResult.deleted', 1)
        ->assertSet('lastResult.reconciled', 1)
        ->assertSet('lastResult.skipped', 0)
        ->assertSet('lastResult.failed', 0)
        ->assertSee('File Hilang Direkonsiliasi');

    Storage::disk('local')->assertMissing($storedPath);
    expect($stored->fresh()->check_in_selfie_deleted_at)->not->toBeNull()
        ->and($missing->fresh()->check_in_selfie_deleted_at)->not->toBeNull();
});

it('reports a reconciliation-only cleanup without claiming a photo was deleted', function () {
    [$missing] = gps6e1Attendance(CarbonImmutable::now()->subHours(900), false);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->assertSet('preview.would_delete', 0)
        ->assertSet('preview.would_reconcile', 1)
        ->call('openConfirmation')
        ->call('executeCleanup')
        ->assertSet('lastResult.deleted', 0)
        ->assertSet('lastResult.reconciled', 1)
        ->assertSet('lastResult.failed', 0)
        ->assertSee('Tidak ada file foto yang berhasil dihapus. File hilang berhasil direkonsiliasi.')
        ->assertDontSee('Semua foto berhasil dihapus.');

    expect($missing->fresh()->check_in_selfie_deleted_at)->not->toBeNull();
});

it('keeps attendance evidence corrections and recaps unchanged during manual cleanup', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));
    $editor = User::factory()->create();
    $correction = EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => $attendance->attendance_source,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => AdministrativeAttendanceStatus::Sick,
        'reason' => 'Tetap tersimpan.',
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
        'updated_by' => $editor->id,
    ]);
    $dailyDecision = EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Keputusan tetap.',
        'updated_by' => $editor->id,
    ]);
    $attendance->refresh();
    $original = $attendance->getRawOriginal();

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->call('executeCleanup')
        ->assertSet('lastResult.deleted', 1);

    $fresh = $attendance->fresh();

    foreach ([
        'employee_id', 'work_date', 'occurrence_key', 'attendance_source', 'scheduled_start_at', 'scheduled_end_at',
        'late_tolerance_minutes', 'check_in_at', 'check_out_at', 'check_in_latitude', 'check_in_longitude',
        'check_in_accuracy_meters', 'check_in_distance_meters', 'updated_at',
    ] as $field) {
        expect($fresh->getRawOriginal($field))->toBe($original[$field]);
    }

    Storage::disk('local')->assertMissing($path);

    expect($fresh->check_in_selfie_deleted_at)->not->toBeNull()
        ->and($correction->fresh()->reason)->toBe('Tetap tersimpan.')
        ->and($dailyDecision->fresh()->reason)->toBe('Keputusan tetap.')
        ->and(EmployeeAttendance::query()->whereKey($attendance->id)->exists())->toBeTrue();
});

it('is safe against repeated submit and invalidates the preview', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->call('executeCleanup')
        ->assertSet('lastResult.deleted', 1)
        ->assertSet('preview', []);

    $component->call('executeCleanup')
        ->assertSet('lastResult.deleted', 1)
        ->assertSee('Konfirmasi penghapusan diperlukan sebelum menjalankan pembersihan.');

    Storage::disk('local')->assertMissing($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->not->toBeNull();
});

it('refuses cleanup when the shared cleanup lock is held', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));
    $lock = gps6e2HoldCleanupLock();

    try {
        Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
            ->test(AttendanceSelfieMaintenance::class)
            ->call('checkExpiredSelfies')
            ->call('openConfirmation')
            ->assertSet('confirmationOpen', true)
            ->call('executeCleanup')
            ->assertSet('confirmationOpen', false)
            ->assertSet('errorMessage', 'Pembersihan sedang berjalan. Coba lagi setelah selesai.')
            ->assertSet('lastResult', [])
            ->assertSet('preview.would_delete', 1);
    } finally {
        $lock->release();
    }

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('does not double delete when two admins run sequentially', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $first = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation');
    $second = Livewire::actingAs(gps6e1User(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation');

    $first->call('executeCleanup')->assertSet('lastResult.deleted', 1);

    $second->call('executeCleanup')
        ->assertSet('lastResult.deleted', 0)
        ->assertSet('lastResult.reconciled', 0)
        ->assertSet('lastResult.failed', 0);

    Storage::disk('local')->assertMissing($path);
    expect(EmployeeAttendance::query()->whereKey($attendance->id)->count())->toBe(1)
        ->and($attendance->fresh()->check_in_selfie_deleted_at)->not->toBeNull();
});

it('shares the cleanup lock between the livewire page and the artisan command', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));
    $lock = gps6e2HoldCleanupLock();

    try {
        expect(Artisan::call('attendance:cleanup-expired-selfies'))
            ->toBe(CleanupExpiredAttendanceSelfies::FAILURE)
            ->and(Artisan::output())->toContain('Pembersihan sedang berjalan. Coba lagi setelah selesai.');

        Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
            ->test(AttendanceSelfieMaintenance::class)
            ->call('checkExpiredSelfies')
            ->call('openConfirmation')
            ->call('executeCleanup')
            ->assertSet('errorMessage', 'Pembersihan sedang berjalan. Coba lagi setelah selesai.')
            ->assertSet('lastResult', []);
    } finally {
        $lock->release();
    }

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('releases the shared lock when cleanup throws', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation');

    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')
        ->once()
        ->andThrow(new RuntimeException('Gagal pada /var/private/foto.jpg'));
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    $component->call('executeCleanup')
        ->assertSet('confirmationOpen', false)
        ->assertSet('preview', [])
        ->assertSee('Penghapusan foto kedaluwarsa gagal dijalankan. Silakan cek foto kembali.')
        ->assertDontSee('/var/private');

    $probe = Cache::lock(AttendanceSelfieCleanupCoordinator::LOCK_KEY, 60);

    expect($probe->get())->toBeTrue();
    $probe->release();

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('does not expose storage paths or employee identity after cleanup', function () {
    [, $employee, $path] = gps6e1Attendance(
        CarbonImmutable::now()->subHours(721),
        true,
        'RAHASIA-PEGAWAI-XYZ',
    );
    $employee->update(['employee_number' => 'NIP-RAHASIA-6E2']);

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->call('executeCleanup')
        ->assertSee('Hasil Pembersihan')
        ->assertDontSee('RAHASIA-PEGAWAI-XYZ')
        ->assertDontSee('NIP-RAHASIA-6E2')
        ->assertDontSee($path)
        ->assertDontSee('attendance/selfies');
});

it('never shells out or calls artisan from the maintenance page', function () {
    $sources = [
        app_path('Livewire/AttendanceSelfieMaintenance.php'),
        app_path('Services/AttendanceSelfieCleanupCoordinator.php'),
        resource_path('views/livewire/attendance-selfie-maintenance.blade.php'),
    ];

    foreach ($sources as $file) {
        $source = file_get_contents($file);

        expect($source)->not->toContain('shell_exec(', 'exec(', 'proc_open(', 'popen(', 'passthru(', 'Artisan::call(');
    }
});

it('renders destructive, responsive, and loading states for the cleanup action', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class);

    $disabledPattern = '/<button[^>]*wire:click="openConfirmation"[^>]*\sdisabled(?=[\s>])/';

    expect($component->html())
        ->toContain('data-testid="attendance-selfie-maintenance-delete-button"')
        ->toMatch($disabledPattern);

    $component->call('checkExpiredSelfies');

    $afterPreview = $component->html();

    expect($afterPreview)
        ->not->toMatch($disabledPattern)
        ->toContain('bg-error')
        ->toContain('wire:loading.attr="disabled"');

    $component->call('openConfirmation');

    $component
        ->assertSee('role="dialog"', false)
        ->assertSee('aria-modal="true"', false)
        ->assertSee('sm:flex-row', false)
        ->assertSee('Ya, Hapus Foto Kedaluwarsa')
        ->assertSee('wire:target="executeCleanup"', false)
        ->assertSee('Batal');
});

it('cancels the confirmation without deleting anything', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', true)
        ->call('cancelConfirmation')
        ->assertSet('confirmationOpen', false)
        ->call('executeCleanup')
        ->assertSet('lastResult', [])
        ->assertSet('preview.would_delete', 1)
        ->assertSee('Konfirmasi penghapusan diperlukan sebelum menjalankan pembersihan.');

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('reauthorizes before opening confirmation', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));
    $admin = gps6e1User(User::ROLE_SUPER_ADMIN);

    $component = Livewire::actingAs($admin)
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies');

    $admin->update(['role' => User::ROLE_ADMIN]);

    $component->call('openConfirmation')->assertForbidden();

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('reauthorizes before cleanup', function () {
    [$attendance, , $path] = gps6e1Attendance(CarbonImmutable::now()->subHours(721));
    $admin = gps6e1User(User::ROLE_SUPER_ADMIN);

    $component = Livewire::actingAs($admin)
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation')
        ->assertSet('confirmationOpen', true);

    $admin->update(['role' => User::ROLE_ADMIN]);

    $component->call('executeCleanup')->assertForbidden();

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
});

it('warns when part of the cleanup fails', function () {
    gps6e1Attendance(CarbonImmutable::now()->subHours(721));

    $component = Livewire::actingAs(gps6e1User(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceSelfieMaintenance::class)
        ->call('checkExpiredSelfies')
        ->call('openConfirmation');

    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')
        ->once()
        ->andReturn(gps6e2Summary(['deleted' => 0, 'failed' => 1]));
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    $component->call('executeCleanup')
        ->assertSet('lastResult.deleted', 0)
        ->assertSet('lastResult.failed', 1)
        ->assertSee('Sebagian foto gagal diproses')
        ->assertSee('data-testid="attendance-selfie-maintenance-result-warning"', false)
        ->assertDontSee('Semua berhasil');
});

it('keeps the daily scheduled cleanup registered with overlap protection', function () {
    expect(Artisan::all())->toHaveKey('attendance:cleanup-expired-selfies');

    $event = collect(Schedule::events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'attendance:cleanup-expired-selfies'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 2 * * *')
        ->and($event->timezone)->toBe('Asia/Jakarta')
        ->and($event->withoutOverlapping)->toBeTrue();
});
