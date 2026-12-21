<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeAttendanceGroupAssignmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class EmployeeAttendanceGroupAssignment extends Model
{
    /** @use HasFactory<EmployeeAttendanceGroupAssignmentFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'attendance_group_id',
        'effective_from',
        'effective_until',
        'created_by',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (EmployeeAttendanceGroupAssignment $assignment): void {
            if ($assignment->effective_until !== null
                && ! $assignment->effective_until->gt($assignment->effective_from)) {
                throw new InvalidArgumentException('Tanggal akhir penetapan harus setelah tanggal mulai.');
            }

            if (trim((string) $assignment->reason) === '') {
                throw new InvalidArgumentException('Alasan penetapan kelompok absensi wajib diisi.');
            }
        });

        static::updating(function (EmployeeAttendanceGroupAssignment $assignment): void {
            if ($assignment->isDirty(['employee_id', 'attendance_group_id', 'effective_from', 'created_by', 'reason'])) {
                throw new InvalidArgumentException('Identitas penetapan tidak dapat diubah. Tutup periode lama dan buat penetapan baru.');
            }
        });

        static::deleting(function (): never {
            throw new InvalidArgumentException('Riwayat kelompok absensi tidak dapat dihapus.');
        });
    }

    /**
     * @param  Builder<EmployeeAttendanceGroupAssignment>  $query
     */
    public function scopeActiveOn(Builder $query, CarbonInterface|string $date): Builder
    {
        $workDate = CarbonImmutable::parse($date)->toDateString();

        return $query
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

    /** @return BelongsTo<AttendanceGroup, $this> */
    public function attendanceGroup(): BelongsTo
    {
        return $this->belongsTo(AttendanceGroup::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
