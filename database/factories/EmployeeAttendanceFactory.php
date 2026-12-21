<?php

namespace Database\Factories;

use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeAttendance>
 */
class EmployeeAttendanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $workDate = fake()->dateTimeBetween('-1 month', '+1 month')->format('Y-m-d');
        $scheduledStart = CarbonImmutable::parse($workDate.' 07:00:00');

        return [
            'employee_id' => Employee::factory(),
            'work_date' => $workDate,
            'occurrence_key' => EmployeeAttendance::regularOccurrenceKey($workDate),
            'attendance_source' => AttendanceSource::RegularSchedule,
            'work_shift_id' => null,
            'school_unit_id' => null,
            'scheduled_start_at' => $scheduledStart,
            'scheduled_end_at' => $scheduledStart->addHours(9),
            'late_tolerance_minutes' => 0,
            'check_in_at' => null,
            'check_in_location_id' => null,
            'check_in_latitude' => null,
            'check_in_longitude' => null,
            'check_in_accuracy_meters' => null,
            'check_in_distance_meters' => null,
            'check_out_at' => null,
            'check_out_location_id' => null,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
            'check_out_accuracy_meters' => null,
            'check_out_distance_meters' => null,
            'check_in_selfie_disk' => null,
            'check_in_selfie_path' => null,
            'check_in_selfie_mime_type' => null,
            'check_in_selfie_size_bytes' => null,
            'check_in_selfie_captured_at' => null,
            'check_in_selfie_deleted_at' => null,
            'check_out_selfie_disk' => null,
            'check_out_selfie_path' => null,
            'check_out_selfie_mime_type' => null,
            'check_out_selfie_size_bytes' => null,
            'check_out_selfie_captured_at' => null,
            'check_out_selfie_deleted_at' => null,
        ];
    }

    public function selectedShift(WorkShift $workShift, string $workDate = '2026-12-01'): static
    {
        $scheduledStart = CarbonImmutable::parse($workDate.' '.$workShift->start_time);
        $scheduledEnd = CarbonImmutable::parse($workDate.' '.$workShift->end_time);

        if ($workShift->ends_next_day) {
            $scheduledEnd = $scheduledEnd->addDay();
        }

        return $this->state(fn (): array => [
            'work_date' => $workDate,
            'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $workShift),
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $workShift->id,
            'school_unit_id' => $workShift->school_unit_id,
            'scheduled_start_at' => $scheduledStart,
            'scheduled_end_at' => $scheduledEnd,
            'late_tolerance_minutes' => 15,
        ]);
    }
}
