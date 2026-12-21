<?php

namespace App\Http\Controllers;

use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollSlipService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PayrollSlipPdfController extends Controller
{
    public function __invoke(Request $request, Payroll $payroll, PayrollSlipService $service): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $validated = $request->validate([
            'mode' => ['nullable', Rule::in(['print', 'download'])],
        ]);
        $mode = $validated['mode'] ?? 'print';
        try {
            $slip = $service->official($actor, $payroll->id);
        } catch (ValidationException) {
            abort(403, 'Slip gaji resmi belum tersedia untuk payroll ini.');
        }
        $pdf = Pdf::loadView('reports.payroll-slip-pdf', [
            'slip' => $slip,
        ])->setOption([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->setPaper('a4', 'portrait');
        $response = $mode === 'download'
            ? $pdf->download($slip['filename'])
            : $pdf->stream($slip['filename']);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
