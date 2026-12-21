<?php

namespace App\Http\Controllers;

use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollSlipService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EmployeePayrollSlipPdfController extends Controller
{
    public function __invoke(Request $request, Payroll $payroll, PayrollSlipService $service): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $slip = $service->forEmployee($actor, $payroll->id);

        $pdf = Pdf::loadView('reports.payroll-slip-pdf', [
            'slip' => $slip,
        ])->setOption([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->setPaper('a4', 'portrait');

        $response = $pdf->download($this->filename($slip));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * @param  array<string, mixed>  $slip
     */
    private function filename(array $slip): string
    {
        $name = Str::of((string) data_get($slip, 'employee.name', 'Pegawai'))
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9]+/', '-')
            ->trim('-')
            ->limit(60, '')
            ->toString();

        if ($name === '') {
            $name = 'Pegawai';
        }

        $period = (string) data_get($slip, 'period.label', '');
        $periodYm = now()->format('Y-m');

        if (preg_match('/^([A-Za-z]+)\s+(\d{4})$/', $period, $matches) === 1) {
            $months = [
                'januari' => '01', 'februari' => '02', 'maret' => '03', 'april' => '04',
                'mei' => '05', 'juni' => '06', 'juli' => '07', 'agustus' => '08',
                'september' => '09', 'oktober' => '10', 'november' => '11', 'desember' => '12',
            ];
            $month = $months[strtolower($matches[1])] ?? null;
            if ($month !== null) {
                $periodYm = $matches[2].'-'.$month;
            }
        }

        return 'Slip-Gaji-'.$name.'-'.$periodYm.'.pdf';
    }
}
