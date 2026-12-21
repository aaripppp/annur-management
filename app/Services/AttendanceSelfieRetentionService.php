<?php

namespace App\Services;

use App\Models\EmployeeAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class AttendanceSelfieRetentionService
{
    private const MANAGED_PREFIX = 'attendance/selfies';

    /** @var array<string, array{disk:string,path:string,captured_at:string,deleted_at:string,event:string}> */
    private const SIDES = [
        'check-in' => [
            'disk' => 'check_in_selfie_disk',
            'path' => 'check_in_selfie_path',
            'captured_at' => 'check_in_selfie_captured_at',
            'deleted_at' => 'check_in_selfie_deleted_at',
            'event' => 'check-in',
        ],
        'check-out' => [
            'disk' => 'check_out_selfie_disk',
            'path' => 'check_out_selfie_path',
            'captured_at' => 'check_out_selfie_captured_at',
            'deleted_at' => 'check_out_selfie_deleted_at',
            'event' => 'check-out',
        ],
    ];

    /**
     * @return array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}
     */
    public function cleanup(?CarbonImmutable $now = null, bool $dryRun = false): array
    {
        $timezone = (string) config('app.timezone', 'Asia/Jakarta');
        $retentionHours = (int) config('attendance.selfie.retention_hours', 720);
        $chunkSize = (int) config('attendance.selfie.retention_chunk_size', 200);

        if ($retentionHours < 1 || $chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException('Konfigurasi retention selfie absensi tidak valid.');
        }

        $effectiveNow = ($now ?? CarbonImmutable::now($timezone))->setTimezone($timezone);
        $cutoff = $effectiveNow->subHours($retentionHours);
        $summary = $this->emptySummary();

        foreach (self::SIDES as $side => $columns) {
            $this->inspectTimestampAnomalies($side, $columns, $effectiveNow, $chunkSize, $summary);
            $this->processEligibleSide($side, $columns, $effectiveNow, $cutoff, $chunkSize, $dryRun, $summary);
        }

        Log::info('Attendance selfie retention completed.', [
            'dry_run' => $dryRun,
            ...$summary,
        ]);

        return $summary;
    }

    /**
     * @param  array{disk:string,path:string,captured_at:string,deleted_at:string,event:string}  $columns
     * @param  array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}  $summary
     */
    private function inspectTimestampAnomalies(
        string $side,
        array $columns,
        CarbonImmutable $now,
        int $chunkSize,
        array &$summary,
    ): void {
        $this->baseActiveQuery($columns)
            ->whereNull($columns['captured_at'])
            ->select(['id', $columns['path']])
            ->chunkById($chunkSize, function ($attendances) use ($side, $columns, &$summary): void {
                foreach ($attendances as $attendance) {
                    $summary['scanned']++;
                    $summary['skipped']++;
                    $this->logReason('missing_timestamp', $attendance, $side, $attendance->getAttribute($columns['path']));
                }
            });

        $this->baseActiveQuery($columns)
            ->where($columns['captured_at'], '>', $now)
            ->select(['id', $columns['path']])
            ->chunkById($chunkSize, function ($attendances) use ($side, $columns, &$summary): void {
                foreach ($attendances as $attendance) {
                    $summary['scanned']++;
                    $summary['skipped']++;
                    $this->logReason('future_timestamp', $attendance, $side, $attendance->getAttribute($columns['path']));
                }
            });
    }

    /**
     * @param  array{disk:string,path:string,captured_at:string,deleted_at:string,event:string}  $columns
     * @param  array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}  $summary
     */
    private function processEligibleSide(
        string $side,
        array $columns,
        CarbonImmutable $now,
        CarbonImmutable $cutoff,
        int $chunkSize,
        bool $dryRun,
        array &$summary,
    ): void {
        $this->baseActiveQuery($columns)
            ->whereNotNull($columns['captured_at'])
            ->where($columns['captured_at'], '<=', $cutoff)
            ->select([
                'id',
                'employee_id',
                $columns['disk'],
                $columns['path'],
                $columns['captured_at'],
                $columns['deleted_at'],
            ])
            ->chunkById($chunkSize, function ($attendances) use ($side, $columns, $now, $cutoff, $dryRun, &$summary): void {
                $summary['scanned'] += $attendances->count();
                $summary['candidates'] += $attendances->count();
                $expectedDisk = $this->expectedDisk();
                $storage = $this->localStorage($expectedDisk);
                $validated = [];

                foreach ($attendances as $attendance) {
                    $path = $attendance->getAttribute($columns['path']);
                    $disk = $attendance->getAttribute($columns['disk']);
                    $capturedAt = $attendance->getAttribute($columns['captured_at']);

                    if (! is_string($disk) || $disk !== $expectedDisk || ! $storage instanceof FilesystemAdapter) {
                        $summary['skipped']++;
                        $this->logReason('invalid_disk', $attendance, $side, $path);

                        continue;
                    }

                    if (! is_string($path)
                        || ! $capturedAt instanceof \DateTimeInterface
                        || ! $this->isCanonicalPath($path, $attendance->employee_id, $columns['event'], CarbonImmutable::instance($capturedAt))) {
                        $summary['skipped']++;
                        $this->logReason('invalid_path', $attendance, $side, $path);

                        continue;
                    }

                    $safePathFailure = $this->safeLocalPathFailure($storage, $path);

                    if ($safePathFailure !== null) {
                        $summary['skipped']++;
                        $this->logReason($safePathFailure, $attendance, $side, $path);

                        continue;
                    }

                    $validated[] = $attendance;
                }

                $referenceCounts = $this->referenceCounts(
                    collect($validated)
                        ->map(fn (EmployeeAttendance $attendance): string => (string) $attendance->getAttribute($columns['path']))
                        ->all(),
                    $expectedDisk,
                );

                foreach ($validated as $attendance) {
                    $path = (string) $attendance->getAttribute($columns['path']);

                    if (($referenceCounts[$path] ?? 0) !== 1) {
                        $summary['skipped']++;
                        $this->logReason('shared_reference', $attendance, $side, $path);

                        continue;
                    }

                    $result = $this->processCandidate(
                        $attendance,
                        $side,
                        $columns,
                        $storage,
                        $expectedDisk,
                        $now,
                        $cutoff,
                        $dryRun,
                    );
                    $summary[$result]++;
                }
            });
    }

    /**
     * @param  array{disk:string,path:string,captured_at:string,deleted_at:string,event:string}  $columns
     * @return 'deleted'|'reconciled'|'would_delete'|'would_reconcile'|'skipped'|'failed'
     */
    private function processCandidate(
        EmployeeAttendance $candidate,
        string $side,
        array $columns,
        FilesystemAdapter $storage,
        string $expectedDisk,
        CarbonImmutable $now,
        CarbonImmutable $cutoff,
        bool $dryRun,
    ): string {
        try {
            return DB::transaction(function () use ($candidate, $side, $columns, $storage, $expectedDisk, $now, $cutoff, $dryRun): string {
                $attendance = EmployeeAttendance::query()->whereKey($candidate->id)->lockForUpdate()->first();

                if (! $attendance instanceof EmployeeAttendance
                    || $attendance->getAttribute($columns['deleted_at']) !== null
                    || $attendance->getAttribute($columns['disk']) !== $expectedDisk
                    || $attendance->getAttribute($columns['path']) !== $candidate->getAttribute($columns['path'])) {
                    return 'skipped';
                }

                $capturedAt = $attendance->getAttribute($columns['captured_at']);

                if (! $capturedAt instanceof \DateTimeInterface
                    || CarbonImmutable::instance($capturedAt)->gt($cutoff)
                    || CarbonImmutable::instance($capturedAt)->gt($now)) {
                    return 'skipped';
                }

                $path = (string) $attendance->getAttribute($columns['path']);

                try {
                    $exists = $storage->exists($path);
                } catch (Throwable $exception) {
                    $this->logReason('storage_exists_failed', $attendance, $side, $path, $exception);

                    return 'failed';
                }

                if (! $exists) {
                    if ($dryRun) {
                        return 'would_reconcile';
                    }

                    $this->markDeleted($attendance, $columns['deleted_at'], $now);

                    return 'reconciled';
                }

                if ($dryRun) {
                    return 'would_delete';
                }

                try {
                    if (! $storage->delete($path)) {
                        $this->logReason('storage_delete_failed', $attendance, $side, $path);

                        return 'failed';
                    }
                } catch (Throwable $exception) {
                    $this->logReason('storage_delete_failed', $attendance, $side, $path, $exception);

                    return 'failed';
                }

                $this->markDeleted($attendance, $columns['deleted_at'], $now);

                return 'deleted';
            }, 3);
        } catch (Throwable $exception) {
            $this->logReason(
                'database_update_failed',
                $candidate,
                $side,
                $candidate->getAttribute($columns['path']),
                $exception,
            );

            return 'failed';
        }
    }

    /** @param array{disk:string,path:string,captured_at:string,deleted_at:string,event:string} $columns */
    private function baseActiveQuery(array $columns): Builder
    {
        return EmployeeAttendance::query()
            ->whereNotNull($columns['path'])
            ->whereNull($columns['deleted_at']);
    }

    private function expectedDisk(): string
    {
        return (string) config('attendance.selfie.disk', 'local');
    }

    private function markDeleted(EmployeeAttendance $attendance, string $column, CarbonImmutable $deletedAt): void
    {
        $attendance->timestamps = false;
        $attendance->update([$column => $deletedAt]);
    }

    private function localStorage(string $disk): ?FilesystemAdapter
    {
        if (config("filesystems.disks.{$disk}.driver") !== 'local'
            || trim((string) config('attendance.selfie.prefix'), '/') !== self::MANAGED_PREFIX) {
            return null;
        }

        return Storage::disk($disk);
    }

    private function isCanonicalPath(
        string $path,
        int $employeeId,
        string $event,
        CarbonImmutable $capturedAt,
    ): bool {
        $month = preg_quote($capturedAt->setTimezone((string) config('app.timezone', 'Asia/Jakarta'))->format('Y/m'), '~');
        $prefix = preg_quote(self::MANAGED_PREFIX, '~');
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

        return preg_match("~\\A{$prefix}/{$employeeId}/{$month}/{$event}-{$uuid}\\.jpg\\z~D", $path) === 1;
    }

    /** @return 'invalid_path'|'symlink_rejected'|null */
    private function safeLocalPathFailure(FilesystemAdapter $storage, string $path): ?string
    {
        if (str_contains($path, '..')
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || str_starts_with($path, '/')
            || preg_match('/\A[A-Za-z]:/', $path) === 1) {
            return 'invalid_path';
        }

        $rootPath = rtrim($storage->path(''), DIRECTORY_SEPARATOR);
        $filePath = $storage->path($path);
        $currentPath = $rootPath;

        foreach (explode('/', $path) as $segment) {
            $currentPath .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($currentPath)) {
                return 'symlink_rejected';
            }
        }

        $rootRealPath = realpath($rootPath);
        $parentRealPath = realpath(dirname($filePath));

        if ($rootRealPath === false) {
            return 'invalid_path';
        }

        if ($parentRealPath !== false
            && $parentRealPath !== $rootRealPath
            && ! str_starts_with($parentRealPath, $rootRealPath.DIRECTORY_SEPARATOR)) {
            return 'invalid_path';
        }

        return null;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string,int>
     */
    private function referenceCounts(array $paths, string $disk): array
    {
        if ($paths === []) {
            return [];
        }

        $pathSet = array_fill_keys($paths, true);
        $counts = array_fill_keys($paths, 0);
        $attendances = EmployeeAttendance::query()
            ->where(function (Builder $query) use ($paths, $disk): void {
                $query->where(function (Builder $sideQuery) use ($paths, $disk): void {
                    $sideQuery->where('check_in_selfie_disk', $disk)
                        ->whereIn('check_in_selfie_path', $paths);
                })->orWhere(function (Builder $sideQuery) use ($paths, $disk): void {
                    $sideQuery->where('check_out_selfie_disk', $disk)
                        ->whereIn('check_out_selfie_path', $paths);
                });
            })
            ->get([
                'check_in_selfie_disk',
                'check_in_selfie_path',
                'check_out_selfie_disk',
                'check_out_selfie_path',
            ]);

        foreach ($attendances as $attendance) {
            foreach (['check_in', 'check_out'] as $columnPrefix) {
                $path = $attendance->getAttribute($columnPrefix.'_selfie_path');

                if ($attendance->getAttribute($columnPrefix.'_selfie_disk') === $disk
                    && is_string($path)
                    && isset($pathSet[$path])) {
                    $counts[$path]++;
                }
            }
        }

        return $counts;
    }

    private function logReason(
        string $reason,
        EmployeeAttendance $attendance,
        string $side,
        mixed $path,
        ?Throwable $exception = null,
    ): void {
        Log::warning('Attendance selfie retention skipped or failed.', [
            'reason' => $reason,
            'attendance_id' => $attendance->id,
            'side' => $side,
            'path_hash' => is_string($path) ? hash('sha256', $path) : null,
            'exception_class' => $exception === null ? null : $exception::class,
        ]);
    }

    /**
     * @return array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}
     */
    private function emptySummary(): array
    {
        return [
            'scanned' => 0,
            'candidates' => 0,
            'deleted' => 0,
            'reconciled' => 0,
            'would_delete' => 0,
            'would_reconcile' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];
    }
}
