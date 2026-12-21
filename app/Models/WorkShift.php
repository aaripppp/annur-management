<?php

namespace App\Models;

use Database\Factories\WorkShiftFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;

class WorkShift extends Model
{
    /** @use HasFactory<WorkShiftFactory> */
    use HasFactory;

    protected $fillable = [
        'school_unit_id',
        'code',
        'name',
        'start_time',
        'end_time',
        'ends_next_day',
        'late_tolerance_minutes',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'ends_next_day' => 'boolean',
            'late_tolerance_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (WorkShift $shift): void {
            $shift->assertValidTimeRange();

            if ($shift->exists
                && $shift->isDirty(['start_time', 'end_time', 'ends_next_day'])
                && ($shift->workSchedules()->exists()
                    || $shift->attendanceGroupWorkSchedules()->exists()
                    || $shift->attendanceGroupDateRules()->exists()
                    || $shift->scheduleExceptions()->exists()
                    || $shift->scheduleTemplateDays()->exists())) {
                throw new InvalidArgumentException('Jam shift yang sudah digunakan tidak dapat diubah. Buat shift baru untuk menjaga histori.');
            }
        });
    }

    protected function code(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Str::upper(trim($value)),
        );
    }

    /** @param Builder<WorkShift> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @param Builder<WorkShift> $query */
    public function scopeAvailableForUnit(Builder $query, ?int $schoolUnitId): Builder
    {
        return $query->where(function (Builder $scopeQuery) use ($schoolUnitId): void {
            $scopeQuery->whereNull('school_unit_id');

            if ($schoolUnitId !== null) {
                $scopeQuery->orWhere('school_unit_id', $schoolUnitId);
            }
        });
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<EmployeeWorkSchedule, $this> */
    public function workSchedules(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class);
    }

    /** @return HasMany<ScheduleException, $this> */
    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    /** @return HasMany<ScheduleTemplateDay, $this> */
    public function scheduleTemplateDays(): HasMany
    {
        return $this->hasMany(ScheduleTemplateDay::class);
    }

    /** @return HasMany<AttendanceGroupWorkSchedule, $this> */
    public function attendanceGroupWorkSchedules(): HasMany
    {
        return $this->hasMany(AttendanceGroupWorkSchedule::class);
    }

    /** @return HasMany<AttendanceGroupDateRule, $this> */
    public function attendanceGroupDateRules(): HasMany
    {
        return $this->hasMany(AttendanceGroupDateRule::class);
    }

    /** @return HasMany<EmployeeAttendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class);
    }

    /** @return BelongsToMany<AttendanceGroup, $this> */
    public function allowedAttendanceGroups(): BelongsToMany
    {
        return $this->belongsToMany(AttendanceGroup::class, 'attendance_group_allowed_shifts')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    private function assertValidTimeRange(): void
    {
        $start = self::timeInSeconds((string) $this->start_time);
        $end = self::timeInSeconds((string) $this->end_time);

        if ($start === $end) {
            throw new InvalidArgumentException('Jam mulai dan selesai shift tidak boleh sama.');
        }

        if (! $this->ends_next_day && $end <= $start) {
            throw new InvalidArgumentException('Shift pada hari yang sama harus selesai setelah jam mulai.');
        }

        if ($this->ends_next_day && $end > $start) {
            throw new InvalidArgumentException('Shift lintas tengah malam harus selesai pada jam yang sama atau lebih awal dari jam mulai.');
        }
    }

    private static function timeInSeconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));

        if (count($parts) < 2 || $parts[0] > 23 || $parts[1] > 59 || ($parts[2] ?? 0) > 59) {
            throw new InvalidArgumentException('Format jam shift tidak valid.');
        }

        return ($parts[0] * 3600) + ($parts[1] * 60) + ($parts[2] ?? 0);
    }
}
