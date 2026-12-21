<?php

namespace App\Services;

use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeAttendanceGroupService
{
    public function assign(
        int $employeeId,
        int $attendanceGroupId,
        CarbonInterface|string $effectiveFrom,
        int $actorId,
        string $reason,
    ): EmployeeAttendanceGroupAssignment {
        return DB::transaction(function () use (
            $employeeId,
            $attendanceGroupId,
            $effectiveFrom,
            $actorId,
            $reason,
        ): EmployeeAttendanceGroupAssignment {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $group = $this->lockedGroup($attendanceGroupId);
            $this->assertAuthorizedActor($actorId);
            $from = $this->date($effectiveFrom);
            $normalizedReason = $this->normalizedReason($reason);
            $assignments = $this->lockedAssignments($employee->id);

            if ($assignments->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'attendance_group_id' => 'Pegawai sudah memiliki penetapan kelompok absensi. Gunakan perubahan kelompok.',
                ]);
            }

            $this->assertDateCanBeChanged($from);
            $employmentUntil = $this->employmentUntil($employee);
            $this->assertWithinEmployment($employee, $from, $employmentUntil);

            return EmployeeAttendanceGroupAssignment::query()->create([
                'employee_id' => $employee->id,
                'attendance_group_id' => $group->id,
                'effective_from' => $from->toDateString(),
                'effective_until' => $employmentUntil?->toDateString(),
                'created_by' => $actorId,
                'reason' => $normalizedReason,
            ]);
        }, attempts: 3);
    }

    public function change(
        int $employeeId,
        int $attendanceGroupId,
        CarbonInterface|string $effectiveFrom,
        int $actorId,
        string $reason,
    ): EmployeeAttendanceGroupAssignment {
        return DB::transaction(function () use (
            $employeeId,
            $attendanceGroupId,
            $effectiveFrom,
            $actorId,
            $reason,
        ): EmployeeAttendanceGroupAssignment {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $group = $this->lockedGroup($attendanceGroupId);
            $this->assertAuthorizedActor($actorId);
            $from = $this->date($effectiveFrom);
            $normalizedReason = $this->normalizedReason($reason);
            $assignments = $this->lockedAssignments($employee->id);

            if ($assignments->isEmpty()) {
                throw ValidationException::withMessages([
                    'attendance_group_id' => 'Pegawai belum memiliki penetapan kelompok absensi. Gunakan penetapan awal.',
                ]);
            }

            $this->assertDateCanBeChanged($from);

            /** @var EmployeeAttendanceGroupAssignment|null $containing */
            $containing = $assignments->first(
                fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->containsDate($assignment, $from),
            );

            if ($containing?->effective_from->equalTo($from)) {
                throw ValidationException::withMessages([
                    'attendance_group_effective_from' => 'Tanggal mulai harus setelah awal periode penetapan yang sudah ada.',
                ]);
            }

            if ($containing !== null && $containing->attendance_group_id === $group->id) {
                throw ValidationException::withMessages([
                    'attendance_group_id' => 'Pegawai sudah berada pada kelompok tersebut pada tanggal ini.',
                ]);
            }

            $nextStart = $assignments
                ->filter(fn (EmployeeAttendanceGroupAssignment $assignment): bool => $assignment->effective_from->gt($from))
                ->sortBy('effective_from')
                ->first()?->effective_from;

            $employmentUntil = $this->employmentUntil($employee);
            $this->assertWithinEmployment($employee, $from, $nextStart ?? $employmentUntil);

            $until = $nextStart;

            if ($until !== null && $employmentUntil !== null && $until->gt($employmentUntil)) {
                throw ValidationException::withMessages([
                    'attendance_group_effective_from' => 'Perubahan tidak boleh melewati masa kerja pegawai.',
                ]);
            }

            if ($employmentUntil !== null && $until === null) {
                $until = $employmentUntil;
            }

            if ($until !== null && ! $from->lt($until)) {
                throw ValidationException::withMessages([
                    'attendance_group_effective_from' => 'Tanggal mulai perubahan tidak boleh menimpa penetapan berikutnya.',
                ]);
            }

            if ($containing !== null) {
                $containing->update(['effective_until' => $from->toDateString()]);
            }

            $created = EmployeeAttendanceGroupAssignment::query()->create([
                'employee_id' => $employee->id,
                'attendance_group_id' => $group->id,
                'effective_from' => $from->toDateString(),
                'effective_until' => $until?->toDateString(),
                'created_by' => $actorId,
                'reason' => $normalizedReason,
            ]);

            $this->assertNoOverlap($assignments->push($created));

            return $created;
        }, attempts: 3);
    }

    /**
     * @return array{
     *   employee_id:int,
     *   employee_name:string,
     *   current_group_name:?string,
     *   new_group_name:string,
     *   effective_from:string,
     *   effective_until:?string,
     *   history_rows_after:int,
     *   warning:?string
     * }
     */
    public function previewInitial(
        int $employeeId,
        int $attendanceGroupId,
        CarbonInterface|string $effectiveFrom,
        int $actorId,
        string $reason,
    ): array {
        $employee = Employee::query()->findOrFail($employeeId);
        $group = AttendanceGroup::query()->findOrFail($attendanceGroupId);
        $this->assertAuthorizedActor($actorId);
        $from = $this->date($effectiveFrom);
        $this->normalizedReason($reason);

        if (! $group->is_active) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Kelompok absensi nonaktif tidak dapat dipilih.',
            ]);
        }

        $this->assertDateCanBeChanged($from);

        if ($this->assignments($employeeId)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Pegawai sudah memiliki penetapan kelompok absensi. Gunakan perubahan kelompok.',
            ]);
        }

        $employmentUntil = $this->employmentUntil($employee);
        $this->assertWithinEmployment($employee, $from, $employmentUntil);

        return [
            'employee_id' => $employee->id,
            'employee_name' => $employee->name,
            'current_group_name' => null,
            'new_group_name' => $group->name,
            'effective_from' => $from->toDateString(),
            'effective_until' => $employmentUntil?->toDateString(),
            'history_rows_after' => 1,
            'warning' => $this->individualScheduleWarning($employee),
        ];
    }

    /**
     * @return array{
     *   employee_id:int,
     *   employee_name:string,
     *   current_group_name:?string,
     *   new_group_name:string,
     *   effective_from:string,
     *   effective_until:?string,
     *   history_rows_after:int,
     *   warning:?string
     * }
     */
    public function previewChange(
        int $employeeId,
        int $attendanceGroupId,
        CarbonInterface|string $effectiveFrom,
        int $actorId,
        string $reason,
    ): array {
        $employee = Employee::query()->findOrFail($employeeId);
        $group = AttendanceGroup::query()->findOrFail($attendanceGroupId);
        $this->assertAuthorizedActor($actorId);
        $from = $this->date($effectiveFrom);
        $this->normalizedReason($reason);

        if (! $group->is_active) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Kelompok absensi nonaktif tidak dapat dipilih.',
            ]);
        }

        $this->assertDateCanBeChanged($from);

        $assignments = $this->assignments($employee->id);

        if ($assignments->isEmpty()) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Pegawai belum memiliki penetapan kelompok absensi. Gunakan penetapan awal.',
            ]);
        }

        /** @var EmployeeAttendanceGroupAssignment|null $containing */
        $containing = $assignments->first(
            fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->containsDate($assignment, $from),
        );

        if ($containing?->effective_from->equalTo($from)) {
            throw ValidationException::withMessages([
                'attendance_group_effective_from' => 'Tanggal mulai harus setelah awal periode penetapan yang sudah ada.',
            ]);
        }

        if ($containing !== null && $containing->attendance_group_id === $group->id) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Pegawai sudah berada pada kelompok tersebut pada tanggal ini.',
            ]);
        }

        $nextStart = $assignments
            ->filter(fn (EmployeeAttendanceGroupAssignment $assignment): bool => $assignment->effective_from->gt($from))
            ->sortBy('effective_from')
            ->first()?->effective_from;

        $employmentUntil = $this->employmentUntil($employee);
        $this->assertWithinEmployment($employee, $from, $nextStart ?? $employmentUntil);

        $until = $nextStart ?? $employmentUntil;

        return [
            'employee_id' => $employee->id,
            'employee_name' => $employee->name,
            'current_group_name' => $containing?->attendanceGroup->name,
            'new_group_name' => $group->name,
            'effective_from' => $from->toDateString(),
            'effective_until' => $until?->toDateString(),
            'history_rows_after' => $assignments->count() + 1,
            'warning' => $this->individualScheduleWarning($employee),
        ];
    }

    public function groupOn(int $employeeId, CarbonInterface|string $date): ?AttendanceGroup
    {
        return EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $employeeId)
            ->activeOn($date)
            ->with('attendanceGroup')
            ->first()
            ?->attendanceGroup;
    }

    public function currentGroup(int $employeeId): ?AttendanceGroup
    {
        return $this->groupOn($employeeId, $this->today());
    }

    /** @return Collection<int, EmployeeAttendanceGroupAssignment> */
    public function history(int $employeeId): Collection
    {
        return $this->assignments($employeeId);
    }

    private function individualScheduleWarning(Employee $employee): ?string
    {
        $scheduleCount = EmployeeWorkSchedule::query()
            ->where('employee_id', $employee->id)
            ->whereNull('cancelled_at')
            ->count();
        $exceptionCount = ScheduleException::query()
            ->where('employee_id', $employee->id)
            ->whereNull('voided_at')
            ->count();

        return ($scheduleCount + $exceptionCount) > 0
            ? 'Pegawai memiliki jadwal individual existing. Perubahan kelompok belum mengubah jadwal tersebut.'
            : null;
    }

    /** @return Collection<int, EmployeeAttendanceGroupAssignment> */
    private function assignments(int $employeeId): Collection
    {
        return EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $employeeId)
            ->with('attendanceGroup:id,code,name,schedule_mode,is_attendance_required')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();
    }

    /** @return Collection<int, EmployeeAttendanceGroupAssignment> */
    private function lockedAssignments(int $employeeId): Collection
    {
        return EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function lockedGroup(int $attendanceGroupId): AttendanceGroup
    {
        /** @var AttendanceGroup $group */
        $group = AttendanceGroup::query()->lockForUpdate()->findOrFail($attendanceGroupId);

        if (! $group->is_active) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Kelompok absensi nonaktif tidak dapat dipilih.',
            ]);
        }

        return $group;
    }

    private function assertAuthorizedActor(int $actorId): void
    {
        $actor = User::query()->findOrFail($actorId);

        if (! $actor->canManageKepegawaian()) {
            throw ValidationException::withMessages([
                'actor' => 'Aktor tidak berwenang mengubah kelompok absensi pegawai.',
            ]);
        }
    }

    private function normalizedReason(string $reason): string
    {
        $normalized = trim($reason);

        if (mb_strlen($normalized) < 3 || mb_strlen($normalized) > 1000) {
            throw ValidationException::withMessages([
                'attendance_group_reason' => 'Alasan penetapan wajib diisi antara 3 sampai 1000 karakter.',
            ]);
        }

        return $normalized;
    }

    private function assertDateCanBeChanged(CarbonImmutable $from): void
    {
        if ($from->lt($this->today())) {
            throw ValidationException::withMessages([
                'attendance_group_effective_from' => 'Tanggal mulai tidak boleh di masa lalu.',
            ]);
        }
    }

    private function assertWithinEmployment(
        Employee $employee,
        CarbonImmutable $from,
        ?CarbonImmutable $employmentUntil,
    ): void {
        if ($from->lt($employee->joined_at->toImmutable()->startOfDay())) {
            throw ValidationException::withMessages([
                'attendance_group_effective_from' => 'Tanggal mulai tidak boleh mendahului masa kerja pegawai.',
            ]);
        }

        if ($employmentUntil !== null && ! $from->lt($employmentUntil)) {
            throw ValidationException::withMessages([
                'attendance_group_effective_from' => 'Tanggal mulai harus berada dalam masa kerja pegawai.',
            ]);
        }
    }

    private function employmentUntil(Employee $employee): ?CarbonImmutable
    {
        return $employee->ended_at?->toImmutable()->addDay()->startOfDay();
    }

    private function containsDate(EmployeeAttendanceGroupAssignment $assignment, CarbonImmutable $date): bool
    {
        return ! $date->lt($assignment->effective_from)
            && ($assignment->effective_until === null || $date->lt($assignment->effective_until));
    }

    /**
     * @param  Collection<int, EmployeeAttendanceGroupAssignment>  $assignments
     */
    private function assertNoOverlap(Collection $assignments): void
    {
        $sorted = $assignments->sortBy('effective_from')->values();

        for ($index = 1; $index < $sorted->count(); $index++) {
            $previous = $sorted[$index - 1];
            $current = $sorted[$index];

            if ($previous->effective_until === null || $current->effective_from->lt($previous->effective_until)) {
                throw ValidationException::withMessages([
                    'attendance_group_effective_from' => 'Periode kelompok absensi tidak boleh tumpang tindih.',
                ]);
            }
        }
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        $value = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return CarbonImmutable::parse($value, (string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
    }
}
