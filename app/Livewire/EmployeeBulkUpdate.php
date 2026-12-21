<?php

namespace App\Livewire;

use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeBulkUpdateApplyService;
use App\Services\EmployeeBulkUpdateArtifactService;
use App\Services\EmployeeBulkUpdatePreviewService;
use App\Services\EmployeeBulkUpdateSpreadsheet;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use OpenSpout\Common\Exception\OpenSpoutException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

#[Layout('layouts.app')]
class EmployeeBulkUpdate extends Component
{
    use WithFileUploads;

    private const ARTIFACT_SESSION_KEY = 'employee_bulk_update_artifact_token';

    public ?TemporaryUploadedFile $file = null;

    public int $step = 1;

    /** @var array<string, mixed> */
    public array $preview = [];

    /** @var array<string, mixed> */
    public array $result = [];

    public function mount(): void
    {
        $this->authorizeAccess();
    }

    public function downloadExport(EmployeeBulkUpdateSpreadsheet $spreadsheet): BinaryFileResponse
    {
        $this->authorizeAccess();
        $path = $spreadsheet->create($this->actor());

        return response()
            ->download($path, 'bulk-update-pegawai.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    public function previewUpdate(
        EmployeeBulkUpdateArtifactService $artifactService,
        EmployeeBulkUpdatePreviewService $previewService,
        EmployeeBulkUpdateSpreadsheet $spreadsheet,
    ): void {
        $this->authorizeAccess();
        $this->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:12288'],
        ], [
            'file.required' => 'File XLSX wajib dipilih.',
            'file.mimes' => 'File harus berformat .xlsx.',
            'file.max' => 'Ukuran file maksimal 12 MB.',
        ]);

        try {
            if ($this->file === null) {
                return;
            }

            $rows = $spreadsheet->read($this->file->getRealPath(), $this->actor());

            if ($rows === []) {
                $this->addError('file', 'File tidak memiliki data pegawai.');

                return;
            }

            $preview = $previewService->preview($rows, $this->actor());
            $this->discardArtifact($artifactService);
            $token = $artifactService->create(
                $this->file->getRealPath(),
                $this->actor()->id,
                session()->getId(),
            );
            session()->put(self::ARTIFACT_SESSION_KEY, $token);
            $this->preview = $preview;
            $this->step = 2;
            $this->reset('file');
            $this->resetValidation();
        } catch (RuntimeException $exception) {
            $this->addError('file', $exception->getMessage());
        } catch (OpenSpoutException) {
            $this->addError('file', 'File XLSX tidak valid atau tidak dapat dibaca.');
        }
    }

    public function downloadErrorReport(
        EmployeeBulkUpdateArtifactService $artifactService,
        EmployeeBulkUpdatePreviewService $previewService,
        EmployeeBulkUpdateSpreadsheet $spreadsheet,
    ): ?StreamedResponse {
        $this->authorizeAccess();
        $token = session()->get(self::ARTIFACT_SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $this->addError('report', 'File preview tidak tersedia. Silakan unggah ulang.');

            return null;
        }

        try {
            if ($this->step === 3) {
                $errors = $artifactService->resultErrors($token, $this->actor()->id, session()->getId());
            } else {
                $path = $artifactService->resolve($token, $this->actor()->id, session()->getId());
                $rows = $spreadsheet->read($path, $this->actor());
                $errors = $previewService->errorRows($rows, $this->actor());
            }

            if ($errors === []) {
                $this->addError('report', 'Tidak ada baris bermasalah dalam file ini.');

                return null;
            }

            return response()->streamDownload(function () use ($errors): void {
                $stream = fopen('php://output', 'wb');

                if ($stream === false) {
                    return;
                }

                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, ['Baris Excel', 'ID Sistem', 'NIP', 'Nama', 'Alasan Error']);

                foreach ($errors as $row) {
                    fputcsv($stream, [
                        (string) $row['row_number'],
                        $this->safeReportValue($row['id_sistem'], true),
                        $this->safeReportValue($row['employee_number'], true),
                        $this->safeReportValue($row['name']),
                        $this->safeReportValue(implode(' | ', $row['errors'])),
                    ]);
                }

                fclose($stream);
            }, 'kesalahan-bulk-update-pegawai.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        } catch (RuntimeException $exception) {
            $this->addError('report', $exception->getMessage());
        } catch (OpenSpoutException) {
            $this->addError('report', 'Laporan kesalahan tidak dapat dibuat. Silakan unggah ulang file.');
        }

        return null;
    }

    public function confirmUpdate(
        EmployeeBulkUpdateApplyService $applyService,
        EmployeeBulkUpdateArtifactService $artifactService,
        EmployeeBulkUpdateSpreadsheet $spreadsheet,
    ): void {
        $this->authorizeAccess();
        $token = session()->get(self::ARTIFACT_SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $this->addError('update', 'File preview tidak tersedia. Silakan unggah ulang.');

            return;
        }

        $claim = null;

        try {
            $claim = $artifactService->claim($token, $this->actor()->id, session()->getId());
            $rows = $spreadsheet->read($claim['path'], $this->actor());
        } catch (RuntimeException $exception) {
            if (is_array($claim)) {
                $artifactService->releaseClaim($token, $claim['claim_id']);
            }

            $this->addError('update', $exception->getMessage());

            return;
        } catch (OpenSpoutException) {
            if (is_array($claim)) {
                $artifactService->releaseClaim($token, $claim['claim_id']);
            }

            $this->addError('update', 'File XLSX tidak valid atau tidak dapat dibaca. Silakan unggah ulang.');

            return;
        }

        try {
            $artifactService->markApplying($token, $claim['claim_id']);
            $applyResult = $applyService->apply($rows, $this->actor());
        } catch (AuthorizationException $exception) {
            $artifactService->releaseClaim($token, $claim['claim_id']);

            throw $exception;
        } catch (Throwable $exception) {
            $artifactService->releaseClaim($token, $claim['claim_id']);
            report($exception);
            $this->addError('update', 'Bulk Update gagal dan seluruh perubahan Ready telah dibatalkan. Silakan coba kembali.');

            return;
        }

        $reportAvailable = true;

        try {
            $artifactService->complete($token, $claim['claim_id'], $applyResult['blocked_rows']);
        } catch (Throwable $exception) {
            $reportAvailable = false;
            report($exception);
        }

        $this->result = [
            'total' => $applyResult['total'],
            'updated' => $applyResult['updated'],
            'unchanged' => $applyResult['unchanged'],
            'blocked' => $applyResult['blocked'],
            'blocked_rows' => array_slice($applyResult['blocked_rows'], 0, EmployeeBulkUpdatePreviewService::ERROR_ROW_LIMIT),
            'shown_blocked_rows' => min($applyResult['blocked'], EmployeeBulkUpdatePreviewService::ERROR_ROW_LIMIT),
            'are_blocked_rows_truncated' => $applyResult['blocked'] > EmployeeBulkUpdatePreviewService::ERROR_ROW_LIMIT,
            'report_available' => $reportAvailable,
        ];
        $this->preview = [];
        $this->step = 3;
        $this->resetValidation();
    }

    public function backToUpload(EmployeeBulkUpdateArtifactService $artifactService): void
    {
        $this->authorizeAccess();
        $this->discardArtifact($artifactService);
        $this->step = 1;
        $this->preview = [];
        $this->result = [];
        $this->reset('file');
        $this->resetValidation();
    }

    public function render(): View
    {
        $this->authorizeAccess();

        return view('livewire.employee-bulk-update');
    }

    private function authorizeAccess(): void
    {
        Gate::authorize('bulkUpdate', Employee::class);
    }

    private function actor(): User
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function discardArtifact(EmployeeBulkUpdateArtifactService $artifactService): void
    {
        $token = session()->pull(self::ARTIFACT_SESSION_KEY);

        if (is_string($token)) {
            $artifactService->delete($token);
        }
    }

    private function safeReportValue(mixed $value, bool $forceText = false): string
    {
        $text = trim((string) $value);

        if ($forceText && $text !== '') {
            return "'{$text}";
        }

        if ($text !== '' && str_contains('=+-@', $text[0])) {
            return "'{$text}";
        }

        return $text;
    }
}
