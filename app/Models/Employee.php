<?php

namespace App\Models;

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'employee_number',
        'name',
        'employment_type',
        'position',
        'joined_at',
        'ended_at',
        'is_active',
        'national_id_number',
        'gender',
        'birth_place',
        'birth_date',
        'employment_status',
        'education_level',
        'education_major',
        'marital_status',
        'spouse_name',
        'children_count',
        'personal_phone',
        'personal_email',
        'domicile_address',
        'emergency_phone',
        'emergency_contact_name',
        'emergency_contact_relationship',
    ];

    protected $hidden = [
        'national_id_number',
        'national_id_hash',
        'gender',
        'birth_place',
        'birth_date',
        'employment_status',
        'education_level',
        'education_major',
        'marital_status',
        'spouse_name',
        'children_count',
        'personal_phone',
        'personal_email',
        'domicile_address',
        'emergency_phone',
        'emergency_contact_name',
        'emergency_contact_relationship',
    ];

    protected function casts(): array
    {
        return [
            'employment_type' => EmploymentType::class,
            'joined_at' => 'date',
            'ended_at' => 'date',
            'is_active' => 'boolean',
            'national_id_number' => 'encrypted',
            'gender' => EmployeeGender::class,
            'birth_date' => 'date',
            'employment_status' => EmployeeEmploymentStatus::class,
            'education_level' => EmployeeEducationLevel::class,
            'marital_status' => EmployeeMaritalStatus::class,
            'spouse_name' => 'encrypted',
            'children_count' => 'integer',
            'personal_phone' => 'encrypted',
            'personal_email' => 'encrypted',
            'domicile_address' => 'encrypted',
            'emergency_phone' => 'encrypted',
            'emergency_contact_name' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Employee $employee): void {
            if ($employee->ended_at !== null && $employee->ended_at->lt($employee->joined_at)) {
                throw new InvalidArgumentException('Tanggal selesai masa kerja tidak boleh lebih awal dari tanggal bergabung.');
            }

            if (! $employee->isDirty('national_id_number')) {
                return;
            }

            $nationalIdNumber = $employee->national_id_number;

            if ($nationalIdNumber === null || trim($nationalIdNumber) === '') {
                $employee->national_id_number = null;
                $employee->national_id_hash = null;

                return;
            }

            $nationalIdNumber = trim($nationalIdNumber);

            if (preg_match('/^\d{16}$/', $nationalIdNumber) !== 1) {
                throw new InvalidArgumentException('NIK harus terdiri dari tepat 16 digit.');
            }

            $employee->national_id_number = $nationalIdNumber;
            $employee->national_id_hash = self::nationalIdHash($nationalIdNumber);
        });
    }

    public static function nationalIdHash(string $nationalIdNumber): string
    {
        $nationalIdNumber = trim($nationalIdNumber);

        if (preg_match('/^\d{16}$/', $nationalIdNumber) !== 1) {
            throw new InvalidArgumentException('NIK harus terdiri dari tepat 16 digit.');
        }

        $key = (string) config('app.key');

        if ($key === '') {
            throw new InvalidArgumentException('Application key diperlukan untuk membuat blind index NIK.');
        }

        return hash_hmac(
            'sha256',
            "employee-national-id-v1\0".$nationalIdNumber,
            $key,
        );
    }

    protected function tenureLabel(): Attribute
    {
        return Attribute::get(function (): string {
            $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
            $joinedAt = $this->joined_at->toImmutable()->startOfDay();
            $endedAt = $this->ended_at?->toImmutable()->startOfDay();
            $until = $endedAt !== null && $endedAt->lt($today) ? $endedAt : $today;

            if ($joinedAt->gt($until)) {
                return '0 bulan';
            }

            $completeMonths = (($until->year - $joinedAt->year) * 12) + ($until->month - $joinedAt->month);

            if ($until->day < $joinedAt->day) {
                $completeMonths--;
            }

            $completeMonths = max(0, $completeMonths);
            $years = intdiv($completeMonths, 12);
            $months = $completeMonths % 12;

            if ($years === 0) {
                return $months.' bulan';
            }

            return $years.' tahun '.$months.' bulan';
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<EmployeeUnit, $this> */
    public function unitAssignments(): HasMany
    {
        return $this->hasMany(EmployeeUnit::class);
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

    /** @return HasMany<EmployeeAttendanceGroupAssignment, $this> */
    public function attendanceGroupAssignments(): HasMany
    {
        return $this->hasMany(EmployeeAttendanceGroupAssignment::class);
    }

    /** @return HasMany<EmployeeAttendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class);
    }

    /** @return HasMany<EmployeePayrollComponent, $this> */
    public function payrollComponents(): HasMany
    {
        return $this->hasMany(EmployeePayrollComponent::class);
    }

    /** @return HasMany<Payroll, $this> */
    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class);
    }

    /** @return HasMany<ThrTransaction, $this> */
    public function thrTransactions(): HasMany
    {
        return $this->hasMany(ThrTransaction::class);
    }

    /** @return HasOne<EmployeeBankAccount, $this> */
    public function bankAccount(): HasOne
    {
        return $this->hasOne(EmployeeBankAccount::class);
    }
}
