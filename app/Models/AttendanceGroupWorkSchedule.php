<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AttendanceGroupWorkScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class AttendanceGroupWorkSchedule extends Model
{
    /** @use HasFactory<AttendanceGroupWorkScheduleFactory> */
    use HasFactory;

    protected $fillable = [
        'attendance_group_id',
        'school_unit_id',
        'weekday',
        'is_working_day',
        'work_shift_id',
        'late_tolerance_minutes',
        'effective_from',
        'effective_until',
        'revision_key',
        'change_reason',
        'created_by',
        'ended_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'is_working_day' => 'boolean',
            'late_tolerance_minutes' => 'integer',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $schedule): void {
            if ($schedule->weekday < 1 || $schedule->weekday > 7) {
                throw new InvalidArgumentException('Hari jadwal harus menggunakan ISO weekday 1 sampai 7.');
            }

            if ($schedule->is_working_day !== ($schedule->work_shift_id !== null)) {
                throw new InvalidArgumentException('Hari kerja wajib memiliki shift dan hari libur tidak boleh memiliki shift.');
            }

            if ($schedule->late_tolerance_minutes < 0) {
                throw new InvalidArgumentException('Toleransi keterlambatan tidak boleh negatif.');
            }

            if ($schedule->effective_until !== null && ! $schedule->effective_until->gt($schedule->effective_from)) {
                throw new InvalidArgumentException('Tanggal akhir jadwal harus setelah tanggal mulai.');
            }
        });

        static::updating(function (self $schedule): void {
            if ($schedule->isDirty([
                'attendance_group_id', 'school_unit_id', 'weekday', 'is_working_day', 'work_shift_id',
                'late_tolerance_minutes', 'effective_from', 'revision_key', 'change_reason', 'created_by',
            ])) {
                throw new InvalidArgumentException('Identitas jadwal kelompok tidak dapat diubah. Buat revisi baru.');
            }
        });

        static::deleting(function (): never {
            throw new InvalidArgumentException('Riwayat jadwal kelompok tidak dapat dihapus.');
        });
    }

    /** @param Builder<self> $query */
    public function scopeEffectiveOn(Builder $query, CarbonInterface|string $date): Builder
    {
        $workDate = CarbonImmutable::parse($date)->toDateString();

        return $query
            ->whereNull('cancelled_at')
            ->whereDate('effective_from', '<=', $workDate)
            ->where(function (Builder $periodQuery) use ($workDate): void {
                $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $workDate);
            });
    }

    /** @param Builder<self> $query */
    public function scopeForSchoolUnit(Builder $query, ?int $schoolUnitId): Builder
    {
        if ($schoolUnitId === null) {
            return $query->whereNull('school_unit_id');
        }

        return $query->where('school_unit_id', $schoolUnitId);
    }

    /** @return BelongsTo<AttendanceGroup, $this> */
    public function attendanceGroup(): BelongsTo
    {
        return $this->belongsTo(AttendanceGroup::class);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    /** @return BelongsTo<WorkShift, $this> */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
