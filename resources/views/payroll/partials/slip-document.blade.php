<style>
    .payroll-slip-document { color: #1f2937; background: #fff; font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9pt; line-height: 1.12; }
    .payroll-slip-document * { box-sizing: border-box; }
    .payroll-slip-header { width: 100%; border-collapse: collapse; border-bottom: 1.5pt solid #0f766e; margin-bottom: 3pt; }
    .payroll-slip-header td { padding: 0 0 2pt; vertical-align: middle; }
    .payroll-slip-logo { width: 35pt; height: auto; }
    .payroll-slip-school { font-size: 14pt; font-weight: 700; color: #0f5e59; letter-spacing: .2pt; }
    .payroll-slip-system { margin-top: 1pt; color: #6b7280; font-size: 7.5pt; }
    .payroll-slip-title { margin: 0; text-align: center; color: #111827; font-size: 15pt; line-height: 1.05; font-weight: 700; letter-spacing: .7pt; }
    .payroll-slip-period { margin: 1pt 0 3pt; text-align: center; color: #4b5563; font-size: 8pt; line-height: 1.1; }
    .payroll-slip-identity { width: 100%; margin-bottom: 2pt; border-collapse: collapse; background: #f8fafc; }
    .payroll-slip-identity td { width: 50%; padding: 1.5pt 4pt; vertical-align: top; border-bottom: .5pt solid #e5e7eb; }
    .payroll-slip-label { display: inline-block; width: 48pt; color: #6b7280; font-size: 7.5pt; }
    .payroll-slip-value { font-weight: 600; }
    .payroll-slip-section { margin-top: 2pt; page-break-inside: auto; }
    .payroll-slip-section-title { padding: 2pt 4pt; font-size: 8.5pt; line-height: 1.05; font-weight: 700; letter-spacing: .2pt; }
    .payroll-slip-section-title.earning { color: #166534; background: #dcfce7; }
    .payroll-slip-section-title.deduction { color: #991b1b; background: #fee2e2; }
    .payroll-slip-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .payroll-slip-table thead { display: table-header-group; }
    .payroll-slip-table tr { page-break-inside: avoid; }
    .payroll-slip-table th, .payroll-slip-table td { border: .5pt solid #d1d5db; padding: .5pt 3pt; vertical-align: top; word-wrap: break-word; }
    .payroll-slip-table th { background: #f3f4f6; color: #374151; font-size: 7.5pt; line-height: 1.05; text-align: center; }
    .payroll-slip-table td { font-size: 8.25pt; line-height: 1.08; }
    .payroll-slip-col-no { width: 6%; text-align: center; }
    .payroll-slip-col-component { width: 42%; }
    .payroll-slip-col-calculation { width: 29%; }
    .payroll-slip-col-amount { width: 23%; text-align: right; white-space: nowrap; }
    .payroll-slip-calculation { color: #4b5563; font-size: 7.75pt; }
    .payroll-slip-adjusted { display: inline; margin-left: 2pt; color: #92400e; font-size: 7pt; font-style: italic; }
    .payroll-slip-empty { color: #6b7280; text-align: center; font-style: italic; }
    .payroll-slip-total td { font-weight: 700; background: #f9fafb; }
    .payroll-slip-net { width: 100%; margin-top: 3pt; border-collapse: collapse; background: #dcfce7; border: .75pt solid #86efac; }
    .payroll-slip-net td { padding: 4pt 6pt; color: #14532d; font-weight: 700; }
    .payroll-slip-net-label { font-size: 10pt; }
    .payroll-slip-net-value { text-align: right; font-size: 13pt; white-space: nowrap; }
    .payroll-slip-signatures { width: 100%; margin-top: 6pt; border-collapse: collapse; page-break-inside: avoid; }
    .payroll-slip-signatures td { width: 50%; padding: 0 8pt; border: 0; text-align: center; vertical-align: top; }
    .payroll-slip-signature-title { font-size: 8pt; font-weight: 700; }
    .payroll-slip-signature-space { height: 18mm; }
    .payroll-slip-signature-name { font-size: 8pt; line-height: 1.1; word-wrap: break-word; }
</style>

<article class="payroll-slip-document" data-testid="payroll-slip-document">
    <table class="payroll-slip-header">
        <tr>
            <td style="width: 44pt;"><img src="{{ $logoSource }}" alt="Annur" class="payroll-slip-logo"></td>
            <td>
                <div class="payroll-slip-school">SIT ANNUR NURRAHIM</div>
                <div class="payroll-slip-system">Sistem Informasi Penggajian Pegawai</div>
            </td>
        </tr>
    </table>

    <h1 class="payroll-slip-title">SLIP GAJI</h1>
    <p class="payroll-slip-period">Periode {{ $slip['period']['label'] }}<br>{{ $slip['period']['date_label'] }}</p>

    <table class="payroll-slip-identity">
        <tr>
            <td><span class="payroll-slip-label">Nama</span><span class="payroll-slip-value">{{ $slip['employee']['name'] }}</span></td>
            <td><span class="payroll-slip-label">NIP</span><span class="payroll-slip-value">{{ $slip['employee']['number'] }}</span></td>
        </tr>
        <tr>
            <td><span class="payroll-slip-label">Jabatan</span><span class="payroll-slip-value">{{ $slip['employee']['position'] }}</span></td>
            <td><span class="payroll-slip-label">Unit</span><span class="payroll-slip-value">{{ $slip['employee']['unit'] }}</span></td>
        </tr>
    </table>

    @foreach ([['key' => 'earnings', 'title' => 'PENDAPATAN', 'tone' => 'earning', 'total' => 'earnings_formatted', 'total_label' => 'TOTAL PENDAPATAN'], ['key' => 'deductions', 'title' => 'POTONGAN', 'tone' => 'deduction', 'total' => 'deductions_formatted', 'total_label' => 'TOTAL POTONGAN']] as $section)
        <section class="payroll-slip-section">
            <div class="payroll-slip-section-title {{ $section['tone'] }}">{{ $section['title'] }}</div>
            <table class="payroll-slip-table">
                <thead>
                    <tr>
                        <th class="payroll-slip-col-no">NO</th>
                        <th class="payroll-slip-col-component">KOMPONEN</th>
                        <th class="payroll-slip-col-calculation">PERHITUNGAN</th>
                        <th class="payroll-slip-col-amount">JUMLAH</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($slip[$section['key']] as $item)
                        <tr wire:key="slip-{{ $section['key'] }}-{{ $item['id'] }}">
                            <td class="payroll-slip-col-no">{{ $loop->iteration }}</td>
                            <td class="payroll-slip-col-component">{{ $item['name'] }}</td>
                            <td class="payroll-slip-col-calculation">
                                <span class="payroll-slip-calculation">{{ $item['calculation_label'] }}</span>
                                @if ($item['is_adjusted'])
                                    <div class="payroll-slip-adjusted">Nominal disesuaikan</div>
                                @endif
                            </td>
                            <td class="payroll-slip-col-amount">{{ $item['amount_formatted'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="payroll-slip-empty">Tidak ada komponen {{ strtolower($section['title']) }} pada snapshot payroll.</td></tr>
                    @endforelse
                    <tr class="payroll-slip-total">
                        <td colspan="3">{{ $section['total_label'] }}</td>
                        <td class="payroll-slip-col-amount">{{ $slip['totals'][$section['total']] }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    @endforeach

    <table class="payroll-slip-net">
        <tr>
            <td class="payroll-slip-net-label">GAJI BERSIH</td>
            <td class="payroll-slip-net-value">{{ $slip['totals']['net_formatted'] }}</td>
        </tr>
    </table>

    <table class="payroll-slip-signatures" data-testid="payroll-slip-signatures">
        <tr>
            <td><div class="payroll-slip-signature-title">Bendahara</div></td>
            <td><div class="payroll-slip-signature-title">Penerima Gaji</div></td>
        </tr>
        <tr>
            <td><div class="payroll-slip-signature-space"></div></td>
            <td><div class="payroll-slip-signature-space"></div></td>
        </tr>
        <tr>
            <td><div class="payroll-slip-signature-name">( ................................ )</div></td>
            <td><div class="payroll-slip-signature-name">( {{ $slip['employee']['name'] }} )</div></td>
        </tr>
    </table>

</article>
