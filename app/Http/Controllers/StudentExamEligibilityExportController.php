<?php

namespace App\Http\Controllers;

use App\Enums\SchoolLevel;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentCategory;
use App\Services\StudentExamEligibilityReportService;
use App\Services\StudentExamEligibilityReportSpreadsheet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StudentExamEligibilityExportController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        Request $request,
        StudentExamEligibilityReportService $reportService,
        StudentExamEligibilityReportSpreadsheet $spreadsheet,
    ): BinaryFileResponse {
        Gate::authorize('viewAny', Student::class);

        $validated = $request->validate($this->rules());
        $this->validateCrossFieldFilters($validated);

        $report = $reportService->generate(
            $request->user(),
            $validated['search'] ?? '',
            $validated['jenjang'] ?? '',
            isset($validated['kelas']) ? (int) $validated['kelas'] : null,
            $validated['kategori'] ?? '',
            $validated['status'] ?? '',
            isset($validated['tahun']) ? (int) $validated['tahun'] : null,
        );

        $path = $spreadsheet->create($report);
        $yearSuffix = $report['academic_year'] !== null
            ? str_replace('/', '-', $report['academic_year'])
            : 'semua';
        $filename = 'laporan-kelayakan-ujian-'.$yearSuffix.'.xlsx';

        return response()->download(
            $path,
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'jenjang' => ['nullable', Rule::enum(SchoolLevel::class)],
            'kelas' => ['nullable', 'integer', 'exists:school_classes,id'],
            'kategori' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['eligible', 'not_eligible'])],
            'tahun' => ['nullable', 'integer', 'exists:academic_years,id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function validateCrossFieldFilters(array $validated): void
    {
        $errors = [];

        if (! empty($validated['jenjang']) && ! empty($validated['kelas'])) {
            $level = SchoolLevel::from($validated['jenjang']);
            $class = SchoolClass::query()->find((int) $validated['kelas']);

            if ($class === null || ! in_array($class->level, $level->classLevels(), true)) {
                $errors['kelas'] = 'Kelas yang dipilih tidak sesuai dengan jenjang yang dipilih.';
            }
        }

        if (! empty($validated['kategori']) && $validated['kategori'] !== 'normal') {
            $exists = StudentCategory::query()
                ->where('code', $validated['kategori'])
                ->where('is_active', true)
                ->exists();

            if (! $exists) {
                $errors['kategori'] = 'Kategori siswa yang dipilih tidak valid.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
