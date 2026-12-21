<?php

namespace App\Models;

use App\Enums\ScheduleExceptionType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeWorkScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class EmployeeWorkSchedule extends Model
{
    /** @use HasFactory<EmployeeWorkScheduleFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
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
        static::saving(function (EmployeeWorkSchedule $schedule): void {
            $schedule->assertValidFoundation();
        });

        static::updating(function (EmployeeWorkSchedule $schedule): void {
            if ($schedule->isDirty([
                'employee_id',
                'school_unit_id',
                'weekday',
                'is_working_day',
                'work_shift_id',
                'late_tolerance_minutes',
                'effective_from',
                'revision_key',
                'change_reason',
                'created_by',
            ])) {
                throw new InvalidArgumentException('Identitas jadwal tidak dapat diubah. Tutup periode lama dan buat revisi baru.');
            }
        });

        static::deleting(function (): never {
            throw new InvalidArgumentException('Riwayat jadwal tidak dapat dihapus. Gunakan penutupan periode atau pembatalan.');
        });
    }

    /** @param Builder<EmployeeWorkSchedule> $query */
    public function scopeForWeekday(Builder $query, int $weekday): Builder
    {
        if ($weekday < 1 || $weekday > 7) {
            throw new InvalidArgumentException('Hari jadwal harus menggunakan ISO weekday 1 sampai 7.');
        }

        return $query->where('weekday', $weekday);
    }

    /** @param Builder<EmployeeWorkSchedule> $query */
    public function scopeEffectiveOn(Builder $query, CarbonInterface|string $date): Builder
    {
        $workDate = CarbonImmutable::parse($date)->toDateString();

        return $query
            ->whereNull('cancelled_at')
            ->whereDate('effective_from', '<=', $workDate)
            ->where(function (Builder $periodQuery) use ($workDate): void {
                $periodQuery
                    ->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $workDate);
            });
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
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

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    private function assertValidFoundation(): void
    {
        if ($this->weekday < 1 || $this->weekday > 7) {
            throw new InvalidArgumentException('Hari jadwal harus menggunakan ISO weekday 1 sampai 7.');
        }

        if ($this->is_working_day !== ($this->work_shift_id !== null)) {
            throw new InvalidArgumentException('Hari kerja wajib memiliki shift dan hari nonkerja tidak boleh memiliki shift.');
        }

        if ($this->late_tolerance_minutes !== null
            && ($this->late_tolerance_minutes < 0 || $this->late_tolerance_minutes > 1440)) {
            throw new InvalidArgumentException('Snapshot toleransi keterlambatan harus antara 0 sampai 1440 menit.');
        }

        if ($this->effective_until !== null && ! $this->effective_until->gt($this->effective_from)) {
            throw new InvalidArgumentException('Tanggal akhir jadwal harus setelah tanggal mulai.');
        }

        $employee = $this->employee()->firstOrFail();

        if ($this->effective_from->lt($employee->joined_at)
            || ($employee->ended_at !== null
                && ($this->effective_until === null || $this->effective_until->gt($employee->ended_at->addDay())))) {
            throw new InvalidArgumentException('Periode jadwal harus berada di dalam masa kerja pegawai.');
        }

        if ($this->work_shift_id !== null) {
            $shift = $this->workShift()->firstOrFail();

            if ($shift->school_unit_id !== null && $shift->school_unit_id !== $this->school_unit_id) {
                throw new InvalidArgumentException('Shift khusus unit hanya dapat digunakan untuk unit yang sama.');
            }
        }

        if ($this->is_working_day && $this->hasAdditionalExceptionInPeriod()) {
            throw new InvalidArgumentException('Jadwal reguler tidak boleh membuat occurrence kedua pada tanggal exception tambahan.');
        }
    }

    private function hasAdditionalExceptionInPeriod(): bool
    {
        return ScheduleException::query()
            ->active()
            ->where('employee_id', $this->employee_id)
            ->where('exception_type', ScheduleExceptionType::Additional->value)
            ->whereDate('work_date', '>=', $this->effective_from->toDateString())
            ->when(
                $this->effective_until !== null,
                fn (Builder $query): Builder => $query->whereDate('work_date', '<', $this->effective_until->toDateString()),
            )
            ->get(['work_date'])
            ->contains(fn (ScheduleException $exception): bool => $exception->work_date->dayOfWeekIso === $this->weekday);
    }
}
