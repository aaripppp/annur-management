<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class BulkScheduleAssignmentService
{
    public const MAX_EMPLOYEES = 50;

    public function __construct(
        private readonly ScheduleTemplateService $templateService,
        private readonly EmployeeWorkScheduleService $scheduleService,
    ) {}

    /**
     * @param  list<int|string>  $employeeIds
     * @return array{
     *   template:array{id:int,name:string,version:string},
     *   employee_ids:list<int>,
     *   effective_from:string,
     *   effective_until:?string,
     *   reason:string,
     *   pattern:list<array{weekday:int,is_working_day:bool,work_shift_id:?int,school_unit_id:?int}>,
     *   employees:list<array{id:int,employee_number:string,name:string,status:string,status_label:string,message:string,ready:bool,operation:string}>,
     *   ready_count:int,
     *   blocker_count:int,
     *   can_apply:bool
     * }
     */
    public function preview(
        int $scheduleTemplateId,
        array $employeeIds,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): array {
        [$ids, $from, $until, $normalizedReason] = $this->normalizeRequest(
            $employeeIds,
            $effectiveFrom,
            $effectiveUntil,
            $reason,
        );
        $template = ScheduleTemplate::query()->with('days')->findOrFail($scheduleTemplateId);
        $pattern = $this->templateService->buildWeeklyPayload($template);
        $employees = $this->loadEmployees($ids);

        return $this->buildPreview(
            $template,
            $employees,
            $pattern,
            $from,
            $until,
            $normalizedReason,
            $actorId,
        );
    }

    /**
     * @param  list<int|string>  $employeeIds
     * @return array{template_id:int,template_name:string,employee_ids:list<int>,employee_count:int,schedule_row_count:int,effective_from:string,effective_until:?string}
     */
    public function apply(
        int $scheduleTemplateId,
        string $expectedTemplateVersion,
        array $employeeIds,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): array {
        [$ids, $from, $until, $normalizedReason] = $this->normalizeRequest(
            $employeeIds,
            $effectiveFrom,
            $effectiveUntil,
            $reason,
        );

        return DB::transaction(function () use (
            $scheduleTemplateId,
            $expectedTemplateVersion,
            $ids,
            $from,
            $until,
            $normalizedReason,
            $actorId,
        ): array {
            $template = ScheduleTemplate::query()->lockForUpdate()->findOrFail($scheduleTemplateId);
            $days = $template->days()->orderBy('weekday')->lockForUpdate()->get();
            $template->setRelation('days', $days);

            if (! hash_equals($expectedTemplateVersion, $this->templateVersion($template))) {
                throw ValidationException::withMessages([
                    'confirmation' => 'Template berubah setelah pratinjau. Silakan periksa ulang sebelum menerapkan.',
                ]);
            }

            $pattern = $this->templateService->buildWeeklyPayload($template);
            $employees = Employee::query()
                ->whereKey($ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $this->assertAllEmployeesExist($employees, $ids);
            $preview = $this->buildPreview(
                $template,
                $employees,
                $pattern,
                $from,
                $until,
                $normalizedReason,
                $actorId,
            );

            if (! $preview['can_apply']) {
                $firstBlocker = collect($preview['employees'])->firstWhere('ready', false);

                throw ValidationException::withMessages([
                    'employees' => ($firstBlocker['name'] ?? 'Pegawai terpilih').': '.($firstBlocker['message'] ?? 'Tidak dapat menerima jadwal.'),
                ]);
            }

            $scheduleRowCount = 0;

            foreach ($ids as $employeeId) {
                $created = $this->scheduleService->createWeeklyRevision(
                    $employeeId,
                    $pattern,
                    $from,
                    $until,
                    $normalizedReason,
                    $actorId,
                );
                $scheduleRowCount += $created->count();
            }

            return [
                'template_id' => $template->id,
                'template_name' => $template->name,
                'employee_ids' => $ids,
                'employee_count' => count($ids),
                'schedule_row_count' => $scheduleRowCount,
                'effective_from' => $from->toDateString(),
                'effective_until' => $until?->toDateString(),
            ];
        }, attempts: 3);
    }

    public function templateVersion(ScheduleTemplate $template): string
    {
        $template->loadMissing('days');

        return hash('sha256', json_encode([
            'id' => $template->id,
            'name' => $template->name,
            'school_unit_id' => $template->school_unit_id,
            'employment_type' => $template->employment_type?->value,
            'position_hint' => $template->position_hint,
            'updated_at' => $template->updated_at?->format('Y-m-d H:i:s.u'),
            'is_active' => $template->is_active,
            'days' => $template->days->sortBy('weekday')->map(fn ($day): array => [
                'id' => $day->id,
                'weekday' => $day->weekday,
                'is_working_day' => $day->is_working_day,
                'school_unit_id' => $day->school_unit_id,
                'work_shift_id' => $day->work_shift_id,
                'updated_at' => $day->updated_at?->format('Y-m-d H:i:s.u'),
            ])->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<int|string>  $employeeIds
     * @return array{list<int>,CarbonImmutable,?CarbonImmutable,string}
     */
    private function normalizeRequest(
        array $employeeIds,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
    ): array {
        if (collect($employeeIds)->contains(fn (mixed $id): bool => ! is_int($id) && ! (is_string($id) && ctype_digit($id)))) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilihan pegawai mengandung ID yang tidak valid.',
            ]);
        }

        $ids = collect($employeeIds)
            ->map(fn (int|string $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($ids === []) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilih minimal satu pegawai.',
            ]);
        }

        if (count($ids) > self::MAX_EMPLOYEES) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Maksimal 50 pegawai dapat diterapkan dalam satu batch.',
            ]);
        }

        $from = $this->date($effectiveFrom, 'effectiveFrom');
        $until = $effectiveUntil === null || $effectiveUntil === ''
            ? null
            : $this->date($effectiveUntil, 'effectiveUntil');

        if ($until !== null && ! $from->lt($until)) {
            throw ValidationException::withMessages([
                'effectiveUntil' => 'Tanggal berakhir harus setelah tanggal mulai.',
            ]);
        }

        $normalizedReason = trim($reason);

        if ($normalizedReason === '' || mb_strlen($normalizedReason) > 1000) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan wajib diisi dan maksimal 1000 karakter.',
            ]);
        }

        return [$ids, $from, $until, $normalizedReason];
    }

    /** @param list<int> $ids
     * @return EloquentCollection<int, Employee>
     */
    private function loadEmployees(array $ids): EloquentCollection
    {
        $employees = Employee::query()->whereKey($ids)->orderBy('id')->get();
        $this->assertAllEmployeesExist($employees, $ids);

        return $employees;
    }

    /** @param EloquentCollection<int, Employee> $employees
     * @param  list<int>  $ids
     */
    private function assertAllEmployeesExist(EloquentCollection $employees, array $ids): void
    {
        if ($employees->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilihan pegawai tidak valid atau sudah tidak tersedia.',
            ]);
        }
    }

    /**
     * @param  EloquentCollection<int, Employee>  $employees
     * @param  list<array{weekday:int,is_working_day:bool,work_shift_id:?int,school_unit_id:?int}>  $pattern
     * @return array<string,mixed>
     */
    private function buildPreview(
        ScheduleTemplate $template,
        EloquentCollection $employees,
        array $pattern,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
        string $reason,
        ?int $actorId,
    ): array {
        $employeeIds = $employees->pluck('id')->sort()->values()->all();
        $existingSchedules = $this->overlappingSchedules($employeeIds, $from, $until);
        $statuses = $employees
            ->sortBy('id')
            ->map(fn (Employee $employee): array => $this->assessEmployee(
                $employee,
                $template,
                $pattern,
                $from,
                $until,
                $reason,
                $existingSchedules->get($employee->id, collect()),
                $actorId,
            ))
            ->values()
            ->all();
        $readyCount = collect($statuses)->where('ready', true)->count();
        $blockerCount = count($statuses) - $readyCount;

        return [
            'template' => [
                'id' => $template->id,
                'name' => $template->name,
                'version' => $this->templateVersion($template),
            ],
            'employee_ids' => $employeeIds,
            'effective_from' => $from->toDateString(),
            'effective_until' => $until?->toDateString(),
            'reason' => $reason,
            'pattern' => $pattern,
            'employees' => $statuses,
            'ready_count' => $readyCount,
            'blocker_count' => $blockerCount,
            'can_apply' => $blockerCount === 0,
        ];
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, EmployeeWorkSchedule>>
     */
    private function overlappingSchedules(
        array $employeeIds,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
    ): Collection {
        return EmployeeWorkSchedule::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereNull('cancelled_at')
            ->when($until !== null, fn ($query) => $query->whereDate('effective_from', '<', $until->toDateString()))
            ->where(function ($query) use ($from): void {
                $query
                    ->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $from->toDateString());
            })
            ->orderBy('employee_id')
            ->orderBy('effective_from')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  list<array{weekday:int,is_working_day:bool,work_shift_id:?int,school_unit_id:?int}>  $pattern
     * @param  Collection<int, EmployeeWorkSchedule>  $existingSchedules
     * @return array{id:int,employee_number:string,name:string,status:string,status_label:string,message:string,ready:bool,operation:string}
     */
    private function assessEmployee(
        Employee $employee,
        ScheduleTemplate $template,
        array $pattern,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
        string $reason,
        Collection $existingSchedules,
        ?int $actorId,
    ): array {
        if (! $employee->is_active) {
            return $this->status($employee, 'inactive', 'Tidak valid', 'Pegawai nonaktif tidak dapat menerima jadwal.');
        }

        if ($from->lt($employee->joined_at)) {
            return $this->status($employee, 'not_started', 'Tidak valid', 'Tanggal mulai jadwal lebih awal dari masa kerja pegawai.');
        }

        $employmentUntil = $employee->ended_at?->toImmutable()->addDay()->startOfDay();

        if ($employmentUntil !== null
            && (! $from->lt($employmentUntil) || $until === null || $until->gt($employmentUntil))) {
            return $this->status($employee, 'employment_ended', 'Tidak valid', 'Periode jadwal melewati akhir masa kerja pegawai.');
        }

        if ($template->employment_type !== null && $employee->employment_type !== $template->employment_type) {
            return $this->status($employee, 'employment_type', 'Tidak valid', 'Jenis pegawai tidak sesuai dengan template yang dipilih.');
        }

        if ($existingSchedules->isNotEmpty()) {
            $hasActive = $existingSchedules->contains(fn (EmployeeWorkSchedule $schedule): bool => $schedule->effective_from->lte($from)
                && ($schedule->effective_until === null || $from->lt($schedule->effective_until)));
            $hasFuture = $existingSchedules->contains(fn (EmployeeWorkSchedule $schedule): bool => $schedule->effective_from->gt($from));

            if ($hasFuture) {
                return $this->status($employee, 'future_revision', 'Perlu peninjauan', 'Pegawai memiliki revisi jadwal masa depan. Kelola melalui Jadwal Kerja individual.');
            }

            if ($hasActive) {
                return $this->status($employee, 'active_schedule', 'Perlu peninjauan', 'Pegawai sudah memiliki jadwal rutin aktif. Kelola revisi melalui Jadwal Kerja individual.');
            }

            return $this->status($employee, 'overlap', 'Tidak valid', 'Periode bertumpang tindih dengan jadwal existing.');
        }

        try {
            $this->scheduleService->validateCreateWeeklyRevision(
                $employee->id,
                $pattern,
                $from,
                $until,
                $reason,
                $actorId,
            );
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first() ?? 'Pegawai tidak dapat menerima jadwal ini.';

            return $this->status($employee, $this->statusCode($exception), 'Tidak valid', (string) $message);
        } catch (InvalidArgumentException $exception) {
            return $this->status($employee, 'validation_failed', 'Tidak valid', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->status($employee, 'validation_failed', 'Tidak valid', 'Jadwal tidak dapat diterapkan. Periksa data pegawai dan pola template.');
        }

        return $this->status($employee, 'ready', 'Siap diterapkan', 'Penetapan jadwal pertama siap dibuat.', true);
    }

    /** @return array{id:int,employee_number:string,name:string,status:string,status_label:string,message:string,ready:bool,operation:string} */
    private function status(
        Employee $employee,
        string $status,
        string $statusLabel,
        string $message,
        bool $ready = false,
    ): array {
        return [
            'id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'name' => $employee->name,
            'status' => $status,
            'status_label' => $statusLabel,
            'message' => $message,
            'ready' => $ready,
            'operation' => $ready ? 'Penetapan pertama' : 'Diblokir',
        ];
    }

    private function statusCode(ValidationException $exception): string
    {
        $key = array_key_first($exception->errors());

        return match ($key) {
            'school_unit_id' => 'unit_assignment',
            'work_shift_id' => 'shift_unit',
            'days' => 'cross_day_overlap',
            'effective_from', 'effective_until' => 'employment_period',
            'employee_id' => 'inactive',
            default => 'validation_failed',
        };
    }

    private function date(string $value, string $field): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $value, config('app.timezone'))->startOfDay();
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'Format tanggal tidak valid.']);
        }

        if ($date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => 'Format tanggal tidak valid.']);
        }

        return $date;
    }
}
