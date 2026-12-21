<?php

namespace App\Services;

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\WorkShift;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceGroupAllowedShiftService
{
    /**
     * Return every shift that is explicitly allowed for the group, including
     * historically linked shifts that have since been deactivated.
     *
     * @return Collection<int, WorkShift>
     */
    public function allowedShifts(int $groupId): Collection
    {
        $group = AttendanceGroup::query()->find($groupId);

        if (! $group instanceof AttendanceGroup) {
            return collect();
        }

        return $group->allowedShifts()
            ->with('schoolUnit:id,code,name')
            ->orderByPivot('sort_order')
            ->orderBy('work_shifts.id')
            ->get();
    }

    /**
     * Fingerprint the current persisted configuration so concurrent admin
     * sessions cannot silently overwrite each other.
     */
    public function stateVersion(int $groupId): string
    {
        $rows = DB::table('attendance_group_allowed_shifts')
            ->where('attendance_group_id', $groupId)
            ->orderBy('sort_order')
            ->orderBy('work_shift_id')
            ->get(['work_shift_id', 'sort_order'])
            ->map(fn (object $row): array => [
                'shift_id' => (int) $row->work_shift_id,
                'sort_order' => (int) $row->sort_order,
            ])
            ->all();

        return $this->stateVersionForRows($rows);
    }

    /**
     * Atomically persist the allow-list for a shift-mode attendance group.
     *
     * Existing inactive links are preserved unless the admin explicitly
     * releases them, so historical configuration never disappears silently.
     *
     * @param  list<int|string>  $allowedShiftIds
     * @param  list<int|string>  $releasedShiftIds
     */
    public function sync(
        int $groupId,
        array $allowedShiftIds,
        array $releasedShiftIds,
        string $expectedStateVersion,
    ): void {
        $this->persist(
            $groupId,
            $allowedShiftIds,
            $releasedShiftIds,
            $expectedStateVersion,
            false,
        );
    }

    /**
     * Persist an explicit complete order. The ordered list must contain every
     * retained existing link and every newly allowed shift exactly once.
     *
     * @param  list<int|string>  $orderedAllowedShiftIds
     * @param  list<int|string>  $releasedShiftIds
     */
    public function syncOrdered(
        int $groupId,
        array $orderedAllowedShiftIds,
        array $releasedShiftIds,
        string $expectedStateVersion,
    ): void {
        $normalizedIds = $this->normalizeIds($orderedAllowedShiftIds);

        if (count($normalizedIds) !== count($orderedAllowedShiftIds)) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Daftar urutan shift tidak boleh berisi ID duplikat atau tidak valid.',
            ]);
        }

        $this->persist(
            $groupId,
            $normalizedIds,
            $releasedShiftIds,
            $expectedStateVersion,
            true,
        );
    }

    /**
     * @param  list<int|string>  $allowedShiftIds
     * @param  list<int|string>  $releasedShiftIds
     */
    private function persist(
        int $groupId,
        array $allowedShiftIds,
        array $releasedShiftIds,
        string $expectedStateVersion,
        bool $usesExplicitOrder,
    ): void {
        DB::transaction(function () use (
            $groupId,
            $allowedShiftIds,
            $releasedShiftIds,
            $expectedStateVersion,
            $usesExplicitOrder,
        ): void {
            $group = AttendanceGroup::query()->lockForUpdate()->find($groupId);

            if (! $group instanceof AttendanceGroup) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Kelompok absensi tidak ditemukan.',
                ]);
            }

            if (! $group->is_active || $group->schedule_mode !== AttendanceScheduleMode::Shift) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Shift yang diizinkan hanya dapat diatur untuk kelompok aktif dengan mode shift.',
                ]);
            }

            $existingRows = DB::table('attendance_group_allowed_shifts')
                ->where('attendance_group_id', $group->id)
                ->orderBy('sort_order')
                ->orderBy('work_shift_id')
                ->lockForUpdate()
                ->get(['work_shift_id', 'sort_order'])
                ->map(fn (object $row): array => [
                    'shift_id' => (int) $row->work_shift_id,
                    'sort_order' => (int) $row->sort_order,
                ])
                ->all();
            $existingIds = array_column($existingRows, 'shift_id');

            if (! hash_equals($this->stateVersionForRows($existingRows), $expectedStateVersion)) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Konfigurasi shift telah berubah. Muat ulang halaman lalu simpan kembali.',
                ]);
            }

            $allowedShiftIds = $this->normalizeIds($allowedShiftIds);
            $releasedShiftIds = $this->normalizeIds($releasedShiftIds);

            if (array_intersect($allowedShiftIds, $releasedShiftIds) !== []) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Shift tidak dapat dipilih dan dilepas pada saat yang sama.',
                ]);
            }

            if (array_diff($releasedShiftIds, $existingIds) !== []) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Shift yang dilepas bukan bagian dari konfigurasi kelompok ini.',
                ]);
            }

            $referencedIds = collect([...$existingIds, ...$allowedShiftIds, ...$releasedShiftIds])
                ->unique()
                ->values()
                ->all();
            $shifts = WorkShift::query()->whereKey($referencedIds)->get()->keyBy('id');

            if ($shifts->count() !== count($referencedIds)) {
                throw ValidationException::withMessages([
                    'allowed_shifts' => 'Sebagian shift tidak ditemukan.',
                ]);
            }

            foreach ($allowedShiftIds as $shiftId) {
                $shift = $shifts->get($shiftId);

                if (! $shift instanceof WorkShift) {
                    throw ValidationException::withMessages([
                        'allowed_shifts' => 'Sebagian shift tidak ditemukan.',
                    ]);
                }

                if (! $shift->is_active && ! in_array($shiftId, $existingIds, true)) {
                    throw ValidationException::withMessages([
                        'allowed_shifts' => 'Shift nonaktif tidak dapat ditambahkan sebagai izin baru.',
                    ]);
                }
            }

            foreach ($releasedShiftIds as $shiftId) {
                $shift = $shifts->get($shiftId);

                if ($shift instanceof WorkShift && $shift->is_active) {
                    throw ValidationException::withMessages([
                        'allowed_shifts' => 'Shift aktif tidak dapat dilepas sebagai riwayat konfigurasi.',
                    ]);
                }
            }

            $retainedIds = collect($existingIds)
                ->reject(fn (int $id): bool => in_array($id, $releasedShiftIds, true))
                ->reject(function (int $id) use ($shifts, $allowedShiftIds): bool {
                    $shift = $shifts->get($id);

                    return $shift instanceof WorkShift
                        && $shift->is_active
                        && ! in_array($id, $allowedShiftIds, true);
                })
                ->values()
                ->all();
            $newIds = array_values(array_diff($allowedShiftIds, $existingIds));

            if ($usesExplicitOrder) {
                $expectedFinalIds = collect([...$retainedIds, ...$newIds])
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                $submittedFinalIds = collect($allowedShiftIds)
                    ->sort()
                    ->values()
                    ->all();

                if ($submittedFinalIds !== $expectedFinalIds) {
                    throw ValidationException::withMessages([
                        'allowed_shifts' => 'Daftar urutan harus memuat seluruh shift yang tetap terhubung.',
                    ]);
                }

                $finalIds = $allowedShiftIds;
            } else {
                $newIds = WorkShift::query()
                    ->whereKey($newIds)
                    ->orderBy('start_time')
                    ->orderBy('ends_next_day')
                    ->orderBy('end_time')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();
                $finalIds = [...$retainedIds, ...$newIds];
            }

            $syncPayload = [];

            foreach (array_values($finalIds) as $index => $shiftId) {
                $syncPayload[$shiftId] = ['sort_order' => $index + 1];
            }

            $group->allowedShifts()->sync($syncPayload);
        });
    }

    /** @param list<int|string> $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        return collect($ids)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /** @param list<array{shift_id: int, sort_order: int}> $rows */
    private function stateVersionForRows(array $rows): string
    {
        return hash('sha256', collect($rows)
            ->map(fn (array $row): string => $row['shift_id'].':'.$row['sort_order'])
            ->implode(','));
    }
}
