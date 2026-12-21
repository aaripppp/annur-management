<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\SchoolLevel;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string $role
 * @property SchoolLevel|null $school_level
 * @property bool $is_active
 * @property bool $must_change_password
 * @property string|null $position
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'role', 'school_level', 'is_active', 'position'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_TU_UNIT = 'tu_unit';

    public const ROLE_EMPLOYEE = 'employee';

    public const ROLE_ADMIN_KEPEGAWAIAN = 'admin_kepegawaian';

    public const ROLE_ADMIN_PAYROLL = 'admin_payroll';

    public const POSITION_DIRECTOR = 'Direktur Keuangan';

    public const POSITION_HEAD_TU_FOUNDATION = 'Kepala TU Yayasan';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'school_level',
        'is_active',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'school_level' => SchoolLevel::class,
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isTuUnit(): bool
    {
        return $this->role === self::ROLE_TU_UNIT;
    }

    public function isEmployee(): bool
    {
        return $this->role === self::ROLE_EMPLOYEE;
    }

    public function isAdminKepegawaian(): bool
    {
        return $this->role === self::ROLE_ADMIN_KEPEGAWAIAN;
    }

    public function isAdminPayroll(): bool
    {
        return $this->role === self::ROLE_ADMIN_PAYROLL;
    }

    public function hasSchoolLevel(SchoolLevel $schoolLevel): bool
    {
        return $this->school_level === $schoolLevel;
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    public function mustChangePassword(): bool
    {
        return (bool) $this->must_change_password;
    }

    public function canManageKepegawaian(): bool
    {
        return $this->isActive()
            && ($this->isSuperAdmin() || $this->isAdmin() || $this->isAdminKepegawaian());
    }

    public function hasReservedPosition(): bool
    {
        return in_array($this->position, [
            self::POSITION_DIRECTOR,
            self::POSITION_HEAD_TU_FOUNDATION,
        ], true);
    }

    public function roleLabel(): string
    {
        return match ($this->role) {
            self::ROLE_SUPER_ADMIN => 'Super Admin',
            self::ROLE_TU_UNIT => 'TU Unit',
            self::ROLE_EMPLOYEE => 'Pegawai',
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_ADMIN_KEPEGAWAIAN => 'Admin Kepegawaian',
            self::ROLE_ADMIN_PAYROLL => 'Admin Payroll',
            default => 'Tidak Dikenal',
        };
    }

    public function initials(): string
    {
        $initials = Str::initials($this->displayName(), true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    public function displayName(): string
    {
        if (! $this->isEmployee()) {
            return $this->name;
        }

        return $this->employee?->name ?? $this->name;
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'created_by');
    }

    /** @return HasOne<Employee, $this> */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /** @return HasMany<WorkShift, $this> */
    public function createdWorkShifts(): HasMany
    {
        return $this->hasMany(WorkShift::class, 'created_by');
    }

    /** @return HasMany<EmployeeWorkSchedule, $this> */
    public function createdWorkSchedules(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class, 'created_by');
    }

    /** @return HasMany<ScheduleException, $this> */
    public function createdScheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class, 'created_by');
    }

    /** @return HasMany<ScheduleTemplate, $this> */
    public function createdScheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class, 'created_by');
    }

    /** @return HasMany<ScheduleTemplate, $this> */
    public function updatedScheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class, 'updated_by');
    }
}
