<?php

use App\Models\AttendanceLocation;
use App\Models\SchoolUnit;
use App\Services\AttendanceGpsValidationService;
use Illuminate\Validation\ValidationException;

function gpsLocation(array $attributes = [], bool $attachUnit = true): AttendanceLocation
{
    $location = AttendanceLocation::factory()->create(array_merge([
        'latitude' => 0,
        'longitude' => 0,
        'radius_meters' => 100,
        'is_active' => true,
    ], $attributes));

    if ($attachUnit) {
        $location->schoolUnits()->attach(SchoolUnit::factory()->create());
    }

    return $location;
}

function latitudeAtDistance(float $distanceMeters): float
{
    return rad2deg($distanceMeters / 6_371_000.0);
}

it('rejects an inactive location and a location without a school unit', function (string $case) {
    $location = match ($case) {
        'inactive' => gpsLocation(['is_active' => false]),
        'without unit' => gpsLocation(attachUnit: false),
    };

    expect(fn () => app(AttendanceGpsValidationService::class)->validate(0, 0, 10, [$location]))
        ->toThrow(ValidationException::class);
})->with(['inactive', 'without unit']);

it('rejects invalid employee coordinates', function (float $latitude, float $longitude) {
    $location = gpsLocation();

    expect(fn () => app(AttendanceGpsValidationService::class)->validate($latitude, $longitude, 10, [$location]))
        ->toThrow(ValidationException::class);
})->with([
    'latitude low' => [-90.000001, 0],
    'latitude high' => [90.000001, 0],
    'longitude low' => [0, -180.000001],
    'longitude high' => [0, 180.000001],
]);

it('rejects GPS accuracy above 100 meters and non positive accuracy', function (float $accuracy) {
    $location = gpsLocation();

    expect(fn () => app(AttendanceGpsValidationService::class)->validate(0, 0, $accuracy, [$location]))
        ->toThrow(ValidationException::class);
})->with([100.001, 0.0, -1.0]);

it('accepts accuracy exactly 100 meters for distance evaluation', function () {
    $location = gpsLocation();
    $result = app(AttendanceGpsValidationService::class)->validate(0, 0, 100, [$location]);

    expect($result['location']->is($location))->toBeTrue()
        ->and($result['accuracy_meters'])->toBe(100.0)
        ->and($result['distance_meters'])->toBe(0.0);
});

it('accepts a point inside the radius and rejects a point outside it', function () {
    $location = gpsLocation(['radius_meters' => 100]);
    $service = app(AttendanceGpsValidationService::class);

    $inside = $service->validate(latitudeAtDistance(99), 0, 10, [$location]);

    expect($inside['location']->is($location))->toBeTrue()
        ->and($inside['distance_meters'])->toBeGreaterThan(98.999)
        ->and($inside['distance_meters'])->toBeLessThan(99.001);

    expect(fn () => $service->validate(latitudeAtDistance(101), 0, 10, [$location]))
        ->toThrow(ValidationException::class);
});

it('accepts a point exactly at the 100 meter radius boundary', function () {
    $location = gpsLocation(['radius_meters' => 100]);
    $result = app(AttendanceGpsValidationService::class)->validate(latitudeAtDistance(100), 0, 10, [$location]);

    expect($result['distance_meters'])->toBeGreaterThan(99.999999)
        ->and($result['distance_meters'])->toBeLessThan(100.000001);
});

it('uses only a sub millimeter comparison tolerance at the radius boundary', function () {
    $location = gpsLocation(['radius_meters' => 100]);
    $service = app(AttendanceGpsValidationService::class);

    $withinTolerance = $service->validate(latitudeAtDistance(100.0005), 0, 10, [$location]);

    expect($withinTolerance['location']->is($location))->toBeTrue();

    expect(fn () => $service->validate(latitudeAtDistance(100.002), 0, 10, [$location]))
        ->toThrow(ValidationException::class);
});

it('selects the nearest location based on actual server calculated distance', function () {
    $farther = gpsLocation([
        'name' => 'Farther',
        'latitude' => latitudeAtDistance(70),
        'radius_meters' => 100,
    ]);
    $nearest = gpsLocation([
        'name' => 'Nearest',
        'latitude' => latitudeAtDistance(20),
        'radius_meters' => 100,
    ]);

    $result = app(AttendanceGpsValidationService::class)->validate(0, 0, 10, [$farther, $nearest]);

    expect($result['location']->is($nearest))->toBeTrue()
        ->and($result['distance_meters'])->toBeLessThan(21.0);
});

it('can select a farther location when the nearest coordinate is outside its own radius', function () {
    $smallRadius = gpsLocation([
        'name' => 'Small Radius',
        'latitude' => latitudeAtDistance(20),
        'radius_meters' => 10,
    ]);
    $eligible = gpsLocation([
        'name' => 'Eligible',
        'latitude' => latitudeAtDistance(30),
        'radius_meters' => 50,
    ]);

    $result = app(AttendanceGpsValidationService::class)->validate(0, 0, 10, [$smallRadius, $eligible]);

    expect($result['location']->is($eligible))->toBeTrue();
});
