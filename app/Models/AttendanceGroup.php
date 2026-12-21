<?php

namespace App\Models;

use App\Enums\AttendanceScheduleMode;
use Database\Factories\AttendanceGroupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class AttendanceGroup extends Model
{
    /** @use HasFactory<AttendanceGroupFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'schedule_mode',
        'is_attendance_required',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'schedule_mode' => AttendanceScheduleMode::class,
            'is_attendance_required' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected function code(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Str::lower(trim($value)),
        );
    }

    /** @param Builder<AttendanceGroup> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @return HasMany<EmployeeAttendanceGroupAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeAttendanceGroupAssignment::class);
    }

    /** @return HasMany<AttendanceGroupWorkSchedule, $this> */
    public function workSchedules(): HasMany
    {
        return $this->hasMany(AttendanceGroupWorkSchedule::class);
    }

    /** @return HasMany<AttendanceGroupDateRule, $this> */
    public function dateRules(): HasMany
    {
        return $this->hasMany(AttendanceGroupDateRule::class);
    }

    /** @return BelongsToMany<WorkShift, $this> */
    public function allowedShifts(): BelongsToMany
    {
        return $this->belongsToMany(WorkShift::class, 'attendance_group_allowed_shifts')
            ->withPivot('sort_order')
            ->withTimestamps();
    }
}
