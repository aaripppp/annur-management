<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EmployeeBulkUpdateApplyService
{
    /** @var list<string> */
    private const EDITABLE_FIELDS = [
        'employee_number',
        'name',
        'employment_type',
        'position',
    ];

    public function __construct(
        private readonly EmployeeBulkUpdatePreviewService $previewService,
        private readonly EmployeeAccountService $accountService,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{total: int, updated: int, unchanged: int, blocked: int, blocked_rows: list<array<string, mixed>>}
     */
    public function apply(array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize('bulkUpdate', Employee::class);

        return DB::transaction(function () use ($rows, $actor): array {
            $lockedActor = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->firstOrFail();
            Gate::forUser($lockedActor)->authorize('bulkUpdate', Employee::class);

            $lockedEmployees = $this->lockRelevantEmployees($rows);
            $evaluation = $this->previewService->evaluate($rows, $lockedActor);
            $updated = 0;

            foreach ($evaluation['rows'] as $row) {
                if ($row['status'] !== EmployeeBulkUpdatePreviewService::STATUS_READY) {
                    continue;
                }

                $employeeId = ctype_digit($row['id_sistem']) ? (int) $row['id_sistem'] : 0;
                $employee = $lockedEmployees->get($employeeId);
                $updates = collect($row['changes'])
                    ->filter(fn (array $change): bool => in_array($change['field'], self::EDITABLE_FIELDS, true))
                    ->mapWithKeys(fn (array $change): array => [$change['field'] => $change['new']])
                    ->all();

                if (! $employee instanceof Employee || $updates === []) {
                    continue;
                }

                $shouldSyncIdentity = $employee->user_id !== null
                    && (array_key_exists('name', $updates) || array_key_exists('position', $updates));

                $employee->fill($updates);
                $employee->save();

                if ($shouldSyncIdentity) {
                    $this->accountService->syncIdentity($employee->id);
                }

                $updated++;
            }

            $blockedRows = collect($evaluation['rows'])
                ->where('status', EmployeeBulkUpdatePreviewService::STATUS_BLOCKED)
                ->values()
                ->all();

            return [
                'total' => $evaluation['summary']['total'],
                'updated' => $updated,
                'unchanged' => $evaluation['summary']['unchanged'],
                'blocked' => $evaluation['summary']['blocked'],
                'blocked_rows' => $blockedRows,
            ];
        }, attempts: 3);
    }

    /**
     * Lock every referenced employee and current owner of a proposed NIP in one
     * stable ID order before the final status evaluation.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, Employee>
     */
    private function lockRelevantEmployees(array $rows): Collection
    {
        $ids = collect($rows)
            ->pluck('id_sistem')
            ->filter(fn (mixed $id): bool => is_string($id) && ctype_digit($id) && (int) $id > 0)
            ->map(fn (string $id): int => (int) $id)
            ->unique()
            ->values();
        $proposedNips = collect($rows)
            ->pluck('employee_number')
            ->filter(fn (mixed $nip): bool => is_string($nip) && trim($nip) !== '')
            ->map(fn (string $nip): string => strtoupper(trim($nip)))
            ->unique()
            ->values();

        if ($ids->isEmpty() && $proposedNips->isEmpty()) {
            return collect();
        }

        return Employee::query()
            ->where(function ($query) use ($ids, $proposedNips): void {
                if ($ids->isNotEmpty()) {
                    $query->whereIn('id', $ids->all());
                }

                if ($proposedNips->isNotEmpty()) {
                    $method = $ids->isNotEmpty() ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('employee_number', $proposedNips->all());
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}
