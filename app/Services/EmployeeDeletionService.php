<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

class EmployeeDeletionService
{
    public const ATTENDANCE_HISTORY_DELETION_MESSAGE = 'Pegawai memiliki riwayat absensi dan tidak dapat dihapus permanen. Silakan nonaktifkan pegawai.';

    public const PAYROLL_HISTORY_DELETION_MESSAGE = 'Pegawai memiliki riwayat penggajian dan tidak dapat dihapus permanen. Silakan nonaktifkan pegawai.';

    public function __construct(private readonly EmployeeAccountService $accountService) {}

    /** @var array<string, array{table: string, foreign_key: string, on_delete: string}> */
    private const BLOCKING_ACCOUNT_DEPENDENCIES = [
        'payments_created' => ['table' => 'payments', 'foreign_key' => 'created_by', 'on_delete' => 'RESTRICT'],
        'attendance_group_work_schedules_created' => ['table' => 'attendance_group_work_schedules', 'foreign_key' => 'created_by', 'on_delete' => 'RESTRICT'],
        'attendance_group_date_rules_created' => ['table' => 'attendance_group_date_rules', 'foreign_key' => 'created_by', 'on_delete' => 'RESTRICT'],
    ];

    /** @var array<string, array{table: string, foreign_key: string, on_delete: string}> */
    private const AUDIT_ACCOUNT_DEPENDENCIES = [
        'payments_cancelled' => ['table' => 'payments', 'foreign_key' => 'cancelled_by', 'on_delete' => 'SET NULL'],
        'bill_adjustments_created' => ['table' => 'bill_adjustments', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'student_bills_updated' => ['table' => 'student_bills', 'foreign_key' => 'updated_by', 'on_delete' => 'SET NULL'],
        'prospective_student_bills_created' => ['table' => 'prospective_student_bills', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'class_promotion_rule_logs_changed' => ['table' => 'class_promotion_rule_logs', 'foreign_key' => 'changed_by', 'on_delete' => 'SET NULL'],
        'daycare_payments_created' => ['table' => 'daycare_payments', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'prospective_students_created' => ['table' => 'prospective_students', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'prospective_student_payments_created' => ['table' => 'prospective_student_payments', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'prospective_student_payments_cancelled' => ['table' => 'prospective_student_payments', 'foreign_key' => 'cancelled_by', 'on_delete' => 'SET NULL'],
        'ppdb_documents_uploaded' => ['table' => 'ppdb_documents', 'foreign_key' => 'uploaded_by', 'on_delete' => 'SET NULL'],
        'payment_correction_logs_corrected' => ['table' => 'payment_correction_logs', 'foreign_key' => 'corrected_by', 'on_delete' => 'SET NULL'],
        'jemputan_driver_salary_allocations_created' => ['table' => 'jemputan_driver_salary_allocations', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'jemputan_driver_salary_allocations_updated' => ['table' => 'jemputan_driver_salary_allocations', 'foreign_key' => 'updated_by', 'on_delete' => 'SET NULL'],
        'jemputan_driver_deduction_rates_created' => ['table' => 'jemputan_driver_deduction_rates', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'work_shifts_created' => ['table' => 'work_shifts', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'schedule_templates_created' => ['table' => 'schedule_templates', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'schedule_templates_updated' => ['table' => 'schedule_templates', 'foreign_key' => 'updated_by', 'on_delete' => 'SET NULL'],
        'employee_work_schedules_created' => ['table' => 'employee_work_schedules', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'employee_work_schedules_ended' => ['table' => 'employee_work_schedules', 'foreign_key' => 'ended_by', 'on_delete' => 'SET NULL'],
        'employee_work_schedules_cancelled' => ['table' => 'employee_work_schedules', 'foreign_key' => 'cancelled_by', 'on_delete' => 'SET NULL'],
        'schedule_exceptions_created' => ['table' => 'schedule_exceptions', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'schedule_exceptions_voided' => ['table' => 'schedule_exceptions', 'foreign_key' => 'voided_by', 'on_delete' => 'SET NULL'],
        'employee_attendance_group_assignments_created' => ['table' => 'employee_attendance_group_assignments', 'foreign_key' => 'created_by', 'on_delete' => 'SET NULL'],
        'attendance_group_work_schedules_ended' => ['table' => 'attendance_group_work_schedules', 'foreign_key' => 'ended_by', 'on_delete' => 'SET NULL'],
        'attendance_group_work_schedules_cancelled' => ['table' => 'attendance_group_work_schedules', 'foreign_key' => 'cancelled_by', 'on_delete' => 'SET NULL'],
        'attendance_group_date_rules_voided' => ['table' => 'attendance_group_date_rules', 'foreign_key' => 'voided_by', 'on_delete' => 'SET NULL'],
    ];

    /**
     * @return array{
     *     employee: array{id: int, name: string, employee_number: string, is_active: bool},
     *     owned_data: array<string, array{table: string, foreign_key: string, on_delete: string, classification: string, count: int}>,
     *     historical_audit_data: array<string, array{table: string, foreign_key: string, on_delete: string, classification: string, count: int, external_count: int}>,
     *     account_data: array{linked: bool, ownership: ?string, safe_to_delete: bool, ownership_reason: string, session_count: int, password_reset_token_count: int, has_remember_token: bool, blocking_dependency_count: int, blocking_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>, audit_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>},
     *     attendance_history: array{count: int, blocks_deletion: bool, message: string},
     *     payroll_history: array{count: int, blocks_deletion: bool, message: string},
     *     shared_data: array<string, array{table: string, classification: string, referenced_count: int, action: string}>,
     *     owned_row_count: int
     * }
     */
    public function preview(Employee $employee, User $actor): array
    {
        Gate::forUser($actor)->authorize('forceDelete', $employee);

        $employee = Employee::query()->with('user')->findOrFail($employee->id);

        return $this->buildImpact($employee);
    }

    /**
     * @return array{
     *     status: string,
     *     employee_id: int,
     *     deleted: array{employee: int, unit_assignments: int, attendance_group_assignments: int, work_schedules: int, schedule_exceptions: int, payroll_components: int, bank_accounts: int},
     *     account: array{linked: bool, ownership: ?string, user_deleted: bool, action: string, sessions_revoked: int, password_reset_tokens_revoked: int},
     *     shared_data_preserved: bool
     * }
     */
    public function delete(Employee $employee, User $actor, string $expectedEmployeeNumber): array
    {
        Gate::forUser($actor)->authorize('forceDelete', $employee);

        return DB::transaction(function () use ($employee, $actor, $expectedEmployeeNumber): array {
            $lockedActor = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->firstOrFail();
            Gate::forUser($lockedActor)->authorize('forceDelete', $employee);

            $lockedEmployee = Employee::query()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->first();

            if ($lockedEmployee === null) {
                return $this->alreadyDeletedResult($employee->id);
            }

            Gate::forUser($lockedActor)->authorize('forceDelete', $lockedEmployee);

            if ($lockedEmployee->employee_number !== $expectedEmployeeNumber) {
                throw ValidationException::withMessages([
                    'employee' => 'Data NIP pegawai telah berubah. Silakan buka ulang konfirmasi penghapusan.',
                ]);
            }

            $this->lockAndRejectPayrollHistory($lockedEmployee->id);
            $this->lockAndRejectAttendanceHistory($lockedEmployee->id);

            $lockedAccount = $this->lockAndValidateAccount($lockedEmployee);

            if ($lockedAccount !== null) {
                try {
                    $this->accountService->ensureTargetedSessionRevocationIsSupported();
                } catch (RuntimeException) {
                    throw ValidationException::withMessages([
                        'employee' => 'Penghapusan diblokir karena session akun tidak dapat dicabut secara atomic.',
                    ]);
                }
            }

            $lockedDependencies = $this->lockOwnedDependencies($lockedEmployee->id);
            $externalExceptionReferences = $this->lockExternalExceptionReferences(
                $lockedEmployee->id,
                $lockedDependencies['schedule_exceptions']->pluck('id'),
            );

            if ($externalExceptionReferences->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'employee' => 'Penghapusan diblokir karena schedule exception pegawai lain mereferensikan histori pegawai ini.',
                ]);
            }

            $lockedEmployee->setRelation('user', $lockedAccount);
            $impact = $this->buildImpact($lockedEmployee);
            $accountResult = $this->secureLinkedAccount($lockedEmployee, $lockedAccount);
            $deleted = [
                'employee' => 0,
                'unit_assignments' => $this->deleteLockedRows('employee_units', $lockedDependencies['unit_assignments']),
                'attendance_group_assignments' => $this->deleteLockedRows('employee_attendance_group_assignments', $lockedDependencies['attendance_group_assignments']),
                'work_schedules' => $this->deleteLockedRows('employee_work_schedules', $lockedDependencies['work_schedules']),
                'schedule_exceptions' => $this->deleteScheduleExceptions($lockedDependencies['schedule_exceptions']),
                'payroll_components' => $this->deleteLockedRows('employee_payroll_components', $lockedDependencies['payroll_components']),
                'bank_accounts' => $this->deleteLockedRows('employee_bank_accounts', $lockedDependencies['bank_accounts']),
            ];

            foreach (['unit_assignments', 'attendance_group_assignments', 'work_schedules', 'schedule_exceptions', 'payroll_components', 'bank_accounts'] as $key) {
                if ($deleted[$key] !== $impact['owned_data'][$key]['count']) {
                    throw new RuntimeException("Jumlah {$key} yang dihapus tidak sesuai impact terbaru.");
                }
            }

            if (! $lockedEmployee->delete()) {
                throw new RuntimeException('Employee gagal dihapus secara permanen.');
            }

            $deleted['employee'] = 1;

            return [
                'status' => 'deleted',
                'employee_id' => $employee->id,
                'deleted' => $deleted,
                'account' => $accountResult,
                'shared_data_preserved' => true,
            ];
        }, attempts: 3);
    }

    /**
     * @return array{
     *     employee: array{id: int, name: string, employee_number: string, is_active: bool},
     *     owned_data: array<string, array{table: string, foreign_key: string, on_delete: string, classification: string, count: int}>,
     *     historical_audit_data: array<string, array{table: string, foreign_key: string, on_delete: string, classification: string, count: int, external_count: int}>,
     *     account_data: array{linked: bool, ownership: ?string, safe_to_delete: bool, ownership_reason: string, session_count: int, password_reset_token_count: int, has_remember_token: bool, blocking_dependency_count: int, blocking_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>, audit_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>},
     *     attendance_history: array{count: int, blocks_deletion: bool, message: string},
     *     payroll_history: array{count: int, blocks_deletion: bool, message: string},
     *     shared_data: array<string, array{table: string, classification: string, referenced_count: int, action: string}>,
     *     owned_row_count: int
     * }
     */
    private function buildImpact(Employee $employee): array
    {
        $ownedData = $this->ownedData($employee);
        $exceptionIds = DB::table('schedule_exceptions')
            ->where('employee_id', $employee->id)
            ->pluck('id');

        return [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'employee_number' => $employee->employee_number,
                'is_active' => $employee->is_active,
            ],
            'owned_data' => $ownedData,
            'historical_audit_data' => [
                'schedule_exception_replacements' => [
                    'table' => 'schedule_exceptions',
                    'foreign_key' => 'replaces_exception_id',
                    'on_delete' => 'RESTRICT',
                    'classification' => 'HISTORICAL_AUDIT',
                    'count' => $exceptionIds->isEmpty()
                        ? 0
                        : DB::table('schedule_exceptions')->whereIn('replaces_exception_id', $exceptionIds)->count(),
                    'external_count' => $exceptionIds->isEmpty()
                        ? 0
                        : DB::table('schedule_exceptions')
                            ->whereIn('replaces_exception_id', $exceptionIds)
                            ->where('employee_id', '!=', $employee->id)
                            ->count(),
                ],
            ],
            'account_data' => $this->accountData($employee->user),
            'attendance_history' => $this->attendanceHistory($employee->id),
            'payroll_history' => $this->payrollHistory($employee->id),
            'shared_data' => $this->sharedData($employee),
            'owned_row_count' => collect($ownedData)->sum('count'),
        ];
    }

    private function lockAndRejectPayrollHistory(int $employeeId): void
    {
        $payrollHistory = DB::table('payrolls')
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        if ($payrollHistory->isNotEmpty()) {
            throw ValidationException::withMessages([
                'employee' => self::PAYROLL_HISTORY_DELETION_MESSAGE,
            ]);
        }
    }

    /** @return array{count: int, blocks_deletion: bool, message: string} */
    private function payrollHistory(int $employeeId): array
    {
        $count = DB::table('payrolls')
            ->where('employee_id', $employeeId)
            ->count();

        return [
            'count' => $count,
            'blocks_deletion' => $count > 0,
            'message' => self::PAYROLL_HISTORY_DELETION_MESSAGE,
        ];
    }

    private function lockAndRejectAttendanceHistory(int $employeeId): void
    {
        $attendanceHistory = DB::table('employee_attendances')
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        if ($attendanceHistory->isNotEmpty()) {
            throw ValidationException::withMessages([
                'employee' => self::ATTENDANCE_HISTORY_DELETION_MESSAGE,
            ]);
        }
    }

    /** @return array{count: int, blocks_deletion: bool, message: string} */
    private function attendanceHistory(int $employeeId): array
    {
        $count = DB::table('employee_attendances')
            ->where('employee_id', $employeeId)
            ->count();

        return [
            'count' => $count,
            'blocks_deletion' => $count > 0,
            'message' => self::ATTENDANCE_HISTORY_DELETION_MESSAGE,
        ];
    }

    private function lockAndValidateAccount(Employee $employee): ?User
    {
        if ($employee->user_id === null) {
            return null;
        }

        $account = User::query()
            ->whereKey($employee->user_id)
            ->lockForUpdate()
            ->first();

        if (! $account instanceof User || ! $account->isEmployee()) {
            throw ValidationException::withMessages([
                'employee' => 'Penghapusan diblokir karena akun terhubung tidak dapat dibuktikan sebagai akun employee yang aman dinonaktifkan.',
            ]);
        }

        $otherLinkedEmployees = Employee::query()
            ->where('user_id', $account->id)
            ->whereKeyNot($employee->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        if ($otherLinkedEmployees->isNotEmpty()) {
            throw ValidationException::withMessages([
                'employee' => 'Penghapusan diblokir karena akun masih digunakan oleh data pegawai lain.',
            ]);
        }

        return $account;
    }

    /** @return array{unit_assignments: Collection<int, stdClass>, attendance_group_assignments: Collection<int, stdClass>, work_schedules: Collection<int, stdClass>, schedule_exceptions: Collection<int, stdClass>, payroll_components: Collection<int, stdClass>, bank_accounts: Collection<int, stdClass>} */
    private function lockOwnedDependencies(int $employeeId): array
    {
        return [
            'unit_assignments' => $this->lockRows('employee_units', $employeeId),
            'attendance_group_assignments' => $this->lockRows('employee_attendance_group_assignments', $employeeId),
            'work_schedules' => $this->lockRows('employee_work_schedules', $employeeId),
            'schedule_exceptions' => DB::table('schedule_exceptions')
                ->where('employee_id', $employeeId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'replaces_exception_id']),
            'payroll_components' => $this->lockRows('employee_payroll_components', $employeeId),
            'bank_accounts' => $this->lockRows('employee_bank_accounts', $employeeId),
        ];
    }

    /** @return Collection<int, stdClass> */
    private function lockRows(string $table, int $employeeId): Collection
    {
        return DB::table($table)
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /** @param Collection<int, int> $exceptionIds
     * @return Collection<int, stdClass>
     */
    private function lockExternalExceptionReferences(int $employeeId, Collection $exceptionIds): Collection
    {
        if ($exceptionIds->isEmpty()) {
            return collect();
        }

        return DB::table('schedule_exceptions')
            ->whereIn('replaces_exception_id', $exceptionIds->all())
            ->where('employee_id', '!=', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * @return array{linked: bool, ownership: ?string, user_deleted: bool, action: string, sessions_revoked: int, password_reset_tokens_revoked: int}
     */
    private function secureLinkedAccount(Employee $employee, ?User $account): array
    {
        if ($account === null) {
            return [
                'linked' => false,
                'ownership' => null,
                'user_deleted' => false,
                'action' => 'NONE',
                'sessions_revoked' => 0,
                'password_reset_tokens_revoked' => 0,
            ];
        }

        $sessionsRevoked = $this->accountService->revokeSessions($account);
        $passwordResetTokensRevoked = DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
            ->where('email', $account->email)
            ->delete();
        $account->is_active = false;
        $account->setRememberToken(Str::random(60));
        $account->save();
        $employee->user_id = null;
        $employee->save();

        return [
            'linked' => true,
            'ownership' => 'UNKNOWN',
            'user_deleted' => false,
            'action' => 'DEACTIVATED_AND_UNLINKED',
            'sessions_revoked' => $sessionsRevoked,
            'password_reset_tokens_revoked' => $passwordResetTokensRevoked,
        ];
    }

    /** @param Collection<int, stdClass> $rows */
    private function deleteLockedRows(string $table, Collection $rows): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        return DB::table($table)->whereIn('id', $rows->pluck('id')->all())->delete();
    }

    /**
     * ScheduleException intentionally rejects ordinary model deletion. This
     * controlled path deletes only locked target-owned IDs after external
     * references have been rejected, processing children before their parents.
     *
     * @param  Collection<int, stdClass>  $exceptions
     */
    private function deleteScheduleExceptions(Collection $exceptions): int
    {
        $remaining = $exceptions->keyBy('id');
        $deleted = 0;

        while ($remaining->isNotEmpty()) {
            $referencedParentIds = $remaining
                ->pluck('replaces_exception_id')
                ->filter(fn (mixed $id): bool => is_int($id) && $remaining->has($id))
                ->unique();
            $leafIds = $remaining->keys()
                ->reject(fn (int $id): bool => $referencedParentIds->contains($id))
                ->values();

            if ($leafIds->isEmpty()) {
                throw new RuntimeException('Dependency schedule exception membentuk siklus dan tidak aman dihapus.');
            }

            $deleted += DB::table('schedule_exceptions')->whereIn('id', $leafIds->all())->delete();
            $remaining->forget($leafIds->all());
        }

        return $deleted;
    }

    /**
     * @return array{
     *     status: string,
     *     employee_id: int,
     *     deleted: array{employee: int, unit_assignments: int, attendance_group_assignments: int, work_schedules: int, schedule_exceptions: int, payroll_components: int, bank_accounts: int},
     *     account: array{linked: bool, ownership: ?string, user_deleted: bool, action: string, sessions_revoked: int, password_reset_tokens_revoked: int},
     *     shared_data_preserved: bool
     * }
     */
    private function alreadyDeletedResult(int $employeeId): array
    {
        return [
            'status' => 'already_deleted',
            'employee_id' => $employeeId,
            'deleted' => [
                'employee' => 0,
                'unit_assignments' => 0,
                'attendance_group_assignments' => 0,
                'work_schedules' => 0,
                'schedule_exceptions' => 0,
                'payroll_components' => 0,
                'bank_accounts' => 0,
            ],
            'account' => [
                'linked' => false,
                'ownership' => null,
                'user_deleted' => false,
                'action' => 'NONE',
                'sessions_revoked' => 0,
                'password_reset_tokens_revoked' => 0,
            ],
            'shared_data_preserved' => true,
        ];
    }

    /** @return array<string, array{table: string, foreign_key: string, on_delete: string, classification: string, count: int}> */
    private function ownedData(Employee $employee): array
    {
        return [
            'unit_assignments' => $this->ownedDependency('employee_units', $employee->id),
            'attendance_group_assignments' => $this->ownedDependency('employee_attendance_group_assignments', $employee->id),
            'work_schedules' => $this->ownedDependency('employee_work_schedules', $employee->id),
            'schedule_exceptions' => $this->ownedDependency('schedule_exceptions', $employee->id),
            'payroll_components' => $this->ownedDependency('employee_payroll_components', $employee->id),
            'bank_accounts' => $this->ownedDependency('employee_bank_accounts', $employee->id),
        ];
    }

    /** @return array{table: string, foreign_key: string, on_delete: string, classification: string, count: int} */
    private function ownedDependency(string $table, int $employeeId): array
    {
        return [
            'table' => $table,
            'foreign_key' => 'employee_id',
            'on_delete' => 'RESTRICT',
            'classification' => 'OWNED',
            'count' => DB::table($table)->where('employee_id', $employeeId)->count(),
        ];
    }

    /**
     * @return array{linked: bool, ownership: ?string, safe_to_delete: bool, ownership_reason: string, session_count: int, password_reset_token_count: int, has_remember_token: bool, blocking_dependency_count: int, blocking_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>, audit_dependencies: list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>}
     */
    private function accountData(?User $account): array
    {
        if ($account === null) {
            return [
                'linked' => false,
                'ownership' => null,
                'safe_to_delete' => false,
                'ownership_reason' => 'Pegawai tidak memiliki akun login terhubung.',
                'session_count' => 0,
                'password_reset_token_count' => 0,
                'has_remember_token' => false,
                'blocking_dependency_count' => 0,
                'blocking_dependencies' => [],
                'audit_dependencies' => [],
            ];
        }

        $blockingDependencies = $this->accountDependencies($account->id, self::BLOCKING_ACCOUNT_DEPENDENCIES);

        return [
            'linked' => true,
            'ownership' => 'UNKNOWN',
            'safe_to_delete' => false,
            'ownership_reason' => 'Schema belum memiliki marker provenance akun yang dapat dipercaya.',
            'session_count' => DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $account->id)
                ->count(),
            'password_reset_token_count' => DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
                ->where('email', $account->email)
                ->count(),
            'has_remember_token' => filled($account->getRememberToken()),
            'blocking_dependency_count' => collect($blockingDependencies)->sum('count'),
            'blocking_dependencies' => $blockingDependencies,
            'audit_dependencies' => $this->accountDependencies($account->id, self::AUDIT_ACCOUNT_DEPENDENCIES),
        ];
    }

    /**
     * @param  array<string, array{table: string, foreign_key: string, on_delete: string}>  $definitions
     * @return list<array{key: string, table: string, foreign_key: string, on_delete: string, count: int}>
     */
    private function accountDependencies(int $accountId, array $definitions): array
    {
        return array_values(collect($definitions)
            ->map(fn (array $definition, string $key): array => [
                'key' => $key,
                ...$definition,
                'count' => DB::table($definition['table'])
                    ->where($definition['foreign_key'], $accountId)
                    ->count(),
            ])
            ->values()
            ->all());
    }

    /** @return array<string, array{table: string, classification: string, referenced_count: int, action: string}> */
    private function sharedData(Employee $employee): array
    {
        $schoolUnitIds = DB::table('employee_units')
            ->where('employee_id', $employee->id)
            ->pluck('school_unit_id')
            ->merge(DB::table('employee_work_schedules')->where('employee_id', $employee->id)->pluck('school_unit_id'))
            ->merge(DB::table('schedule_exceptions')->where('employee_id', $employee->id)->pluck('school_unit_id'))
            ->filter()
            ->unique();
        $workShiftIds = DB::table('employee_work_schedules')
            ->where('employee_id', $employee->id)
            ->pluck('work_shift_id')
            ->merge(DB::table('schedule_exceptions')->where('employee_id', $employee->id)->pluck('work_shift_id'))
            ->filter()
            ->unique();
        $attendanceGroupIds = DB::table('employee_attendance_group_assignments')
            ->where('employee_id', $employee->id)
            ->pluck('attendance_group_id')
            ->unique();

        return [
            'school_units' => $this->sharedDependency('school_units', $schoolUnitIds->count()),
            'work_shifts' => $this->sharedDependency('work_shifts', $workShiftIds->count()),
            'attendance_groups' => $this->sharedDependency('attendance_groups', $attendanceGroupIds->count()),
            'schedule_templates' => $this->sharedDependency('schedule_templates', 0),
            'attendance_group_work_schedules' => $this->sharedDependency('attendance_group_work_schedules', 0),
            'attendance_group_date_rules' => $this->sharedDependency('attendance_group_date_rules', 0),
        ];
    }

    /** @return array{table: string, classification: string, referenced_count: int, action: string} */
    private function sharedDependency(string $table, int $referencedCount): array
    {
        return [
            'table' => $table,
            'classification' => 'SHARED',
            'referenced_count' => $referencedCount,
            'action' => 'PRESERVE',
        ];
    }
}
