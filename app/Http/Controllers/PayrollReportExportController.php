<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PayrollReportService;
use App\Services\PayrollReportSpreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PayrollReportExportController extends Controller
{
    public function __invoke(
        Request $request,
        PayrollReportService $service,
        PayrollReportSpreadsheet $spreadsheet,
    ): BinaryFileResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'unit' => ['nullable', 'integer', 'exists:school_units,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:final,draft,all'],
        ]);

        $period = CarbonImmutable::createFromFormat('!Y-m', $validated['period'], 'Asia/Jakarta');
        if (! $period instanceof CarbonImmutable) {
            abort(422);
        }

        $report = $service->exportData(
            $actor,
            (int) $period->year,
            (int) $period->month,
            isset($validated['unit']) ? (int) $validated['unit'] : null,
            $validated['search'] ?? null,
            $validated['status'] ?? PayrollReportService::STATUS_FINAL,
        );

        $file = $spreadsheet->create($report);
        $filename = 'Laporan-Payroll-'.$period->format('Y-m').'.xlsx';

        return response()->download($file, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
