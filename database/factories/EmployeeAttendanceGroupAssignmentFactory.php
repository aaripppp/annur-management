<?php

namespace Database\Factories;

use App\Models\AttendanceGroup;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeAttendanceGroupAssignment>
 */
class EmployeeAttendanceGroupAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'attendance_group_id' => AttendanceGroup::factory(),
            'effective_from' => now()->toDateString(),
            'effective_until' => null,
            'created_by' => null,
            'reason' => 'Penetapan awal kelompok absensi.',
        ];
    }
}
