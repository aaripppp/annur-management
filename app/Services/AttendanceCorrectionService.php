<?php

namespace App\Services;

use App\Enums\AdministrativeAttendanceStatus;
use App\Models\Employee;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\User;
use App\Support\AttendanceRecapPeriod;
use App\Support\ResolvedAttendanceSessionTarget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ValueError;

class AttendanceCorrectionService
{
    public const ABILITY = 'manage-attendance-corrections';

    public const MAX_REASON_LENGTH = 1000;

    public function __construct(private readonly AttendanceSessionTargetResolver $targetResolver) {}

    public function saveSessionCorrection(
        ?User $editor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
        string $occurrenceKey,
        AdministrativeAttendanceStatus|string $administrativeStatus,
        ?string $reason,
        ?string $expectedDecisionToken = null,
    ): EmployeeAttendanceSessionCorrection {
        $authorizedEditor = $this->authorizedEditor($editor);
        $date = $this->workDate($workDate);
        $normalizedOccurrenceKey = $this->occurrenceKey($occurrenceKey);
        $status = $this->status($administrativeStatus);
        $normalizedReason = $this->reason($reason);

        return DB::transaction(function () use (
            $authorizedEditor,
            $employee,
            $date,
            $normalizedOccurrenceKey,
            $status,
            $normalizedReason,
            $expectedDecisionToken,
        ): EmployeeAttendanceSessionCorrection {
            $lockedEmployee = $this->lockedEmployee($employee);
            $resolvedTarget = $this->resolvedTarget($lockedEmployee, $date, $normalizedOccurrenceKey);
            $existing = EmployeeAttendanceSessionCorrection::query()
                ->where('employee_id', $lockedEmployee->id)
                ->where('occurrence_key', $normalizedOccurrenceKey)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                $this->assertCreateTokenIsEmpty($expectedDecisionToken);

                return EmployeeAttendanceSessionCorrection::query()->create([
                    ...$this->sessionIdentityAndSnapshot($resolvedTarget),
                    'administrative_status' => $status,
                    'reason' => $normalizedReason,
                    'updated_by' => $authorizedEditor->id,
                ]);
            }

            $this->assertExistingSessionMatchesTarget($existing, $resolvedTarget);

            if ($this->isIdempotentSessionSubmit($existing, $status, $normalizedReason, $authorizedEditor)) {
                return $existing;
            }

            $this->assertCurrentDecisionToken($existing, $expectedDecisionToken);
            $existing->update([
                'administrative_status' => $status,
                'reason' => $normalizedReason,
                'updated_by' => $authorizedEditor->id,
            ]);

            return $existing->fresh();
        }, attempts: 3);
    }

    public function saveDailyDecision(
        ?User $editor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
        AdministrativeAttendanceStatus|string $administrativeStatus,
        ?string $reason,
        ?string $expectedDecisionToken = null,
    ): EmployeeAttendanceDailyDecision {
        $authorizedEditor = $this->authorizedEditor($editor);
        $date = $this->workDate($workDate);
        $status = $this->status($administrativeStatus);
        $normalizedReason = $this->reason($reason);

        return DB::transaction(function () use (
            $authorizedEditor,
            $employee,
            $date,
            $status,
            $normalizedReason,
            $expectedDecisionToken,
        ): EmployeeAttendanceDailyDecision {
            $lockedEmployee = $this->lockedEmployee($employee);
            $existing = EmployeeAttendanceDailyDecision::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereDate('work_date', $date->toDateString())
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                $this->assertCreateTokenIsEmpty($expectedDecisionToken);

                return EmployeeAttendanceDailyDecision::query()->create([
                    'employee_id' => $lockedEmployee->id,
                    'work_date' => $date->toDateString(),
                    'administrative_status' => $status,
                    'reason' => $normalizedReason,
                    'updated_by' => $authorizedEditor->id,
                ]);
            }

            if ($this->isIdempotentDailySubmit($existing, $status, $normalizedReason, $authorizedEditor)) {
                return $existing;
            }

            $this->assertCurrentDecisionToken($existing, $expectedDecisionToken);
            $existing->update([
                'administrative_status' => $status,
                'reason' => $normalizedReason,
                'updated_by' => $authorizedEditor->id,
            ]);

            return $existing->fresh();
        }, attempts: 3);
    }

    public function sessionCorrection(
        ?User $actor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
        string $occurrenceKey,
    ): ?EmployeeAttendanceSessionCorrection {
        $this->authorizedEditor($actor);
        $resolvedEmployee = $this->employee($employee);
        $date = $this->workDate($workDate);
        $normalizedOccurrenceKey = $this->occurrenceKey($occurrenceKey);

        return EmployeeAttendanceSessionCorrection::query()
            ->where('employee_id', $resolvedEmployee->id)
            ->whereDate('work_date', $date->toDateString())
            ->where('occurrence_key', $normalizedOccurrenceKey)
            ->first();
    }

    public function dailyDecision(
        ?User $actor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
    ): ?EmployeeAttendanceDailyDecision {
        $this->authorizedEditor($actor);
        $resolvedEmployee = $this->employee($employee);
        $date = $this->workDate($workDate);

        return EmployeeAttendanceDailyDecision::query()
            ->where('employee_id', $resolvedEmployee->id)
            ->whereDate('work_date', $date->toDateString())
            ->first();
    }

    public function cancelSessionCorrection(
        ?User $editor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
        string $occurrenceKey,
        ?string $expectedDecisionToken,
    ): bool {
        $this->authorizedEditor($editor);
        $date = $this->workDate($workDate);
        $normalizedOccurrenceKey = $this->occurrenceKey($occurrenceKey);

        return DB::transaction(function () use (
            $employee,
            $date,
            $normalizedOccurrenceKey,
            $expectedDecisionToken,
        ): bool {
            $lockedEmployee = $this->lockedEmployee($employee);
            $correction = EmployeeAttendanceSessionCorrection::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereDate('work_date', $date->toDateString())
                ->where('occurrence_key', $normalizedOccurrenceKey)
                ->lockForUpdate()
                ->first();

            if ($correction === null) {
                return false;
            }

            $this->assertCurrentDecisionToken($correction, $expectedDecisionToken);

            return (bool) $correction->delete();
        }, attempts: 3);
    }

    public function cancelDailyDecision(
        ?User $editor,
        Employee|int $employee,
        CarbonInterface|string $workDate,
        ?string $expectedDecisionToken,
    ): bool {
        $this->authorizedEditor($editor);
        $date = $this->workDate($workDate);

        return DB::transaction(function () use ($employee, $date, $expectedDecisionToken): bool {
            $lockedEmployee = $this->lockedEmployee($employee);
            $decision = EmployeeAttendanceDailyDecision::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereDate('work_date', $date->toDateString())
                ->lockForUpdate()
                ->first();

            if ($decision === null) {
                return false;
            }

            $this->assertCurrentDecisionToken($decision, $expectedDecisionToken);

            return (bool) $decision->delete();
        }, attempts: 3);
    }

    public function decisionToken(
        EmployeeAttendanceSessionCorrection|EmployeeAttendanceDailyDecision $decision,
    ): string {
        $freshDecision = $decision->exists ? $decision->fresh() : null;

        if (! $freshDecision instanceof Model) {
            throw ValidationException::withMessages([
                'expected_decision_token' => 'Keputusan administratif tidak lagi tersedia.',
            ]);
        }

        $fields = $freshDecision instanceof EmployeeAttendanceSessionCorrection
            ? [
                'id', 'employee_id', 'work_date', 'occurrence_key', 'employee_attendance_id',
                'attendance_source', 'work_shift_id', 'target_origin', 'administrative_status',
                'reason', 'work_shift_code', 'work_shift_name', 'school_unit_id',
                'school_unit_code', 'school_unit_name', 'scheduled_start_at', 'scheduled_end_at',
                'updated_by', 'updated_at',
            ]
            : [
                'id', 'employee_id', 'work_date', 'administrative_status', 'reason',
                'updated_by', 'updated_at',
            ];

        return hash('sha256', json_encode([
            'model' => $freshDecision::class,
            'attributes' => collect($fields)
                ->mapWithKeys(fn (string $field): array => [$field => $freshDecision->getRawOriginal($field)])
                ->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function authorizedEditor(?User $editor): User
    {
        if (! $editor instanceof User) {
            throw new AuthorizationException('Autentikasi diperlukan untuk mengelola koreksi absensi.');
        }

        $persistedEditor = User::query()->find($editor->id);

        if (! $persistedEditor instanceof User) {
            throw ValidationException::withMessages([
                'editor' => 'Editor koreksi tidak tersedia.',
            ]);
        }

        Gate::forUser($persistedEditor)->authorize(self::ABILITY);

        return $persistedEditor;
    }

    private function employee(Employee|int $employee): Employee
    {
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;
        $resolvedEmployee = Employee::query()->find($employeeId);

        if (! $resolvedEmployee instanceof Employee) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pegawai target koreksi tidak tersedia.',
            ]);
        }

        return $resolvedEmployee;
    }

    private function lockedEmployee(Employee|int $employee): Employee
    {
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;
        $resolvedEmployee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();

        if (! $resolvedEmployee instanceof Employee) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pegawai target koreksi tidak tersedia.',
            ]);
        }

        return $resolvedEmployee;
    }

    private function workDate(CarbonInterface|string $workDate): CarbonImmutable
    {
        if ($workDate instanceof CarbonInterface) {
            return CarbonImmutable::instance($workDate)
                ->setTimezone(AttendanceRecapPeriod::TIMEZONE)
                ->startOfDay();
        }

        $value = trim($workDate);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw ValidationException::withMessages([
                'work_date' => 'Tanggal kerja harus menggunakan format YYYY-MM-DD.',
            ]);
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, AttendanceRecapPeriod::TIMEZONE);
        } catch (ValueError) {
            $date = null;
        }

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([
                'work_date' => 'Tanggal kerja tidak valid.',
            ]);
        }

        return $date;
    }

    private function occurrenceKey(string $occurrenceKey): string
    {
        $normalized = trim($occurrenceKey);

        if ($normalized === '' || Str::length($normalized) > 100) {
            throw ValidationException::withMessages([
                'occurrence_key' => 'Occurrence sesi wajib diisi dan maksimal 100 karakter.',
            ]);
        }

        return $normalized;
    }

    private function status(
        AdministrativeAttendanceStatus|string $administrativeStatus,
    ): AdministrativeAttendanceStatus {
        if ($administrativeStatus instanceof AdministrativeAttendanceStatus) {
            return $administrativeStatus;
        }

        try {
            return AdministrativeAttendanceStatus::from(trim($administrativeStatus));
        } catch (ValueError) {
            throw ValidationException::withMessages([
                'administrative_status' => 'Status administratif tidak valid.',
            ]);
        }
    }

    private function reason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $normalized = trim($reason);

        if ($normalized === '') {
            return null;
        }

        if (Str::length($normalized) > self::MAX_REASON_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan maksimal '.self::MAX_REASON_LENGTH.' karakter.',
            ]);
        }

        return $normalized;
    }

    private function resolvedTarget(
        Employee $employee,
        CarbonImmutable $workDate,
        string $occurrenceKey,
    ): ResolvedAttendanceSessionTarget {
        $resolution = $this->targetResolver->resolve($employee, $workDate);
        $resolvedTarget = collect($resolution->targets)
            ->first(fn (ResolvedAttendanceSessionTarget $candidate): bool => $candidate->target->occurrenceKey === $occurrenceKey);

        if (! $resolvedTarget instanceof ResolvedAttendanceSessionTarget) {
            throw ValidationException::withMessages([
                'occurrence_key' => match ($resolution->state) {
                    'selected_shift_unresolved' => 'Shift yang dipilih pegawai belum memiliki attendance aktual dan tidak dapat dikoreksi per sesi.',
                    'no_schedule' => 'Tidak ada target sesi pada tanggal kerja tersebut.',
                    default => 'Occurrence tidak cocok dengan target sesi pegawai dan tanggal kerja.',
                },
            ]);
        }

        return $resolvedTarget;
    }

    /** @return array<string, mixed> */
    private function sessionIdentityAndSnapshot(ResolvedAttendanceSessionTarget $resolvedTarget): array
    {
        $target = $resolvedTarget->target;

        return [
            'employee_id' => $target->employeeId,
            'work_date' => $target->workDate->toDateString(),
            'occurrence_key' => $target->occurrenceKey,
            'employee_attendance_id' => $target->attendanceId,
            'attendance_source' => $target->attendanceSource,
            'work_shift_id' => $target->workShiftId,
            'target_origin' => $target->targetOrigin,
            'work_shift_code' => $resolvedTarget->workShiftCode,
            'work_shift_name' => $resolvedTarget->workShiftName,
            'school_unit_id' => $resolvedTarget->schoolUnitId,
            'school_unit_code' => $resolvedTarget->schoolUnitCode,
            'school_unit_name' => $resolvedTarget->schoolUnitName,
            'scheduled_start_at' => $resolvedTarget->scheduledStartAt,
            'scheduled_end_at' => $resolvedTarget->scheduledEndAt,
        ];
    }

    private function assertExistingSessionMatchesTarget(
        EmployeeAttendanceSessionCorrection $existing,
        ResolvedAttendanceSessionTarget $resolvedTarget,
    ): void {
        $current = $this->sessionIdentityAndSnapshot($resolvedTarget);
        $matches = (int) $existing->employee_id === $current['employee_id']
            && $existing->work_date->toDateString() === $current['work_date']
            && $existing->occurrence_key === $current['occurrence_key']
            && $existing->employee_attendance_id === $current['employee_attendance_id']
            && $existing->attendance_source === $current['attendance_source']
            && $existing->work_shift_id === $current['work_shift_id']
            && $existing->target_origin === $current['target_origin']
            && $existing->school_unit_id === $current['school_unit_id']
            && $this->sameDateTime($existing->scheduled_start_at, $current['scheduled_start_at'])
            && $this->sameDateTime($existing->scheduled_end_at, $current['scheduled_end_at']);

        if (! $matches) {
            throw ValidationException::withMessages([
                'occurrence_key' => 'Target sesi telah berubah sejak koreksi dibuat. Batalkan koreksi lama sebelum membuat keputusan untuk target baru.',
            ]);
        }
    }

    private function sameDateTime(?CarbonInterface $first, ?CarbonInterface $second): bool
    {
        if ($first === null || $second === null) {
            return $first === null && $second === null;
        }

        return $first->equalTo($second);
    }

    private function isIdempotentSessionSubmit(
        EmployeeAttendanceSessionCorrection $existing,
        AdministrativeAttendanceStatus $status,
        ?string $reason,
        User $editor,
    ): bool {
        return $existing->administrative_status === $status
            && $existing->reason === $reason
            && $existing->updated_by === $editor->id;
    }

    private function isIdempotentDailySubmit(
        EmployeeAttendanceDailyDecision $existing,
        AdministrativeAttendanceStatus $status,
        ?string $reason,
        User $editor,
    ): bool {
        return $existing->administrative_status === $status
            && $existing->reason === $reason
            && $existing->updated_by === $editor->id;
    }

    private function assertCreateTokenIsEmpty(?string $expectedDecisionToken): void
    {
        if ($expectedDecisionToken !== null && trim($expectedDecisionToken) !== '') {
            throw ValidationException::withMessages([
                'expected_decision_token' => 'Keputusan belum tersedia, tetapi token update dikirim.',
            ]);
        }
    }

    private function assertCurrentDecisionToken(
        EmployeeAttendanceSessionCorrection|EmployeeAttendanceDailyDecision $decision,
        ?string $expectedDecisionToken,
    ): void {
        if ($expectedDecisionToken === null || trim($expectedDecisionToken) === '') {
            throw ValidationException::withMessages([
                'expected_decision_token' => 'Token keputusan terbaru wajib dikirim untuk perubahan ini.',
            ]);
        }

        if (! hash_equals($this->decisionToken($decision), trim($expectedDecisionToken))) {
            throw ValidationException::withMessages([
                'expected_decision_token' => 'Keputusan telah berubah. Muat ulang data terbaru sebelum menyimpan.',
            ]);
        }
    }
}
