<?php

namespace App\Models;

use App\Enums\AttendanceSource;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeAttendanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * @property CarbonImmutable $work_date
 * @property string $occurrence_key
 * @property AttendanceSource $attendance_source
 * @property int|null $work_shift_id
 * @property CarbonImmutable $scheduled_start_at
 * @property CarbonImmutable $scheduled_end_at
 * @property int $late_tolerance_minutes
 */
class EmployeeAttendance extends Model
{
    /** @use HasFactory<EmployeeAttendanceFactory> */
    use HasFactory;

    /** @var list<string> */
    private const IMMUTABLE_IDENTITY_AND_SNAPSHOT_FIELDS = [
        'employee_id',
        'work_date',
        'occurrence_key',
        'attendance_source',
        'work_shift_id',
        'school_unit_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'late_tolerance_minutes',
    ];

    /** @var list<string> */
    private const WRITE_ONCE_ORIGINAL_FIELDS = [
        'check_in_at',
        'check_in_location_id',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_accuracy_meters',
        'check_in_distance_meters',
        'check_out_at',
        'check_out_location_id',
        'check_out_latitude',
        'check_out_longitude',
        'check_out_accuracy_meters',
        'check_out_distance_meters',
        'check_in_selfie_disk',
        'check_in_selfie_path',
        'check_in_selfie_mime_type',
        'check_in_selfie_size_bytes',
        'check_in_selfie_captured_at',
        'check_in_selfie_deleted_at',
        'check_out_selfie_disk',
        'check_out_selfie_path',
        'check_out_selfie_mime_type',
        'check_out_selfie_size_bytes',
        'check_out_selfie_captured_at',
        'check_out_selfie_deleted_at',
    ];

    protected $fillable = [
        'employee_id',
        'work_date',
        'occurrence_key',
        'attendance_source',
        'work_shift_id',
        'school_unit_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'late_tolerance_minutes',
        'check_in_at',
        'check_in_location_id',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_accuracy_meters',
        'check_in_distance_meters',
        'check_out_at',
        'check_out_location_id',
        'check_out_latitude',
        'check_out_longitude',
        'check_out_accuracy_meters',
        'check_out_distance_meters',
        'check_in_selfie_disk',
        'check_in_selfie_path',
        'check_in_selfie_mime_type',
        'check_in_selfie_size_bytes',
        'check_in_selfie_captured_at',
        'check_in_selfie_deleted_at',
        'check_out_selfie_disk',
        'check_out_selfie_path',
        'check_out_selfie_mime_type',
        'check_out_selfie_size_bytes',
        'check_out_selfie_captured_at',
        'check_out_selfie_deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'attendance_source' => AttendanceSource::class,
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'late_tolerance_minutes' => 'integer',
            'check_in_at' => 'datetime',
            'check_in_latitude' => 'decimal:7',
            'check_in_longitude' => 'decimal:7',
            'check_in_accuracy_meters' => 'decimal:2',
            'check_in_distance_meters' => 'decimal:3',
            'check_out_at' => 'datetime',
            'check_out_latitude' => 'decimal:7',
            'check_out_longitude' => 'decimal:7',
            'check_out_accuracy_meters' => 'decimal:2',
            'check_out_distance_meters' => 'decimal:3',
            'check_in_selfie_size_bytes' => 'integer',
            'check_in_selfie_captured_at' => 'datetime',
            'check_in_selfie_deleted_at' => 'datetime',
            'check_out_selfie_size_bytes' => 'integer',
            'check_out_selfie_captured_at' => 'datetime',
            'check_out_selfie_deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $attendance): void {
            $attendance->assertValidFoundation();
        });

        static::updating(function (self $attendance): void {
            if ($attendance->isDirty(self::IMMUTABLE_IDENTITY_AND_SNAPSHOT_FIELDS)) {
                throw new InvalidArgumentException('Identitas dan snapshot sesi absensi tidak dapat diubah.');
            }

            foreach (self::WRITE_ONCE_ORIGINAL_FIELDS as $field) {
                if ($attendance->isDirty($field) && $attendance->getRawOriginal($field) !== null) {
                    throw new InvalidArgumentException('Data asli check-in, check-out, GPS, dan selfie tidak dapat ditimpa.');
                }
            }
        });
    }

    public static function regularOccurrenceKey(CarbonInterface|string $workDate): string
    {
        return 'regular:'.CarbonImmutable::parse($workDate)->toDateString();
    }

    public static function selectedShiftOccurrenceKey(
        CarbonInterface|string $workDate,
        WorkShift|int $workShift,
    ): string {
        $workShiftId = $workShift instanceof WorkShift ? $workShift->id : $workShift;

        if ($workShiftId < 1) {
            throw new InvalidArgumentException('ID shift untuk occurrence absensi harus valid.');
        }

        return 'selected-shift:'.CarbonImmutable::parse($workDate)->toDateString().':shift:'.$workShiftId;
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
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

    /** @return BelongsTo<AttendanceLocation, $this> */
    public function checkInLocation(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'check_in_location_id');
    }

    /** @return BelongsTo<AttendanceLocation, $this> */
    public function checkOutLocation(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'check_out_location_id');
    }

    private function assertValidFoundation(): void
    {
        if (! $this->scheduled_end_at->gt($this->scheduled_start_at)) {
            throw new InvalidArgumentException('Snapshot selesai sesi absensi harus setelah waktu mulai.');
        }

        if ($this->scheduled_start_at->toDateString() !== $this->work_date->toDateString()) {
            throw new InvalidArgumentException('Work date harus sama dengan tanggal mulai shift.');
        }

        if ($this->late_tolerance_minutes < 0) {
            throw new InvalidArgumentException('Toleransi keterlambatan tidak boleh negatif.');
        }

        $expectedKey = match ($this->attendance_source) {
            AttendanceSource::RegularSchedule => self::regularOccurrenceKey($this->work_date),
            AttendanceSource::SelectedShift => $this->work_shift_id === null
                ? throw new InvalidArgumentException('Sesi selected shift wajib memiliki master shift.')
                : self::selectedShiftOccurrenceKey($this->work_date, $this->work_shift_id),
        };

        if ($this->occurrence_key !== $expectedKey) {
            throw new InvalidArgumentException('Occurrence key sesi absensi tidak sesuai sumber dan tanggal kerja.');
        }
    }
}
