<?php

namespace Database\Seeders;

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use Illuminate\Database\Seeder;

class AttendanceGroupSeeder extends Seeder
{
    /**
     * Seed the canonical attendance groups without assigning any employee.
     */
    public function run(): void
    {
        $groups = [
            [
                'code' => 'guru',
                'name' => 'Guru',
                'schedule_mode' => AttendanceScheduleMode::Regular,
                'is_attendance_required' => true,
            ],
            [
                'code' => 'tu',
                'name' => 'TU',
                'schedule_mode' => AttendanceScheduleMode::Regular,
                'is_attendance_required' => true,
            ],
            [
                'code' => 'direktorat',
                'name' => 'Direktorat',
                'schedule_mode' => AttendanceScheduleMode::Regular,
                'is_attendance_required' => true,
            ],
            [
                'code' => 'ob',
                'name' => 'OB',
                'schedule_mode' => AttendanceScheduleMode::Regular,
                'is_attendance_required' => true,
            ],
            [
                'code' => 'satpam',
                'name' => 'Satpam',
                'schedule_mode' => AttendanceScheduleMode::Shift,
                'is_attendance_required' => true,
            ],
            [
                'code' => 'non_attendance',
                'name' => 'Tidak Wajib Absensi',
                'schedule_mode' => AttendanceScheduleMode::Regular,
                'is_attendance_required' => false,
            ],
        ];

        foreach ($groups as $group) {
            AttendanceGroup::query()->updateOrCreate(
                ['code' => $group['code']],
                [
                    'name' => $group['name'],
                    'schedule_mode' => $group['schedule_mode'],
                    'is_attendance_required' => $group['is_attendance_required'],
                    'is_active' => true,
                ],
            );
        }
    }
}
