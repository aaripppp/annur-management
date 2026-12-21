<?php

namespace App\Livewire;

use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeImportArtifactException;
use App\Services\EmployeeImportArtifactService;
use App\Services\EmployeeImportPreviewService;
use App\Services\EmployeeImportService;
use App\Services\EmployeeImportSpreadsheet;
use App\Services\EmployeeUnifiedTemplateSpreadsheet;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
class EmployeeImport extends Component
{
    use WithFileUploads;

    private const ARTIFACT_SESSION_KEY = 'employee_import_artifact_token';

    public ?TemporaryUploadedFile $file = null;

    public int $step = 1;

    /** @var array<string, mixed> */
    public array $preview = [];

    /** @var array<string, int> */
    public array $result = [];

    public string $templateUnitFilter = '';

    public bool $isConfirmationOpen = false;

    public function mount(): void
    {
        $this->authorizeAccess();
    }

    public function downloadTemplate(EmployeeImportSpreadsheet $spreadsheet): BinaryFileResponse
    {
        $this->authorizeAccess();
        $path = $spreadsheet->createTemplate();

        return $this->downloadResponse($path, 'template-import-pegawai.xlsx');
    }

    public function downloadEmptyTemplate(EmployeeUnifiedTemplateSpreadsheet $spreadsheet): BinaryFileResponse
    {
        $this->authorizeAccess();

        return $this->downloadResponse(
            $spreadsheet->createEmpty($this->actor()),
            'template-pegawai-terpadu-kosong.xlsx',
        );
    }

    public function downloadFilledTemplate(EmployeeUnifiedTemplateSpreadsheet $spreadsheet): BinaryFileResponse
    {
        $this->authorizeAccess();
        $this->validate([
            'templateUnitFilter' => ['nullable', 'integer'],
        ], [
            'templateUnitFilter.integer' => 'Filter unit tidak valid.',
        ]);
        $unit = $this->templateUnitFilter === ''
            ? null
            : SchoolUnit::query()->find((int) $this->templateUnitFilter);

        if ($this->templateUnitFilter !== '' && $unit === null) {
            throw ValidationException::withMessages([
                'templateUnitFilter' => 'Unit yang dipilih tidak tersedia.',
            ]);
        }

        return $this->downloadResponse(
            $spreadsheet->createFilled($this->actor(), $unit),
            'Template-Pegawai-'.$this->templateFilenameSuffix($unit).'.xlsx',
        );
    }

    public function previewImport(
        EmployeeImportArtifactService $artifactService,
        EmployeeImportSpreadsheet $spreadsheet,
        EmployeeImportPreviewService $previewService,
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
            $rows = $spreadsheet->read($this->file->getRealPath());

            if ($rows === []) {
                $this->addError('file', 'File tidak memiliki data pegawai.');

                return;
            }

            $preview = $previewService->preview($rows, $this->actor());
            $integrityHash = $preview['integrity_hash'];
            unset($preview['integrity_hash']);
            $this->preview = $preview;
            $this->discardArtifact($artifactService);
            $token = $artifactService->create(
                $this->file->getRealPath(),
                (int) auth()->id(),
                session()->getId(),
                $integrityHash,
            );
            session()->put(self::ARTIFACT_SESSION_KEY, $token);
            $this->step = 2;
            $this->reset('file');
        } catch (RuntimeException $exception) {
            $this->addError('file', $exception->getMessage());
        } catch (OpenSpoutException) {
            $this->addError('file', 'File XLSX tidak valid atau tidak dapat dibaca.');
        }
    }

    public function confirmImport(
        EmployeeImportArtifactService $artifactService,
        EmployeeImportPreviewService $previewService,
        EmployeeImportService $importService,
        EmployeeImportSpreadsheet $spreadsheet,
    ): void {
        $this->authorizeAccess();
        $token = session()->get(self::ARTIFACT_SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $this->addError('import', 'File preview tidak tersedia. Silakan unggah ulang.');

            return;
        }

        $stalePreviewDetected = false;

        try {
            $result = $artifactService->withArtifact(
                $token,
                (int) auth()->id(),
                session()->getId(),
                function (string $path, ?string $expectedIntegrityHash) use ($importService, $previewService, $spreadsheet, &$stalePreviewDetected): array {
                    $rows = $spreadsheet->read($path);
                    $latestPreview = $previewService->preview($rows, $this->actor());
                    $latestIntegrityHash = $latestPreview['integrity_hash'];
                    unset($latestPreview['integrity_hash']);

                    if (($latestPreview['has_errors'] ?? true)
                        || ($latestPreview['summary']['total'] ?? 0) === 0
                        || $expectedIntegrityHash === null
                        || ! hash_equals($expectedIntegrityHash, $latestIntegrityHash)) {
                        $this->preview = $latestPreview;
                        $stalePreviewDetected = true;

                        throw ValidationException::withMessages([
                            'import' => 'Data berubah sejak preview. Periksa hasil validasi terbaru sebelum mengunggah ulang.',
                        ]);
                    }

                    return $importService->import($path, $this->actor(), $expectedIntegrityHash);
                },
                consume: true,
            );
            $this->result = $result;
            $artifactService->delete($token);
            session()->forget(self::ARTIFACT_SESSION_KEY);
            $this->preview = [];
            $this->isConfirmationOpen = false;
            $this->step = 3;
        } catch (EmployeeImportArtifactException $exception) {
            $this->addError('import', $exception->getMessage());
        } catch (OpenSpoutException) {
            $this->addError('import', 'File XLSX tidak valid atau tidak dapat dibaca. Silakan unggah ulang.');
        } catch (ValidationException) {
            $this->addError('import', $stalePreviewDetected
                ? 'Data berubah sejak preview. Periksa hasil validasi terbaru sebelum mengunggah ulang.'
                : 'Import dibatalkan karena validasi terbaru menemukan data bermasalah. Tidak ada data yang disimpan.');
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('import', 'Import gagal dan seluruh perubahan telah dibatalkan. Silakan coba kembali.');
        }
    }

    public function downloadErrorReport(
        EmployeeImportArtifactService $artifactService,
        EmployeeImportPreviewService $previewService,
        EmployeeImportSpreadsheet $spreadsheet,
    ): ?StreamedResponse {
        $this->authorizeAccess();
        $token = session()->get(self::ARTIFACT_SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $this->addError('import', 'File preview tidak tersedia. Silakan unggah ulang.');

            return null;
        }

        try {
            $errorRows = $artifactService->withArtifact(
                $token,
                (int) auth()->id(),
                session()->getId(),
                fn (string $path): array => $previewService->errorRows($spreadsheet->read($path), $this->actor()),
            );

            if ($errorRows === []) {
                $this->addError('import', 'Tidak ada kesalahan yang dapat diunduh dari file ini.');

                return null;
            }

            return response()->streamDownload(function () use ($errorRows): void {
                $stream = fopen('php://output', 'wb');

                if ($stream === false) {
                    return;
                }

                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, ['Baris Excel', 'NIP', 'Nama', 'Alasan Error']);

                foreach ($errorRows as $row) {
                    fputcsv($stream, [
                        (string) $row['row_number'],
                        $this->safeSpreadsheetValue($row['employee_number'], forceText: true),
                        $this->safeSpreadsheetValue($row['name']),
                        $this->safeSpreadsheetValue(implode(' | ', $row['errors'])),
                    ]);
                }

                fclose($stream);
            }, 'kesalahan-import-pegawai.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        } catch (EmployeeImportArtifactException $exception) {
            $this->addError('import', $exception->getMessage());
        } catch (OpenSpoutException|RuntimeException) {
            $this->addError('import', 'Laporan kesalahan tidak dapat dibuat. Silakan unggah ulang file.');
        }

        return null;
    }

    public function backToUpload(EmployeeImportArtifactService $artifactService): void
    {
        $this->authorizeAccess();
        $this->discardArtifact($artifactService);
        $this->step = 1;
        $this->preview = [];
        $this->result = [];
        $this->isConfirmationOpen = false;
        $this->reset('file');
        $this->resetValidation();
    }

    public function openConfirmation(): void
    {
        $this->authorizeAccess();

        if (($this->preview['has_errors'] ?? true) || ($this->preview['summary']['total'] ?? 0) === 0) {
            $this->addError('import', 'Konfirmasi hanya tersedia setelah seluruh data valid.');

            return;
        }

        $this->isConfirmationOpen = true;
    }

    public function closeConfirmation(): void
    {
        $this->authorizeAccess();
        $this->isConfirmationOpen = false;
    }

    public function render(): View
    {
        $this->authorizeAccess();

        return view('livewire.employee-import', [
            'templateSchoolUnits' => SchoolUnit::query()
                ->orderByDesc('is_active')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
        ]);
    }

    private function authorizeAccess(): void
    {
        Gate::authorize('import', Employee::class);
    }

    private function actor(): User
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function downloadResponse(string $path, string $filename): BinaryFileResponse
    {
        return response()
            ->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ])
            ->deleteFileAfterSend(true);
    }

    private function templateFilenameSuffix(?SchoolUnit $unit): string
    {
        if ($unit === null) {
            return 'Semua-Unit';
        }

        $suffix = trim(preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($unit->displayLabel())) ?? '', '-');

        return $suffix !== '' ? $suffix : 'Unit-'.$unit->id;
    }

    private function discardArtifact(EmployeeImportArtifactService $artifactService): void
    {
        $token = session()->pull(self::ARTIFACT_SESSION_KEY);

        if (is_string($token)) {
            $artifactService->delete($token);
        }
    }

    private function safeSpreadsheetValue(mixed $value, bool $forceText = false): string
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
