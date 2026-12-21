<?php

namespace App\Livewire;

use App\Services\AttendanceSelfieCleanupCoordinator;
use App\Services\AttendanceSelfieRetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app')]
class AttendanceSelfieMaintenance extends Component
{
    public const ABILITY = 'manage-attendance-selfie-retention';

    private const STALE_PREVIEW_MESSAGE = 'Pratinjau sudah kedaluwarsa. Silakan cek foto kembali.';

    private const LOCK_BUSY_MESSAGE = 'Pembersihan sedang berjalan. Coba lagi setelah selesai.';

    private const PREVIEW_REQUIRED_MESSAGE = 'Jalankan pratinjau foto kedaluwarsa sebelum menghapus.';

    private const CONFIRMATION_REQUIRED_MESSAGE = 'Konfirmasi penghapusan diperlukan sebelum menjalankan pembersihan.';

    private const NO_CANDIDATES_MESSAGE = 'Tidak ada foto kedaluwarsa yang perlu dihapus atau direkonsiliasi.';

    #[Locked]
    public int $retentionHours = 720;

    /** @var array{scanned:int,candidates:int,deleted:int,reconciled:int,would_delete:int,would_reconcile:int,skipped:int,failed:int}|array{} */
    #[Locked]
    public array $preview = [];

    #[Locked]
    public int $previewedAt = 0;

    #[Locked]
    public string $lastCheckedAt = '';

    #[Locked]
    public string $errorMessage = '';

    #[Locked]
    public bool $confirmationOpen = false;

    /** @var array{deleted:int,reconciled:int,skipped:int,failed:int,duration_seconds:float,finished_at:string}|array{} */
    #[Locked]
    public array $lastResult = [];

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
        $this->retentionHours = (int) config('attendance.selfie.retention_hours', 720);
    }

    public function checkExpiredSelfies(AttendanceSelfieRetentionService $retentionService): void
    {
        $this->authorize(self::ABILITY);

        $this->resetPreviewState();

        try {
            $summary = $retentionService->cleanup(dryRun: true);
        } catch (Throwable $exception) {
            report($exception);
            $this->errorMessage = 'Pemeriksaan foto kedaluwarsa gagal dijalankan. Silakan coba lagi.';

            return;
        }

        $this->preview = [
            'scanned' => (int) ($summary['scanned'] ?? 0),
            'candidates' => (int) ($summary['candidates'] ?? 0),
            'deleted' => (int) ($summary['deleted'] ?? 0),
            'reconciled' => (int) ($summary['reconciled'] ?? 0),
            'would_delete' => (int) ($summary['would_delete'] ?? 0),
            'would_reconcile' => (int) ($summary['would_reconcile'] ?? 0),
            'skipped' => (int) ($summary['skipped'] ?? 0),
            'failed' => (int) ($summary['failed'] ?? 0),
        ];
        $this->previewedAt = $this->now()->getTimestamp();
        $this->lastCheckedAt = $this->now()->format('d/m/Y H.i').' WIB';
    }

    public function openConfirmation(): void
    {
        $this->authorize(self::ABILITY);

        $this->confirmationOpen = false;
        $this->errorMessage = '';

        if ($this->preview === [] || $this->previewedAt <= 0) {
            $this->errorMessage = self::PREVIEW_REQUIRED_MESSAGE;

            return;
        }

        if (! $this->previewIsFresh()) {
            $this->invalidatePreview();
            $this->errorMessage = self::STALE_PREVIEW_MESSAGE;

            return;
        }

        if ($this->candidateCount() <= 0) {
            $this->errorMessage = self::NO_CANDIDATES_MESSAGE;

            return;
        }

        $this->confirmationOpen = true;
    }

    public function cancelConfirmation(): void
    {
        $this->authorize(self::ABILITY);

        $this->confirmationOpen = false;
    }

    public function executeCleanup(
        AttendanceSelfieRetentionService $retentionService,
        AttendanceSelfieCleanupCoordinator $coordinator,
    ): void {
        $this->authorize(self::ABILITY);

        if (! $this->confirmationOpen) {
            $this->errorMessage = self::CONFIRMATION_REQUIRED_MESSAGE;

            return;
        }

        $this->confirmationOpen = false;
        $this->errorMessage = '';

        if ($this->preview === [] || $this->previewedAt <= 0) {
            $this->errorMessage = self::PREVIEW_REQUIRED_MESSAGE;

            return;
        }

        if (! $this->previewIsFresh()) {
            $this->invalidatePreview();
            $this->errorMessage = self::STALE_PREVIEW_MESSAGE;

            return;
        }

        if ($this->candidateCount() <= 0) {
            $this->errorMessage = self::NO_CANDIDATES_MESSAGE;

            return;
        }

        $startedAt = microtime(true);

        try {
            $outcome = $coordinator->run(fn (): array => $retentionService->cleanup(dryRun: false));
        } catch (Throwable $exception) {
            report($exception);
            // A partial run may already have deleted files, so never keep a
            // preview that could be used to claim a clean result.
            $this->invalidatePreview();
            $this->errorMessage = 'Penghapusan foto kedaluwarsa gagal dijalankan. Silakan cek foto kembali.';

            return;
        }

        if (! $outcome['acquired']) {
            $this->errorMessage = self::LOCK_BUSY_MESSAGE;

            return;
        }

        $summary = $outcome['result'] ?? [];

        $this->lastResult = [
            'deleted' => (int) ($summary['deleted'] ?? 0),
            'reconciled' => (int) ($summary['reconciled'] ?? 0),
            'skipped' => (int) ($summary['skipped'] ?? 0),
            'failed' => (int) ($summary['failed'] ?? 0),
            'duration_seconds' => round(microtime(true) - $startedAt, 1),
            'finished_at' => $this->now()->format('d/m/Y H.i').' WIB',
        ];

        $this->invalidatePreview();
    }

    public function render(): View
    {
        $candidateCount = $this->candidateCount();
        $previewFresh = $this->previewIsFresh();

        return view('livewire.attendance-selfie-maintenance', [
            'candidateCount' => $candidateCount,
            'previewFresh' => $previewFresh,
            'canCleanup' => $this->preview !== []
                && $this->errorMessage === ''
                && $previewFresh
                && $candidateCount > 0,
        ]);
    }

    private function resetPreviewState(): void
    {
        $this->preview = [];
        $this->previewedAt = 0;
        $this->lastCheckedAt = '';
        $this->errorMessage = '';
        $this->confirmationOpen = false;
    }

    private function invalidatePreview(): void
    {
        $this->preview = [];
        $this->previewedAt = 0;
        $this->lastCheckedAt = '';
        $this->confirmationOpen = false;
    }

    private function previewIsFresh(): bool
    {
        if ($this->previewedAt <= 0) {
            return false;
        }

        $ttl = max(1, (int) config('attendance.selfie.preview_ttl_seconds', 5 * 60));

        return ($this->now()->getTimestamp() - $this->previewedAt) <= $ttl;
    }

    private function candidateCount(): int
    {
        return (int) ($this->preview['would_delete'] ?? 0) + (int) ($this->preview['would_reconcile'] ?? 0);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'));
    }
}
