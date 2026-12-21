<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentType;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Support\AttendanceRecapPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AttendanceReportPdfController extends Controller
{
    private const MAX_EMPLOYEES = 2000;

    public function __invoke(Request $request, AttendanceRecapService $recapService): Response
    {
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

        if (($projection['employee_count'] ?? 0) > self::MAX_EMPLOYEES) {
            throw ValidationException::withMessages([
                'pdf' => 'Jumlah pegawai terlalu besar untuk dicetak sebagai PDF. Perkecil filter terlebih dahulu.',
            ]);
        }

        $rowsByCategory = [
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL => [],
            AttendanceRecapService::EXPORT_CATEGORY_SECURITY => [],
        ];

        foreach ($projection['chunks'] as $chunk) {
            foreach ($chunk as $row) {
                $category = $row['export_category'] ?? null;

                if (! is_string($category) || ! array_key_exists($category, $rowsByCategory)) {
                    throw new RuntimeException('Kategori export pada projection tidak valid.');
                }

                $rowsByCategory[$category][] = $row;
            }
        }

        unset($projection['chunks']);

        $filename = 'laporan-absensi-'.$projection['period']['year'].'-'
            .str_pad((string) $projection['period']['month'], 2, '0', STR_PAD_LEFT).'.pdf';

        return Pdf::loadView('reports.attendance-report-pdf', [
            'projection' => $projection,
            'rowsByCategory' => $rowsByCategory,
        ])->setOption([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->setPaper([0, 0, 935.43, 612.28])
            ->stream($filename);
    }
}
