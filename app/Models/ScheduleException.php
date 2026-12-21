<?php

namespace App\Models;

use App\Enums\ScheduleExceptionType;
use App\Services\EmployeeScheduleResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\ScheduleExceptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class ScheduleException extends Model
{
    /** @use HasFactory<ScheduleExceptionFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'school_unit_id',
        'work_date',
        'exception_type',
        'work_shift_id',
        'late_tolerance_minutes',
        'custom_start_time',
        'custom_end_time',
        'custom_ends_next_day',
        'reason',
        'created_by',
        'replaces_exception_id',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'exception_type' => ScheduleExceptionType::class,
            'late_tolerance_minutes' => 'integer',
            'custom_ends_next_day' => 'boolean',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ScheduleException $exception): void {
            $exception->assertValidFoundation();
        });

        static::updating(function (ScheduleException $exception): void {
            if ($exception->isDirty([
                'employee_id',
                'school_unit_id',
                'work_date',
                'exception_type',
                'work_shift_id',
                'late_tolerance_minutes',
                'custom_start_time',
                'custom_end_time',
                'custom_ends_next_day',
                'reason',
                'created_by',
                'replaces_exception_id',
            ])) {
                throw new InvalidArgumentException('Exception tidak dapat diedit. Void data lama dan buat exception pengganti.');
            }
        });

        static::deleting(function (): never {
            throw new InvalidArgumentException('Riwayat exception tidak dapat dihapus. Gunakan proses void.');
        });
    }

    /** @param Builder<ScheduleException> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    /** @param Builder<ScheduleException> $query */
    public function scopeForWorkDate(Builder $query, CarbonInterface|string $date): Builder
    {
        return $query->whereDate('work_date', CarbonImmutable::parse($date)->toDateString());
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
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return BelongsTo<ScheduleException, $this> */
    public function replacedException(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_exception_id');
    }

    /** @return HasMany<ScheduleException, $this> */
    public function replacements(): HasMany
    {
        return $this->hasMany(self::class, 'replaces_exception_id');
    }

    private function assertValidFoundation(): void
    {
        $employee = $this->employee()->firstOrFail();

        if ($this->work_date->lt($employee->joined_at)
            || ($employee->ended_at !== null && $this->work_date->gt($employee->ended_at))) {
            throw new InvalidArgumentException('Tanggal pengecualian harus berada di dalam masa kerja pegawai.');
        }

        if (trim((string) $this->reason) === '') {
            throw new InvalidArgumentException('Alasan Jadwal Khusus wajib diisi.');
        }

        if ($this->late_tolerance_minutes !== null
            && ($this->late_tolerance_minutes < 0 || $this->late_tolerance_minutes > 1440)) {
            throw new InvalidArgumentException('Snapshot toleransi keterlambatan harus antara 0 sampai 1440 menit.');
        }

        $hasShift = $this->work_shift_id !== null;
        $hasAnyCustomTime = $this->custom_start_time !== null
            || $this->custom_end_time !== null
            || $this->custom_ends_next_day !== null;

        if ($this->exception_type === ScheduleExceptionType::DayOff) {
            if ($hasShift || $hasAnyCustomTime) {
                throw new InvalidArgumentException('Hari tidak bekerja tidak boleh memiliki shift atau jam custom.');
            }

            return;
        }

        $hasCompleteCustomTime = $this->custom_start_time !== null
            && $this->custom_end_time !== null
            && $this->custom_ends_next_day !== null;

        if ($hasShift === $hasAnyCustomTime || ($hasAnyCustomTime && ! $hasCompleteCustomTime)) {
            throw new InvalidArgumentException('Exception kerja wajib menggunakan satu master shift atau satu set jam custom lengkap.');
        }

        if ($hasShift) {
            $shift = $this->workShift()->firstOrFail();

            if ($shift->school_unit_id !== null && $shift->school_unit_id !== $this->school_unit_id) {
                throw new InvalidArgumentException('Shift khusus unit hanya dapat digunakan untuk unit yang sama.');
            }

        } else {
            $this->assertValidCustomTimeRange();
        }

        if ($this->exception_type === ScheduleExceptionType::Additional
            && app(EmployeeScheduleResolver::class)->resolveBaseline($employee, $this->work_date)['is_working_day']) {
            throw new InvalidArgumentException('Jadwal tambahan hanya dapat dibuat pada tanggal tanpa jadwal reguler bekerja.');
        }
    }

    private function assertValidCustomTimeRange(): void
    {
        $start = self::timeInSeconds((string) $this->custom_start_time);
        $end = self::timeInSeconds((string) $this->custom_end_time);

        if ($start === $end) {
            throw new InvalidArgumentException('Jam mulai dan selesai exception tidak boleh sama.');
        }

        if (! $this->custom_ends_next_day && $end <= $start) {
            throw new InvalidArgumentException('Exception pada hari yang sama harus selesai setelah jam mulai.');
        }

        if ($this->custom_ends_next_day && $end > $start) {
            throw new InvalidArgumentException('Exception lintas tengah malam harus selesai pada jam yang sama atau lebih awal dari jam mulai.');
        }
    }

    private static function timeInSeconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));

        if (count($parts) < 2 || $parts[0] > 23 || $parts[1] > 59 || ($parts[2] ?? 0) > 59) {
            throw new InvalidArgumentException('Format jam exception tidak valid.');
        }

        return ($parts[0] * 3600) + ($parts[1] * 60) + ($parts[2] ?? 0);
    }
}
