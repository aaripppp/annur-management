<?php

use App\Livewire\EmployeeHome;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-02 08:00:00');
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
});

afterEach(function () {
    Date::setTestNow();
});

function gps2c1EmployeeUser(array $userAttributes = [], array $employeeAttributes = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ], $userAttributes));

    Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return $user;
}

function gps2c1SignedUploadUrl(): string
{
    return URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5));
}

it('allows an active employee to use the real signed Livewire upload endpoint', function () {
    $employeeUser = gps2c1EmployeeUser();

    $response = $this->actingAs($employeeUser)->post(gps2c1SignedUploadUrl(), [
        'files' => [UploadedFile::fake()->image('selfie.jpg', 640, 640)],
    ]);

    $response
        ->assertOk()
        ->assertJsonStructure(['paths']);

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toHaveCount(1)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects an employee upload without a valid signature before storing the file', function () {
    $employeeUser = gps2c1EmployeeUser();

    $this->actingAs($employeeUser)
        ->post(route('livewire.upload-file'), [
            'files' => [UploadedFile::fake()->image('selfie.jpg', 640, 640)],
        ])
        ->assertUnauthorized();

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('allows a guest PPDB proof through the real signed Livewire upload endpoint', function () {
    $this->post(gps2c1SignedUploadUrl(), [
        'files' => [UploadedFile::fake()->create('bukti-transfer.pdf', 100, 'application/pdf')],
    ])->assertOk()->assertJsonStructure(['paths']);

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toHaveCount(1)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects a guest upload without a signature before storing the file', function () {
    $this->post(route('livewire.upload-file'), [
        'files' => [UploadedFile::fake()->create('bukti-transfer.pdf', 100, 'application/pdf')],
    ])->assertUnauthorized();

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects invalid and expired guest upload signatures', function (string $url) {
    $this->post($url, [
        'files' => [UploadedFile::fake()->create('bukti-transfer.pdf', 100, 'application/pdf')],
    ])->assertUnauthorized();

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
})->with([
    'invalid signature' => fn (): string => gps2c1SignedUploadUrl().'&tampered=1',
    'expired signature' => fn (): string => URL::temporarySignedRoute('livewire.upload-file', now()->subMinute()),
]);

it('keeps temporary upload file validation active for guests', function () {
    $this->post(gps2c1SignedUploadUrl(), [
        'files' => [UploadedFile::fake()->create('too-large.pdf', 12289, 'application/pdf')],
    ], ['Accept' => 'application/json'])->assertUnprocessable();

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not let a guest mount or run employee attendance actions', function () {
    Livewire::test(EmployeeHome::class)->assertForbidden();

    expect(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects an inactive employee account from the signed upload endpoint', function () {
    $employeeUser = gps2c1EmployeeUser(['is_active' => false]);

    $this->actingAs($employeeUser)
        ->post(gps2c1SignedUploadUrl(), [
            'files' => [UploadedFile::fake()->image('selfie.jpg', 640, 640)],
        ])
        ->assertRedirect(route('employee.login'));

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects an inactive linked employee from the signed upload endpoint', function () {
    $employeeUser = gps2c1EmployeeUser(employeeAttributes: ['is_active' => false]);

    $this->actingAs($employeeUser)
        ->post(gps2c1SignedUploadUrl(), [
            'files' => [UploadedFile::fake()->image('selfie.jpg', 640, 640)],
        ])
        ->assertRedirect(route('employee.login'));

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('rejects an employee account without a linked employee from the signed upload endpoint', function () {
    $employeeUser = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);

    $this->actingAs($employeeUser)
        ->post(gps2c1SignedUploadUrl(), [
            'files' => [UploadedFile::fake()->image('selfie.jpg', 640, 640)],
        ])
        ->assertRedirect(route('employee.login'));

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('keeps the employee PWA unavailable to a non employee role', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('employee.home'))
        ->assertForbidden();

    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('keeps administrative routes unavailable after allowing the narrow upload endpoint', function () {
    $employeeUser = gps2c1EmployeeUser();

    $this->actingAs($employeeUser)
        ->get(route('dashboard'))
        ->assertRedirect(route('employee.home'));

    $this->actingAs($employeeUser)
        ->post('/livewire/update', [], ['X-Livewire' => 'true'])
        ->assertForbidden();
});

it('keeps upload failure separate from unknown attendance submission status in JavaScript', function () {
    $script = file_get_contents(resource_path('js/app.js'));
    $uploadCallPosition = strpos($script, 'await this.uploadSelfie(selfie);');
    $submitStartedPosition = strpos($script, 'submitStarted = true;');
    $submitCallPosition = strpos($script, 'await this.$wire.submitAttendance(');

    expect($script)
        ->toContain('Upload selfie gagal. Periksa koneksi dan ukuran foto, lalu coba kembali.')
        ->toContain("this.message = submitStarted\n                ? 'Koneksi terputus atau status permintaan belum diketahui.")
        ->and($uploadCallPosition)->toBeInt()
        ->and($submitStartedPosition)->toBeInt()
        ->and($submitCallPosition)->toBeInt()
        ->and($uploadCallPosition)->toBeLessThan($submitStartedPosition)
        ->and($submitStartedPosition)->toBeLessThan($submitCallPosition);
});

it('aligns application upload validation below the effective two megabyte PHP request limits', function () {
    expect(config('livewire.temporary_file_upload.rules'))
        ->toContain('max:12288')
        ->and(config('attendance.selfie.max_size_bytes'))->toBe(1536 * 1024)
        ->and(file_get_contents(app_path('Livewire/EmployeeHome.php')))
        ->toContain("'selfie' => ['required', 'file', 'max:1536']");
});
