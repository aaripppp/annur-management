<?php

namespace App\Console\Commands;

use App\Services\AttendanceSelfieCleanupCoordinator;
use App\Services\AttendanceSelfieRetentionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('attendance:cleanup-expired-selfies {--dry-run : Inspect eligible selfies without deleting files or updating metadata}')]
#[Description('Delete attendance selfies after their configured retention period')]
class CleanupExpiredAttendanceSelfies extends Command
{
    public function handle(
        AttendanceSelfieRetentionService $retentionService,
        AttendanceSelfieCleanupCoordinator $coordinator,
    ): int {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            try {
                $summary = $retentionService->cleanup(dryRun: true);
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error('Cleanup selfie absensi gagal sebelum batch selesai.');

                return self::FAILURE;
            }

            $this->displaySummary(true, $summary);

            return $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
        }

        try {
            $outcome = $coordinator->run(fn (): array => $retentionService->cleanup(dryRun: false));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Cleanup selfie absensi gagal sebelum batch selesai.');

            return self::FAILURE;
        }

        if (! $outcome['acquired']) {
            $this->components->warn('Pembersihan sedang berjalan. Coba lagi setelah selesai.');

            return self::FAILURE;
        }

        $summary = $outcome['result'] ?? [];

        $this->displaySummary(false, $summary);

        return ($summary['failed'] ?? 0) === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}  $summary
     */
    private function displaySummary(bool $dryRun, array $summary): void
    {
        $this->components->info(sprintf(
            '%sScanned: %d. Candidates: %d. Deleted: %d. Reconciled: %d. Would delete: %d. Would reconcile: %d. Skipped: %d. Failed: %d.',
            $dryRun ? '[DRY RUN] ' : '',
            $summary['scanned'],
            $summary['candidates'],
            $summary['deleted'],
            $summary['reconciled'],
            $summary['would_delete'],
            $summary['would_reconcile'],
            $summary['skipped'],
            $summary['failed'],
        ));
    }
}
