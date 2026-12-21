<?php

use App\Enums\SchoolLevel;
use App\Livewire\AttendanceLocationManagement;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-01 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function attendanceLocationActor(string $role, bool $isActive = true): User
{
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => $isActive,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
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

it('provides attendance location and unit pivot schema with explicit unique relation', function () {
    expect(Schema::hasColumns('attendance_locations', [
        'id',
        'name',
        'latitude',
        'longitude',
        'radius_meters',
        'is_active',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('attendance_location_school_unit', [
            'id',
            'attendance_location_id',
            'school_unit_id',
        ]))->toBeTrue();

    $indexes = collect(Schema::getIndexes('attendance_location_school_unit'));
    $uniqueIndex = $indexes->firstWhere('name', 'attendance_location_school_unit_unique');

    expect($uniqueIndex)->not->toBeNull()
        ->and($uniqueIndex['unique'])->toBeTrue()
        ->and($uniqueIndex['columns'])->toBe(['attendance_location_id', 'school_unit_id']);
});

it('allows only authorized active roles to open attendance location master', function (string $role, string $expected) {
    $user = attendanceLocationActor($role);
    $response = $this->actingAs($user)->get(route('attendance-locations.index'));

    match ($expected) {
        'ok' => $response->assertOk()->assertSee('Master Lokasi Absensi'),
        'forbidden' => $response->assertForbidden(),
        'tu' => $response->assertRedirect(route('tu.pending')),
        'employee' => $response->assertRedirect(route('employee.home')),
    };
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, 'ok'],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, 'ok'],
    'admin' => [User::ROLE_ADMIN, 'forbidden'],
    'TU unit' => [User::ROLE_TU_UNIT, 'tu'],
    'employee' => [User::ROLE_EMPLOYEE, 'employee'],
]);

it('rejects an inactive authorized role before opening attendance location master', function (string $role) {
    $user = attendanceLocationActor($role, false);

    $this->actingAs($user)
        ->get(route('attendance-locations.index'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email']);
})->with([
    User::ROLE_SUPER_ADMIN,
    User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('creates edits and toggles a multi unit location for authorized roles', function (string $role) {
    $actor = attendanceLocationActor($role);
    $firstUnit = SchoolUnit::factory()->create(['code' => 'SD']);
    $secondUnit = SchoolUnit::factory()->create(['code' => 'SMP']);

    $component = Livewire::actingAs($actor)
        ->test(AttendanceLocationManagement::class)
        ->call('openCreate')
        ->assertSet('radiusMeters', '100')
        ->set('name', ' Kampus Utama ')
        ->set('latitude', '-6.2000000')
        ->set('longitude', '106.8166667')
        ->set('schoolUnitIds', [$firstUnit->id, $secondUnit->id])
        ->call('save')
        ->assertHasNoErrors();

    $location = AttendanceLocation::query()->where('name', 'Kampus Utama')->firstOrFail();

    expect($location)
        ->latitude->toBe('-6.2000000')
        ->longitude->toBe('106.8166667')
        ->radius_meters->toBe(100)
        ->is_active->toBeTrue()
        ->and($location->schoolUnits()->pluck('school_units.id')->sort()->values()->all())
        ->toBe([$firstUnit->id, $secondUnit->id]);

    $component
        ->call('edit', $location->id)
        ->set('name', 'Kampus Pusat')
        ->set('radiusMeters', '150')
        ->set('schoolUnitIds', [$secondUnit->id])
        ->call('save')
        ->assertHasNoErrors()
        ->call('requestToggleActive', $location->id)
        ->assertSet('isStatusConfirmationOpen', true)
        ->call('confirmToggleActive')
        ->assertDispatched('annur-toast', message: 'Lokasi absensi berhasil dinonaktifkan.', type: 'success');

    expect($location->refresh())
        ->name->toBe('Kampus Pusat')
        ->radius_meters->toBe(150)
        ->is_active->toBeFalse()
        ->and($location->schoolUnits()->pluck('school_units.id')->all())->toBe([$secondUnit->id]);
})->with([
    'super admin' => User::ROLE_SUPER_ADMIN,
    'admin kepegawaian' => User::ROLE_ADMIN_KEPEGAWAIAN,
]);

it('rejects direct location mutations from unauthorized roles', function (string $role) {
    Livewire::actingAs(attendanceLocationActor($role))
        ->test(AttendanceLocationManagement::class)
        ->assertForbidden();
})->with([
    'admin' => User::ROLE_ADMIN,
    'TU unit' => User::ROLE_TU_UNIT,
    'employee' => User::ROLE_EMPLOYEE,
]);

it('rejects invalid coordinate and radius input', function (string $field, mixed $value) {
    $unit = SchoolUnit::factory()->create();

    Livewire::actingAs(attendanceLocationActor(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceLocationManagement::class)
        ->call('openCreate')
        ->set('name', 'Lokasi Tidak Valid')
        ->set('latitude', '-6.2')
        ->set('longitude', '106.8')
        ->set('radiusMeters', '100')
        ->set('schoolUnitIds', [$unit->id])
        ->set($field, $value)
        ->call('save')
        ->assertHasErrors([$field]);

    expect(AttendanceLocation::query()->exists())->toBeFalse();
})->with([
    'latitude below minimum' => ['latitude', '-90.0000001'],
    'latitude above maximum' => ['latitude', '90.0000001'],
    'longitude below minimum' => ['longitude', '-180.0000001'],
    'longitude above maximum' => ['longitude', '180.0000001'],
    'zero radius' => ['radiusMeters', '0'],
    'negative radius' => ['radiusMeters', '-1'],
    'excessive radius' => ['radiusMeters', '10001'],
]);

it('rejects missing invalid and duplicate school unit ids', function (array $unitIds, string $errorKey) {
    $existingUnit = SchoolUnit::factory()->create();
    $resolvedIds = array_map(fn (int|string $unitId): int|string => $unitId === 'existing' ? $existingUnit->id : $unitId, $unitIds);

    Livewire::actingAs(attendanceLocationActor(User::ROLE_SUPER_ADMIN))
        ->test(AttendanceLocationManagement::class)
        ->call('openCreate')
        ->set('name', 'Lokasi Unit Tidak Valid')
        ->set('latitude', '-6.2')
        ->set('longitude', '106.8')
        ->set('schoolUnitIds', $resolvedIds)
        ->call('save')
        ->assertHasErrors([$errorKey]);

    expect(AttendanceLocation::query()->exists())->toBeFalse();
})->with([
    'missing unit' => [[], 'schoolUnitIds'],
    'unknown unit' => [[999999], 'schoolUnitIds.0'],
    'duplicate unit' => [['existing', 'existing'], 'schoolUnitIds.1'],
]);

it('supports one location for many units and one unit for many locations', function () {
    $firstUnit = SchoolUnit::factory()->create();
    $secondUnit = SchoolUnit::factory()->create();
    $firstLocation = AttendanceLocation::factory()->create();
    $secondLocation = AttendanceLocation::factory()->create();

    $firstLocation->schoolUnits()->attach([$firstUnit->id, $secondUnit->id]);
    $secondLocation->schoolUnits()->attach($firstUnit->id);

    expect($firstLocation->schoolUnits()->count())->toBe(2)
        ->and($firstUnit->attendanceLocations()->count())->toBe(2)
        ->and($secondUnit->attendanceLocations()->count())->toBe(1);
});

it('searches locations and orders newest first with sequential row numbers', function () {
    $actor = attendanceLocationActor(User::ROLE_SUPER_ADMIN);
    $firstNewest = AttendanceLocation::factory()->create([
        'name' => 'Target Lower ID',
        'created_at' => '2026-12-01 07:00:00',
    ]);
    $secondNewest = AttendanceLocation::factory()->create([
        'name' => 'Target Higher ID',
        'created_at' => '2026-12-01 07:00:00',
    ]);
    AttendanceLocation::factory()->count(8)->create(['created_at' => '2026-11-30 07:00:00']);
    $oldest = AttendanceLocation::factory()->create([
        'name' => 'Oldest Location',
        'created_at' => '2026-11-29 07:00:00',
    ]);

    $component = Livewire::actingAs($actor)->test(AttendanceLocationManagement::class);
    $firstPage = $component->viewData('locations');

    expect($firstPage->pluck('id')->take(2)->all())->toBe([$secondNewest->id, $firstNewest->id])
        ->and($firstPage->pluck('id'))->not->toContain($oldest->id)
        ->and($component->html())->toMatch('/data-testid="attendance-location-row-number-'.$secondNewest->id.'"[^>]*>1<\/td>/');

    $component->call('gotoPage', 2);

    expect($component->viewData('locations')->first()->id)->toBe($oldest->id)
        ->and($component->viewData('locations')->firstItem())->toBe(11)
        ->and($component->html())->toMatch('/data-testid="attendance-location-row-number-'.$oldest->id.'"[^>]*>11<\/td>/');

    $component
        ->set('search', 'Target Higher')
        ->assertSet('search', 'Target Higher')
        ->assertSee('Target Higher ID')
        ->assertDontSee('Target Lower ID');
});
