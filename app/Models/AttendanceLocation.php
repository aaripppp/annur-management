<?php

namespace App\Models;

use Database\Factories\AttendanceLocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceLocation extends Model
{
    /** @use HasFactory<AttendanceLocationFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'latitude',
        'longitude',
        'radius_meters',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'radius_meters' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<SchoolUnit, $this> */
    public function schoolUnits(): BelongsToMany
    {
        return $this->belongsToMany(SchoolUnit::class, 'attendance_location_school_unit');
    }

    /** @return HasMany<EmployeeAttendance, $this> */
    public function checkInAttendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class, 'check_in_location_id');
    }

    /** @return HasMany<EmployeeAttendance, $this> */
    public function checkOutAttendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class, 'check_out_location_id');
    }
}
