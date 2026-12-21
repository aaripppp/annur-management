<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentType;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Services\AttendanceRecapSpreadsheet;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceReportExportController extends Controller
{
    public function __invoke(
        Request $request,
        AttendanceRecapService $recapService,
        AttendanceRecapSpreadsheet $spreadsheet,
    ): BinaryFileResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'unit' => ['nullable', 'integer', 'exists:school_units,id'],
            'employment_type' => ['nullable', Rule::enum(EmploymentType::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $period = CarbonImmutable::createFromFormat('!Y-m', $validated['period'], AttendanceRecapPeriod::TIMEZONE);

        if (! $period instanceof CarbonImmutable) {
            abort(422);
        }

        $projection = $recapService->exportProjection(
            actor: $actor,
            year: (int) $period->year,
            month: (int) $period->month,
            schoolUnitId: filled($validated['unit'] ?? null) ? (int) $validated['unit'] : null,
            search: trim((string) ($validated['search'] ?? '')),
            employmentType: filled($validated['employment_type'] ?? null)
                ? EmploymentType::from($validated['employment_type'])
                : null,
        );
        $path = $spreadsheet->create($projection);
        $filename = 'laporan-absensi-'.$projection['period']['year'].'-'
            .str_pad((string) $projection['period']['month'], 2, '0', STR_PAD_LEFT).'.xlsx';

        return response()->download(
            $path,
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend(true);
    }
}
