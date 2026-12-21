<?php

namespace App\Models;

use App\Enums\AttendanceGroupDateRuleType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AttendanceGroupDateRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class AttendanceGroupDateRule extends Model
{
    /** @use HasFactory<AttendanceGroupDateRuleFactory> */
    use HasFactory;

    protected $fillable = [
        'attendance_group_id', 'school_unit_id', 'work_date', 'rule_type', 'work_shift_id', 'late_tolerance_minutes', 'reason',
        'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'rule_type' => AttendanceGroupDateRuleType::class,
            'late_tolerance_minutes' => 'integer',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            if ($rule->rule_type === AttendanceGroupDateRuleType::Working && $rule->work_shift_id === null) {
                throw new InvalidArgumentException('Aturan masuk wajib memiliki shift kerja.');
            }

            if ($rule->rule_type === AttendanceGroupDateRuleType::Holiday && $rule->work_shift_id !== null) {
                throw new InvalidArgumentException('Aturan libur tidak boleh memiliki shift kerja.');
            }

            if (trim((string) $rule->reason) === '') {
                throw new InvalidArgumentException('Alasan aturan tanggal kelompok wajib diisi.');
            }

            if ($rule->late_tolerance_minutes !== null
                && ($rule->late_tolerance_minutes < 0 || $rule->late_tolerance_minutes > 1440)) {
                throw new InvalidArgumentException('Snapshot toleransi keterlambatan harus antara 0 sampai 1440 menit.');
            }
        });

        static::updating(function (self $rule): void {
            if ($rule->isDirty(['attendance_group_id', 'school_unit_id', 'work_date', 'rule_type', 'work_shift_id', 'late_tolerance_minutes', 'reason', 'created_by'])) {
                throw new InvalidArgumentException('Aturan tanggal tidak dapat diedit. Void aturan lama dan buat pengganti.');
            }
        });

        static::deleting(function (): never {
            throw new InvalidArgumentException('Riwayat aturan tanggal kelompok tidak dapat dihapus.');
        });
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    /** @param Builder<self> $query */
    public function scopeForWorkDate(Builder $query, CarbonInterface|string $date): Builder
    {
        return $query->whereDate('work_date', CarbonImmutable::parse($date)->toDateString());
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

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
