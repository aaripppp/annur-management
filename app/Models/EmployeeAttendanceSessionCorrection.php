<?php

namespace App\Models;

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAttendanceSessionCorrection extends Model
{
    protected $fillable = [
        'employee_id',
        'work_date',
        'occurrence_key',
        'employee_attendance_id',
        'attendance_source',
        'work_shift_id',
        'target_origin',
        'administrative_status',
        'reason',
        'work_shift_code',
        'work_shift_name',
        'school_unit_id',
        'school_unit_code',
        'school_unit_name',
        'scheduled_start_at',
        'scheduled_end_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'attendance_source' => AttendanceSource::class,
            'target_origin' => AttendanceSessionTargetOrigin::class,
            'administrative_status' => AdministrativeAttendanceStatus::class,
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<EmployeeAttendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(EmployeeAttendance::class, 'employee_attendance_id');
    }

    /** @return BelongsTo<WorkShift, $this> */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
