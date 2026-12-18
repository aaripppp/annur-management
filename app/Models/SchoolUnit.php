<?php

namespace App\Models;

use Database\Factories\SchoolUnitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SchoolUnit extends Model
{
    /** @use HasFactory<SchoolUnitFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected function code(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Str::upper(trim($value)),
        );
    }

    public function displayLabel(): string
    {
        return filled($this->name) ? $this->name : $this->code;
    }

    /** @param Builder<SchoolUnit> $query */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderByRaw('sort_order IS NULL')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** @return HasMany<EmployeeUnit, $this> */
    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeUnit::class);
    }

    /** @return BelongsToMany<AttendanceLocation, $this> */
    public function attendanceLocations(): BelongsToMany
    {
        return $this->belongsToMany(AttendanceLocation::class, 'attendance_location_school_unit');
    }

    /** @return HasMany<EmployeeAttendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class);
    }

    /** @return HasMany<WorkShift, $this> */
    public function workShifts(): HasMany
    {
        return $this->hasMany(WorkShift::class);
    }

    /** @return HasMany<EmployeeWorkSchedule, $this> */
    public function employeeWorkSchedules(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class);
    }

    /** @return HasMany<ScheduleException, $this> */
    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    /** @return HasMany<ScheduleTemplate, $this> */
    public function scheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class);
    }

    /** @return HasMany<ScheduleTemplateDay, $this> */
    public function scheduleTemplateDays(): HasMany
    {
        return $this->hasMany(ScheduleTemplateDay::class);
    }

    /** @return HasMany<Payroll, $this> */
    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class, 'primary_unit_id');
    }
}
