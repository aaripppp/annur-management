<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ThrSlipService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ThrSlipPdfController extends Controller
{
    public function __invoke(Request $request, int $transaction, ThrSlipService $service): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        try {
            $slip = $service->official($actor, $transaction);
        } catch (ValidationException) {
            abort(403, 'Slip THR belum tersedia untuk transaksi ini.');
        }

        $pdf = Pdf::loadView('reports.thr-slip-pdf', [
            'slip' => $slip,
        ])->setOption([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->setPaper('a4', 'portrait');

        $response = $pdf->download($slip['filename']);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
