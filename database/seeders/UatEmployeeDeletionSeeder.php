<?php

namespace Database\Seeders;

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Enums\ScheduleExceptionType;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeAttendanceGroupService;
use App\Services\EmployeeUnitAssignmentService;
use App\Services\EmployeeWorkScheduleService;
use App\Services\ScheduleExceptionService;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class UatEmployeeDeletionSeeder extends Seeder
{
    public const DATABASE = 'annur_absensi_uat_disposable';

    /** @var list<string> */
    public const USER_EMAILS = [
        'uat.super-admin@example.test',
        'uat.admin-kepegawaian@example.test',
        'uat.unauthorized-admin@example.test',
        'uat.pwa-employee@example.test',
    ];

    /** @var list<string> */
    public const EMPLOYEE_NUMBERS = [
        'UAT-NO-ACCOUNT-001',
        'UAT-PWA-001',
        '001234567',
        'UAT-HISTORY-001',
        'UAT-COMPARE-001',
        'UAT-INACTIVE-001',
    ];

    public function run(): void
    {
        $this->assertSafeEnvironment();
        $password = $this->fixturePassword();

        DB::transaction(function () use ($password): void {
            $fixtureIdentifierCount = $this->fixtureIdentifierCount();

            if ($fixtureIdentifierCount === 0) {
                $this->createFixture($password);
            }

            $this->assertFixtureIsCompleteAndUnchanged($password);
        });

        $this->command?->info('UAT employee deletion fixture ready: '.json_encode($this->summary(), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $historyEmployeeId = Employee::query()
            ->where('employee_number', 'UAT-HISTORY-001')
            ->value('id');

        return [
            'users' => User::query()->whereIn('email', self::USER_EMAILS)->count(),
            'employees' => Employee::query()->whereIn('employee_number', self::EMPLOYEE_NUMBERS)->count(),
            'school_units' => SchoolUnit::query()->whereIn('code', array_keys($this->schoolUnits()))->count(),
            'attendance_groups' => AttendanceGroup::query()->whereIn('code', array_keys($this->attendanceGroups()))->count(),
            'work_shifts' => WorkShift::query()->whereIn('code', array_keys($this->workShifts()))->count(),
            'unit_assignments' => $historyEmployeeId === null ? 0 : EmployeeUnit::query()->where('employee_id', $historyEmployeeId)->count(),
            'attendance_group_assignments' => $historyEmployeeId === null ? 0 : EmployeeAttendanceGroupAssignment::query()->where('employee_id', $historyEmployeeId)->count(),
            'work_schedules' => $historyEmployeeId === null ? 0 : EmployeeWorkSchedule::query()->where('employee_id', $historyEmployeeId)->count(),
            'schedule_exceptions' => $historyEmployeeId === null ? 0 : ScheduleException::query()->where('employee_id', $historyEmployeeId)->count(),
        ];
    }

    protected function assertSafeEnvironment(): void
    {
        $errors = [];

        if (! $this->isUatEnvironment()) {
            $errors[] = 'APP_ENV harus uat.';
        }

        if (config('database.default') !== 'mysql') {
            $errors[] = 'DB_CONNECTION harus mysql.';
        }

        if (config('database.connections.mysql.database') !== self::DATABASE) {
            $errors[] = 'Target konfigurasi database UAT tidak sesuai.';
        }

        if (config('database.connections.mysql.url') !== null) {
            $errors[] = 'DB_URL UAT harus null.';
        }

        if (config('session.driver') !== 'database' || config('session.connection') !== null) {
            $errors[] = 'Konfigurasi session UAT tidak terisolasi.';
        }

        if (app()->configurationIsCached()) {
            $errors[] = 'Config cache tidak diizinkan untuk seeder UAT.';
        }

        if ($errors !== []) {
            throw new RuntimeException(implode(' ', $errors));
        }

        $connection = DB::connection();
        $actualDatabase = $connection->selectOne('SELECT DATABASE() AS database_name');

        if ($connection->getDriverName() !== 'mysql'
            || ($actualDatabase->database_name ?? null) !== self::DATABASE
            || $connection->getDatabaseName() !== self::DATABASE) {
            throw new RuntimeException('Koneksi aktual tidak menunjuk database MySQL UAT yang disetujui.');
        }

        foreach (['migrations', 'users', 'employees', 'sessions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Schema UAT belum lengkap untuk fixture hapus pegawai.');
            }
        }
    }

    protected function fixturePassword(): string
    {
        $password = env('UAT_FIXTURE_PASSWORD');

        if (! is_string($password) || mb_strlen($password) < 16) {
            throw new RuntimeException('UAT_FIXTURE_PASSWORD wajib tersedia dan minimal 16 karakter.');
        }

        return $password;
    }

    protected function isUatEnvironment(): bool
    {
        return app()->environment('uat') && config('app.env') === 'uat';
    }

    private function fixtureIdentifierCount(): int
    {
        return User::query()->whereIn('email', self::USER_EMAILS)->count()
            + Employee::query()->whereIn('employee_number', self::EMPLOYEE_NUMBERS)->count()
            + SchoolUnit::query()->whereIn('code', array_keys($this->schoolUnits()))->count()
            + AttendanceGroup::query()->whereIn('code', array_keys($this->attendanceGroups()))->count()
            + WorkShift::query()->whereIn('code', array_keys($this->workShifts()))->count();
    }

    private function createFixture(string $password): void
    {
        foreach ($this->users() as $attributes) {
            User::query()->create([...$attributes, 'password' => $password]);
        }

        foreach ($this->schoolUnits() as $code => $attributes) {
            SchoolUnit::query()->create(['code' => $code, ...$attributes]);
        }

        foreach ($this->attendanceGroups() as $code => $attributes) {
            AttendanceGroup::query()->create(['code' => $code, ...$attributes]);
        }

        $actor = User::query()->where('email', 'uat.admin-kepegawaian@example.test')->sole();

        foreach ($this->workShifts() as $code => $attributes) {
            WorkShift::query()->create(['code' => $code, 'created_by' => $actor->id, ...$attributes]);
        }

        $pwaAccount = User::query()->where('email', 'uat.pwa-employee@example.test')->sole();

        foreach ($this->employees($pwaAccount->id) as $attributes) {
            Employee::query()->create($attributes);
        }

        $units = SchoolUnit::query()->whereIn('code', ['SD', 'SMP'])->get()->keyBy('code');
        $groups = AttendanceGroup::query()->whereIn('code', ['guru'])->get()->keyBy('code');
        $shifts = WorkShift::query()->whereIn('code', ['UAT-NORMAL', 'UAT-PAGI'])->get()->keyBy('code');
        $employees = Employee::query()->whereIn('employee_number', [
            'UAT-PWA-001',
            'UAT-HISTORY-001',
            'UAT-COMPARE-001',
        ])->get()->keyBy('employee_number');

        $unitService = app(EmployeeUnitAssignmentService::class);
        $unitService->assign($employees['UAT-PWA-001']->id, $units['SD']->id, '2025-01-01', null, true);
        $unitService->assign($employees['UAT-HISTORY-001']->id, $units['SD']->id, '2025-01-01', '2026-01-01', true);
        $unitService->assign($employees['UAT-HISTORY-001']->id, $units['SMP']->id, '2026-01-01', null, true);
        $unitService->assign($employees['UAT-COMPARE-001']->id, $units['SMP']->id, '2025-01-01', null, true);

        $attendanceGroupService = app(EmployeeAttendanceGroupService::class);
        $attendanceGroupService->assign(
            $employees['UAT-HISTORY-001']->id,
            $groups['guru']->id,
            '2027-01-01',
            $actor->id,
            'Fixture UAT kelompok absensi target deletion.',
        );
        $attendanceGroupService->assign(
            $employees['UAT-COMPARE-001']->id,
            $groups['guru']->id,
            '2027-01-01',
            $actor->id,
            'Fixture UAT pembanding shared master.',
        );

        app(EmployeeWorkScheduleService::class)->createWeeklyRevision(
            $employees['UAT-HISTORY-001']->id,
            collect(range(1, 7))->map(fn (int $weekday): array => [
                'weekday' => $weekday,
                'is_working_day' => $weekday <= 5,
                'work_shift_id' => $weekday <= 5 ? $shifts['UAT-NORMAL']->id : null,
                'school_unit_id' => $units['SMP']->id,
            ])->all(),
            '2027-01-01',
            null,
            'Fixture UAT jadwal mingguan target deletion.',
            $actor->id,
        );

        $exceptionService = app(ScheduleExceptionService::class);
        $originalException = $exceptionService->create(
            $employees['UAT-HISTORY-001']->id,
            '2027-01-04',
            ScheduleExceptionType::DayOff,
            'Fixture UAT exception awal untuk self-reference.',
            actorId: $actor->id,
        );
        $exceptionService->replace(
            $employees['UAT-HISTORY-001']->id,
            $originalException->id,
            ScheduleExceptionType::Replace,
            'Fixture UAT exception pengganti.',
            workShiftId: $shifts['UAT-PAGI']->id,
            schoolUnitId: $units['SMP']->id,
            actorId: $actor->id,
        );
    }

    private function assertFixtureIsCompleteAndUnchanged(string $password): void
    {
        foreach ($this->users() as $expected) {
            $user = User::query()->where('email', $expected['email'])->first();
            $this->assertModelMatches($user, $expected, 'user '.$expected['email']);

            if (! Hash::check($password, (string) $user?->password)) {
                throw new RuntimeException('Fixture UAT berubah: password akun tidak sesuai secret UAT aktif.');
            }
        }

        foreach ($this->schoolUnits() as $code => $expected) {
            $this->assertModelMatches(
                SchoolUnit::query()->where('code', $code)->first(),
                ['code' => $code, ...$expected],
                'unit '.$code,
            );
        }

        foreach ($this->attendanceGroups() as $code => $expected) {
            $this->assertModelMatches(
                AttendanceGroup::query()->where('code', $code)->first(),
                ['code' => $code, ...$expected],
                'kelompok '.$code,
            );
        }

        foreach ($this->workShifts() as $code => $expected) {
            $this->assertModelMatches(
                WorkShift::query()->where('code', $code)->first(),
                ['code' => $code, ...$expected],
                'shift '.$code,
            );
        }

        $pwaAccount = User::query()->where('email', 'uat.pwa-employee@example.test')->firstOrFail();

        foreach ($this->employees($pwaAccount->id) as $expected) {
            $this->assertModelMatches(
                Employee::query()->where('employee_number', $expected['employee_number'])->first(),
                $expected,
                'pegawai '.$expected['employee_number'],
            );
        }

        $historyEmployee = Employee::query()->where('employee_number', 'UAT-HISTORY-001')->sole();
        $comparisonEmployee = Employee::query()->where('employee_number', 'UAT-COMPARE-001')->sole();
        $pwaEmployee = Employee::query()->where('employee_number', 'UAT-PWA-001')->sole();
        $replacement = ScheduleException::query()
            ->where('employee_id', $historyEmployee->id)
            ->whereNotNull('replaces_exception_id')
            ->first();

        $valid = EmployeeUnit::query()->where('employee_id', $historyEmployee->id)->count() === 2
            && EmployeeUnit::query()->where('employee_id', $comparisonEmployee->id)->count() === 1
            && EmployeeUnit::query()->where('employee_id', $pwaEmployee->id)->count() === 1
            && EmployeeAttendanceGroupAssignment::query()->where('employee_id', $historyEmployee->id)->count() === 1
            && EmployeeAttendanceGroupAssignment::query()->where('employee_id', $comparisonEmployee->id)->count() === 1
            && EmployeeWorkSchedule::query()->where('employee_id', $historyEmployee->id)->count() === 7
            && ScheduleException::query()->where('employee_id', $historyEmployee->id)->count() === 2
            && $replacement !== null
            && $replacement->replacedException?->employee_id === $historyEmployee->id
            && $pwaEmployee->user_id === $pwaAccount->id;

        if (! $valid) {
            throw new RuntimeException('Fixture UAT berubah atau parsial; seeder tidak akan memperbaiki atau menghidupkan ulang data.');
        }
    }

    /** @param array<string, mixed> $expected */
    private function assertModelMatches(?Model $model, array $expected, string $label): void
    {
        if ($model === null) {
            throw new RuntimeException("Fixture UAT parsial: {$label} tidak ditemukan.");
        }

        foreach ($expected as $attribute => $expectedValue) {
            $actualValue = $model->getAttribute($attribute);

            if ($actualValue instanceof BackedEnum) {
                $actualValue = $actualValue->value;
            }

            if ($actualValue instanceof CarbonInterface) {
                $actualValue = $actualValue->toDateString();
            }

            if ($expectedValue instanceof BackedEnum) {
                $expectedValue = $expectedValue->value;
            }

            if (is_bool($expectedValue)) {
                $actualValue = (bool) $actualValue;
            }

            if ($actualValue !== $expectedValue) {
                throw new RuntimeException("Fixture UAT berubah: {$label} tidak sesuai definisi aman.");
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function users(): array
    {
        return [
            [
                'name' => '[UAT] Super Admin',
                'email' => 'uat.super-admin@example.test',
                'role' => User::ROLE_SUPER_ADMIN,
                'school_level' => null,
                'is_active' => true,
                'position' => 'UAT Security Tester',
            ],
            [
                'name' => '[UAT] Admin Kepegawaian',
                'email' => 'uat.admin-kepegawaian@example.test',
                'role' => User::ROLE_ADMIN_KEPEGAWAIAN,
                'school_level' => null,
                'is_active' => true,
                'position' => 'UAT Employee Administrator',
            ],
            [
                'name' => '[UAT] Unauthorized Admin',
                'email' => 'uat.unauthorized-admin@example.test',
                'role' => User::ROLE_ADMIN,
                'school_level' => null,
                'is_active' => true,
                'position' => 'UAT Unauthorized Actor',
            ],
            [
                'name' => '[UAT] PWA Employee Account',
                'email' => 'uat.pwa-employee@example.test',
                'role' => User::ROLE_EMPLOYEE,
                'school_level' => null,
                'is_active' => true,
                'position' => null,
            ],
        ];
    }

    /** @return array<string, array{name: string, is_active: bool}> */
    private function schoolUnits(): array
    {
        return [
            'TK' => ['name' => 'TK', 'is_active' => true],
            'SD' => ['name' => 'SD', 'is_active' => true],
            'SMP' => ['name' => 'SMP', 'is_active' => true],
            'SMA' => ['name' => 'SMA', 'is_active' => true],
            'YAYASAN' => ['name' => 'Yayasan', 'is_active' => true],
            'DAYCARE' => ['name' => 'Daycare', 'is_active' => true],
        ];
    }

    /** @return array<string, array{name: string, schedule_mode: AttendanceScheduleMode, is_attendance_required: bool, is_active: bool}> */
    private function attendanceGroups(): array
    {
        return [
            'guru' => ['name' => 'Guru', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => true, 'is_active' => true],
            'tu' => ['name' => 'TU', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => true, 'is_active' => true],
            'direktorat' => ['name' => 'Direktorat', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => true, 'is_active' => true],
            'ob' => ['name' => 'OB', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => true, 'is_active' => true],
            'satpam' => ['name' => 'Satpam', 'schedule_mode' => AttendanceScheduleMode::Shift, 'is_attendance_required' => true, 'is_active' => true],
            'non_attendance' => ['name' => 'Tidak Wajib Absensi', 'schedule_mode' => AttendanceScheduleMode::Regular, 'is_attendance_required' => false, 'is_active' => true],
        ];
    }

    /** @return array<string, array{school_unit_id: null, name: string, start_time: string, end_time: string, ends_next_day: bool, is_active: bool}> */
    private function workShifts(): array
    {
        return [
            'UAT-NORMAL' => ['school_unit_id' => null, 'name' => '[UAT] Shift Normal', 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'ends_next_day' => false, 'is_active' => true],
            'UAT-PAGI' => ['school_unit_id' => null, 'name' => '[UAT] Shift Pagi', 'start_time' => '06:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false, 'is_active' => true],
            'UAT-SORE' => ['school_unit_id' => null, 'name' => '[UAT] Shift Sore', 'start_time' => '12:00:00', 'end_time' => '20:00:00', 'ends_next_day' => false, 'is_active' => true],
            'UAT-MALAM' => ['school_unit_id' => null, 'name' => '[UAT] Shift Malam', 'start_time' => '20:00:00', 'end_time' => '05:00:00', 'ends_next_day' => true, 'is_active' => true],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function employees(int $pwaAccountId): array
    {
        $base = [
            'employment_type' => EmploymentType::Staff,
            'position' => 'UAT Fixture',
            'joined_at' => '2025-01-01',
            'ended_at' => null,
            'is_active' => true,
        ];

        return [
            [...$base, 'user_id' => null, 'employee_number' => 'UAT-NO-ACCOUNT-001', 'name' => '[UAT] Pegawai Tanpa Akun'],
            [...$base, 'user_id' => $pwaAccountId, 'employee_number' => 'UAT-PWA-001', 'name' => '[UAT] Pegawai PWA'],
            [...$base, 'user_id' => null, 'employee_number' => '001234567', 'name' => '[UAT] Pegawai Leading Zero'],
            [...$base, 'user_id' => null, 'employee_number' => 'UAT-HISTORY-001', 'name' => '[UAT] Pegawai Dengan Riwayat'],
            [...$base, 'user_id' => null, 'employee_number' => 'UAT-COMPARE-001', 'name' => '[UAT] Pegawai Pembanding'],
            [...$base, 'user_id' => null, 'employee_number' => 'UAT-INACTIVE-001', 'name' => '[UAT] Pegawai Nonaktif', 'is_active' => false],
        ];
    }
}
