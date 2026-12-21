<?php

namespace App\Services;

use App\Models\AttendanceLocation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AttendanceGpsValidationService
{
    /**
     * @param  iterable<int, AttendanceLocation>  $allowedLocations
     * @return array{location: AttendanceLocation, distance_meters: float, accuracy_meters: float}
     */
    public function validate(
        float $employeeLatitude,
        float $employeeLongitude,
        float $accuracyMeters,
        iterable $allowedLocations,
    ): array {
        $this->validateCoordinatesAndAccuracy($employeeLatitude, $employeeLongitude, $accuracyMeters);

        /** @var Collection<int, AttendanceLocation> $eligibleLocations */
        $eligibleLocations = collect($allowedLocations)
            ->filter(fn (AttendanceLocation $location): bool => $location->is_active)
            ->each(fn (AttendanceLocation $location): AttendanceLocation => $location->loadMissing('schoolUnits:id'))
            ->filter(fn (AttendanceLocation $location): bool => $location->schoolUnits->isNotEmpty())
            ->values();

        if ($eligibleLocations->isEmpty()) {
            throw ValidationException::withMessages([
                'location' => 'Tidak ada lokasi absensi aktif yang terhubung dengan unit sekolah.',
            ]);
        }

        $insideLocations = $eligibleLocations
            ->map(function (AttendanceLocation $location) use ($employeeLatitude, $employeeLongitude): array {
                $distanceMeters = $this->distanceMeters(
                    $employeeLatitude,
                    $employeeLongitude,
                    (float) $location->latitude,
                    (float) $location->longitude,
                );

                return [
                    'location' => $location,
                    'distance_meters' => $distanceMeters,
                ];
            })
            ->filter(fn (array $candidate): bool => $candidate['distance_meters'] <= $candidate['location']->radius_meters + 0.001)
            ->sortBy('distance_meters')
            ->values();

        if ($insideLocations->isEmpty()) {
            throw ValidationException::withMessages([
                'location' => 'Posisi berada di luar radius seluruh lokasi absensi yang diizinkan.',
            ]);
        }

        $nearest = $insideLocations->first();

        return [
            'location' => $nearest['location'],
            'distance_meters' => $nearest['distance_meters'],
            'accuracy_meters' => $accuracyMeters,
        ];
    }

    public function distanceMeters(
        float $fromLatitude,
        float $fromLongitude,
        float $toLatitude,
        float $toLongitude,
    ): float {
        $earthRadiusMeters = 6_371_000.0;
        $latitudeDelta = deg2rad($toLatitude - $fromLatitude);
        $longitudeDelta = deg2rad($toLongitude - $fromLongitude);
        $fromLatitudeRadians = deg2rad($fromLatitude);
        $toLatitudeRadians = deg2rad($toLatitude);

        $haversine = sin($latitudeDelta / 2) ** 2
            + cos($fromLatitudeRadians) * cos($toLatitudeRadians) * sin($longitudeDelta / 2) ** 2;
        $centralAngle = 2 * atan2(sqrt($haversine), sqrt(max(0.0, 1 - $haversine)));

        return $earthRadiusMeters * $centralAngle;
    }

    private function validateCoordinatesAndAccuracy(
        float $employeeLatitude,
        float $employeeLongitude,
        float $accuracyMeters,
    ): void {
        if (! is_finite($employeeLatitude) || ! is_finite($employeeLongitude) || ! is_finite($accuracyMeters)) {
            throw ValidationException::withMessages([
                'coordinates' => 'Koordinat dan akurasi GPS harus berupa angka yang valid.',
            ]);
        }

        Validator::make([
            'latitude' => $employeeLatitude,
            'longitude' => $employeeLongitude,
            'accuracy' => $accuracyMeters,
        ], [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'gt:0', 'max:100'],
        ], [
            'latitude.between' => 'Latitude GPS harus berada antara -90 dan 90.',
            'longitude.between' => 'Longitude GPS harus berada antara -180 dan 180.',
            'accuracy.gt' => 'Akurasi GPS harus lebih besar dari 0 meter.',
            'accuracy.max' => 'Akurasi GPS maksimal 100 meter.',
        ])->validate();
    }
}
