<?php

namespace App\Services;

use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WorkShiftService
{
    public function create(
        ?int $schoolUnitId,
        ?string $code,
        string $name,
        string $startTime,
        string $endTime,
        bool $endsNextDay,
        ?int $actorId = null,
        int|string|null $lateToleranceMinutes = 15,
    ): WorkShift {
        $normalizedLateToleranceMinutes = $this->lateToleranceMinutes($lateToleranceMinutes);

        for ($attempt = 1; $attempt <= 100; $attempt++) {
            try {
                return $this->createWithCode(
                    $schoolUnitId,
                    $code,
                    $name,
                    $startTime,
                    $endTime,
                    $endsNextDay,
                    $actorId,
                    $normalizedLateToleranceMinutes,
                    $attempt,
                );
            } catch (QueryException $exception) {
                if ($code !== null || $attempt === 100 || ! $this->isDuplicateShiftCodeException($exception)) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'code' => 'Tidak dapat membuat kode shift unik. Silakan coba lagi.',
        ]);
    }

    public function updateMetadata(
        int $workShiftId,
        string $code,
        string $name,
        int|string|null $lateToleranceMinutes = null,
        ?string $startTime = null,
        ?string $endTime = null,
        ?bool $endsNextDay = null,
        int|string|null $schoolUnitId = null,
    ): WorkShift {
        $updatesTolerance = func_num_args() >= 4;
        $updatesTime = func_num_args() >= 5;
        $updatesUnit = func_num_args() >= 8;
        $normalizedLateToleranceMinutes = $updatesTolerance
            ? $this->lateToleranceMinutes($lateToleranceMinutes)
            : null;

        return DB::transaction(function () use (
            $workShiftId,
            $code,
            $name,
            $updatesTolerance,
            $normalizedLateToleranceMinutes,
            $updatesTime,
            $startTime,
            $endTime,
            $endsNextDay,
            $updatesUnit,
            $schoolUnitId,
        ): WorkShift {
            $shift = WorkShift::query()->lockForUpdate()->findOrFail($workShiftId);
            $normalizedCode = Str::upper(trim($code));
            $targetUnitId = $updatesUnit
                ? ($schoolUnitId === null || $schoolUnitId === '' ? null : (int) $schoolUnitId)
                : null;
            $unitChanged = $updatesUnit && $targetUnitId !== $shift->school_unit_id;

            if ($unitChanged) {
                $this->assertUnitChangeIsSafe($shift, $targetUnitId);
            }

            $effectiveUnitId = $unitChanged ? $targetUnitId : $shift->school_unit_id;
            $this->assertCodeIsAvailable($effectiveUnitId, $normalizedCode, $shift->id);

            $attributes = [
                'code' => $normalizedCode,
                'name' => trim($name),
            ];

            if ($updatesTolerance) {
                $attributes['late_tolerance_minutes'] = $normalizedLateToleranceMinutes;
            }

            if ($updatesTime) {
                $normalizedStart = substr((string) $startTime, 0, 5);
                $normalizedEnd = substr((string) $endTime, 0, 5);
                $timeChanged = substr((string) $shift->start_time, 0, 5) !== $normalizedStart
                    || substr((string) $shift->end_time, 0, 5) !== $normalizedEnd
                    || (bool) $shift->ends_next_day !== (bool) $endsNextDay;

                if ($timeChanged) {
                    $this->assertTimeChangeIsSafe($shift);
                    $attributes['start_time'] = $normalizedStart;
                    $attributes['end_time'] = $normalizedEnd;
                    $attributes['ends_next_day'] = (bool) $endsNextDay;
                }
            }

            if ($unitChanged) {
                $attributes['school_unit_id'] = $targetUnitId;
            }

            $shift->update($attributes);

            return $shift->refresh();
        });
    }

    /**
     * Reject a time range change when the shift is still referenced by a
     * schedule configuration that resolves master time directly.
     */
    private function assertTimeChangeIsSafe(WorkShift $shift): void
    {
        $blocked = $shift->workSchedules()->exists()
            || $shift->attendanceGroupWorkSchedules()->exists()
            || $shift->attendanceGroupDateRules()->exists()
            || $shift->scheduleExceptions()->exists()
            || $shift->scheduleTemplateDays()->exists();

        if ($blocked) {
            throw ValidationException::withMessages([
                'startTime' => 'Jam shift tidak dapat diubah karena masih digunakan oleh jadwal. Nonaktifkan shift lalu buat shift baru untuk mengubah jam.',
            ]);
        }
    }

    /**
     * Reject a unit change when a schedule dependency is scoped to a unit that
     * is incompatible with the new scope under availableForUnit semantics.
     */
    private function assertUnitChangeIsSafe(WorkShift $shift, ?int $targetUnitId): void
    {
        if ($targetUnitId === null) {
            return;
        }

        $incompatible = function (Builder $query) use ($targetUnitId): void {
            $query->whereNull('school_unit_id')
                ->orWhere('school_unit_id', '!=', $targetUnitId);
        };

        $blocked = $shift->workSchedules()->where($incompatible)->exists()
            || $shift->attendanceGroupWorkSchedules()->where($incompatible)->exists()
            || $shift->attendanceGroupDateRules()->where($incompatible)->exists()
            || $shift->scheduleExceptions()->where($incompatible)->exists()
            || $shift->scheduleTemplateDays()->where($incompatible)->exists();

        if ($blocked) {
            throw ValidationException::withMessages([
                'schoolUnitId' => 'Unit shift tidak dapat diubah karena masih direferensikan oleh jadwal pada unit lain.',
            ]);
        }
    }

    public function deactivate(int $workShiftId): WorkShift
    {
        return $this->setActive($workShiftId, false);
    }

    public function activate(int $workShiftId): WorkShift
    {
        return $this->setActive($workShiftId, true);
    }

    private function setActive(int $workShiftId, bool $isActive): WorkShift
    {
        return DB::transaction(function () use ($workShiftId, $isActive): WorkShift {
            $shift = WorkShift::query()->lockForUpdate()->findOrFail($workShiftId);

            if ($isActive) {
                $this->lockAndValidateUnit($shift->school_unit_id);
            }

            $shift->update(['is_active' => $isActive]);

            return $shift->refresh();
        });
    }

    private function lockAndValidateUnit(?int $schoolUnitId): ?SchoolUnit
    {
        if ($schoolUnitId === null) {
            return null;
        }

        $unit = SchoolUnit::query()->lockForUpdate()->findOrFail($schoolUnitId);

        if (! $unit->is_active) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Unit nonaktif tidak dapat memiliki shift aktif baru.',
            ]);
        }

        return $unit;
    }

    private function assertCodeIsAvailable(?int $schoolUnitId, string $code, ?int $ignoreId = null): void
    {
        $duplicate = WorkShift::query()
            ->where('code', $code)
            ->when(
                $schoolUnitId === null,
                fn ($query) => $query->whereNull('school_unit_id'),
                fn ($query) => $query->where('school_unit_id', $schoolUnitId),
            )
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->lockForUpdate()
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'code' => 'Kode shift sudah digunakan pada scope unit yang sama.',
            ]);
        }
    }

    private function createWithCode(
        ?int $schoolUnitId,
        ?string $code,
        string $name,
        string $startTime,
        string $endTime,
        bool $endsNextDay,
        ?int $actorId,
        int $lateToleranceMinutes,
        int $attempt,
    ): WorkShift {
        return DB::transaction(function () use (
            $schoolUnitId,
            $code,
            $name,
            $startTime,
            $endTime,
            $endsNextDay,
            $actorId,
            $lateToleranceMinutes,
            $attempt,
        ): WorkShift {
            $this->lockAndValidateUnit($schoolUnitId);

            if ($code === null) {
                $normalizedCode = $this->generateUniqueCode($schoolUnitId, $name, $attempt);
            } else {
                $normalizedCode = Str::upper(trim($code));
                $this->assertCodeIsAvailable($schoolUnitId, $normalizedCode);
            }

            return WorkShift::query()->create([
                'school_unit_id' => $schoolUnitId,
                'code' => $normalizedCode,
                'name' => trim($name),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'ends_next_day' => $endsNextDay,
                'late_tolerance_minutes' => $lateToleranceMinutes,
                'is_active' => true,
                'created_by' => $actorId,
            ]);
        });
    }

    private function generateUniqueCode(?int $schoolUnitId, string $name, int $startAttempt): string
    {
        $base = Str::upper(Str::slug($name));

        if ($base === '') {
            $base = 'SHIFT';
        }

        for ($attempt = $startAttempt; $attempt <= 100; $attempt++) {
            $candidate = $this->candidateCode($base, $attempt);

            if (! $this->codeExists($schoolUnitId, $candidate)) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages([
            'code' => 'Tidak dapat membuat kode shift unik dari nama tersebut.',
        ]);
    }

    private function candidateCode(string $base, int $attempt): string
    {
        $suffix = $attempt === 1 ? '' : '-'.$attempt;

        return Str::substr($base, 0, 30 - strlen($suffix)).$suffix;
    }

    private function codeExists(?int $schoolUnitId, string $code): bool
    {
        return WorkShift::query()
            ->where('code', $code)
            ->when(
                $schoolUnitId === null,
                fn ($query) => $query->whereNull('school_unit_id'),
                fn ($query) => $query->where('school_unit_id', $schoolUnitId),
            )
            ->lockForUpdate()
            ->exists();
    }

    private function isDuplicateShiftCodeException(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'work_shifts_scope_code_unique')
            || str_contains($message, 'work_shifts.scope_school_unit_id')
            || str_contains($message, 'unique constraint failed: work_shifts');
    }

    private function lateToleranceMinutes(int|string|null $lateToleranceMinutes): int
    {
        $normalized = filter_var($lateToleranceMinutes, FILTER_VALIDATE_INT);

        if ($normalized === false || $normalized < 0 || $normalized > 1440) {
            throw ValidationException::withMessages([
                'late_tolerance_minutes' => 'Toleransi keterlambatan harus berupa bilangan bulat antara 0 sampai 1440 menit.',
            ]);
        }

        return $normalized;
    }
}
