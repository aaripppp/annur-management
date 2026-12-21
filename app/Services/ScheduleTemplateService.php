<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleTemplateService
{
    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id:int|string|null, school_unit_id:int|string|null}>  $days
     */
    public function create(
        string $name,
        ?int $schoolUnitId,
        ?EmploymentType $employmentType,
        ?string $positionHint,
        array $days,
        ?int $actorId = null,
    ): ScheduleTemplate {
        return DB::transaction(function () use ($name, $schoolUnitId, $employmentType, $positionHint, $days, $actorId): ScheduleTemplate {
            $normalizedName = $this->validateName($name);
            $normalizedPositionHint = $this->validatePositionHint($positionHint);
            $normalizedDays = $this->validateAndNormalizeDays($days);
            $this->validateTemplateUnit($schoolUnitId);
            $template = ScheduleTemplate::query()->create([
                'name' => $normalizedName,
                'school_unit_id' => $schoolUnitId,
                'employment_type' => $employmentType,
                'position_hint' => $normalizedPositionHint,
                'is_active' => true,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            $template->days()->createMany($normalizedDays);

            return $template->load($this->templateRelations());
        });
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id:int|string|null, school_unit_id:int|string|null}>  $days
     */
    public function update(
        int $scheduleTemplateId,
        string $name,
        ?int $schoolUnitId,
        ?EmploymentType $employmentType,
        ?string $positionHint,
        array $days,
        ?int $actorId = null,
    ): ScheduleTemplate {
        return DB::transaction(function () use ($scheduleTemplateId, $name, $schoolUnitId, $employmentType, $positionHint, $days, $actorId): ScheduleTemplate {
            $template = ScheduleTemplate::query()->lockForUpdate()->findOrFail($scheduleTemplateId);
            $normalizedName = $this->validateName($name);
            $normalizedPositionHint = $this->validatePositionHint($positionHint);
            $normalizedDays = $this->validateAndNormalizeDays($days);
            $this->validateTemplateUnit($schoolUnitId);
            $template->update([
                'name' => $normalizedName,
                'school_unit_id' => $schoolUnitId,
                'employment_type' => $employmentType,
                'position_hint' => $normalizedPositionHint,
                'updated_by' => $actorId,
            ]);
            $template->days()->delete();
            $template->days()->createMany($normalizedDays);

            return $template->load($this->templateRelations());
        });
    }

    public function activate(int $scheduleTemplateId, ?int $actorId = null): ScheduleTemplate
    {
        return DB::transaction(function () use ($scheduleTemplateId, $actorId): ScheduleTemplate {
            $template = ScheduleTemplate::query()
                ->with('days')
                ->lockForUpdate()
                ->findOrFail($scheduleTemplateId);
            $this->validateTemplateUnit($template->school_unit_id);
            $this->validateAndNormalizeDays($template->days->map(fn ($day): array => [
                'weekday' => $day->weekday,
                'is_working_day' => $day->is_working_day,
                'school_unit_id' => $day->school_unit_id,
                'work_shift_id' => $day->work_shift_id,
            ])->all());
            $template->update(['is_active' => true, 'updated_by' => $actorId]);

            return $template->load($this->templateRelations());
        });
    }

    public function deactivate(int $scheduleTemplateId, ?int $actorId = null): ScheduleTemplate
    {
        return DB::transaction(function () use ($scheduleTemplateId, $actorId): ScheduleTemplate {
            $template = ScheduleTemplate::query()->lockForUpdate()->findOrFail($scheduleTemplateId);
            $template->update(['is_active' => false, 'updated_by' => $actorId]);

            return $template->load($this->templateRelations());
        });
    }

    /**
     * Build a detached payload compatible with EmployeeWorkScheduleService.
     *
     * @return list<array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>
     */
    public function buildWeeklyPayload(ScheduleTemplate|int $template): array
    {
        $loaded = $template instanceof ScheduleTemplate
            ? $template->loadMissing('days')
            : ScheduleTemplate::query()->with('days')->findOrFail($template);

        if (! $loaded->is_active) {
            throw ValidationException::withMessages([
                'schedule_template_id' => 'Template nonaktif tidak tersedia untuk penerapan baru.',
            ]);
        }

        $this->validateTemplateUnit($loaded->school_unit_id);

        return $this->validateAndNormalizeDays($loaded->days->map(fn ($day): array => [
            'weekday' => $day->weekday,
            'is_working_day' => $day->is_working_day,
            'school_unit_id' => $day->school_unit_id,
            'work_shift_id' => $day->work_shift_id,
        ])->all());
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id:int|string|null, school_unit_id:int|string|null}>  $days
     * @return list<array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>
     */
    public function validateAndNormalizeDays(array $days): array
    {
        if (count($days) !== 7) {
            throw ValidationException::withMessages([
                'days' => 'Template wajib berisi tepat tujuh hari.',
            ]);
        }

        $normalized = [];

        foreach ($days as $day) {
            $weekday = (int) ($day['weekday'] ?? 0);
            $isWorkingDay = (bool) ($day['is_working_day'] ?? false);
            $unitId = $this->nullableId($day['school_unit_id'] ?? null);
            $shiftId = $this->nullableId($day['work_shift_id'] ?? null);

            if ($weekday < 1 || $weekday > 7 || isset($normalized[$weekday])) {
                throw ValidationException::withMessages([
                    'days' => 'Hari template harus unik dan menggunakan ISO weekday 1 sampai 7.',
                ]);
            }

            if ($isWorkingDay && $shiftId === null) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Shift Kerja wajib dipilih untuk setiap Hari Kerja.',
                ]);
            }

            if (! $isWorkingDay && $shiftId !== null) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Hari Libur tidak boleh memiliki Shift Kerja.',
                ]);
            }

            $normalized[$weekday] = [
                'weekday' => $weekday,
                'is_working_day' => $isWorkingDay,
                'school_unit_id' => $unitId,
                'work_shift_id' => $shiftId,
            ];
        }

        ksort($normalized);
        $normalized = array_values($normalized);
        $unitIds = collect($normalized)->pluck('school_unit_id')->filter()->unique()->sort()->values();
        $shiftIds = collect($normalized)->pluck('work_shift_id')->filter()->unique()->sort()->values();
        $units = $this->lockedActiveUnits($unitIds);
        $shifts = $this->lockedActiveShifts($shiftIds);

        foreach ($normalized as $day) {
            if ($day['school_unit_id'] !== null && ! $units->has($day['school_unit_id'])) {
                throw ValidationException::withMessages([
                    'school_unit_id' => 'Unit Bertugas tidak valid atau tidak aktif.',
                ]);
            }

            if (! $day['is_working_day']) {
                continue;
            }

            $shift = $shifts->get($day['work_shift_id']);

            if (! $shift instanceof WorkShift) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Shift Kerja tidak valid atau tidak aktif.',
                ]);
            }

            if ($shift->school_unit_id !== null && $shift->school_unit_id !== $day['school_unit_id']) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Shift khusus unit hanya dapat digunakan pada Unit Bertugas yang sama.',
                ]);
            }
        }

        return $normalized;
    }

    private function validateTemplateUnit(?int $schoolUnitId): void
    {
        if ($schoolUnitId === null) {
            return;
        }

        if (! SchoolUnit::query()->whereKey($schoolUnitId)->where('is_active', true)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Unit template tidak valid atau tidak aktif.',
            ]);
        }
    }

    /** @param Collection<int, int> $ids
     * @return Collection<int, SchoolUnit>
     */
    private function lockedActiveUnits(Collection $ids): Collection
    {
        return SchoolUnit::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /** @param Collection<int, int> $ids
     * @return Collection<int, WorkShift>
     */
    private function lockedActiveShifts(Collection $ids): Collection
    {
        return WorkShift::query()
            ->whereKey($ids)
            ->active()
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function nullableId(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function nullableTrim(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function validateName(string $name): string
    {
        $normalizedName = trim($name);

        if ($normalizedName === '' || mb_strlen($normalizedName) > 255) {
            throw ValidationException::withMessages([
                'name' => 'Nama Template wajib diisi dan maksimal 255 karakter.',
            ]);
        }

        return $normalizedName;
    }

    private function validatePositionHint(?string $positionHint): ?string
    {
        $normalizedPositionHint = $this->nullableTrim($positionHint);

        if ($normalizedPositionHint !== null && mb_strlen($normalizedPositionHint) > 255) {
            throw ValidationException::withMessages([
                'position_hint' => 'Keterangan posisi maksimal 255 karakter.',
            ]);
        }

        return $normalizedPositionHint;
    }

    /** @return list<string> */
    private function templateRelations(): array
    {
        return [
            'schoolUnit:id,code,name',
            'days.schoolUnit:id,code,name',
            'days.workShift:id,school_unit_id,code,name,start_time,end_time,ends_next_day,is_active',
            'createdBy:id,name',
            'updatedBy:id,name',
        ];
    }
}
