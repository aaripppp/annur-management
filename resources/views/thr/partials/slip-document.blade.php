<style>
    .thr-slip-document { color: #1f2937; background: #fff; font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9pt; line-height: 1.12; }
    .thr-slip-document * { box-sizing: border-box; }
    .thr-slip-header { width: 100%; border-collapse: collapse; border-bottom: 1.5pt solid #0f766e; margin-bottom: 3pt; }
    .thr-slip-header td { padding: 0 0 2pt; vertical-align: middle; }
    .thr-slip-logo { width: 35pt; height: auto; }
    .thr-slip-school { font-size: 14pt; font-weight: 700; color: #0f5e59; letter-spacing: .2pt; }
    .thr-slip-system { margin-top: 1pt; color: #6b7280; font-size: 7.5pt; }
    .thr-slip-title { margin: 0; text-align: center; color: #111827; font-size: 15pt; line-height: 1.05; font-weight: 700; letter-spacing: .7pt; }
    .thr-slip-period { margin: 1pt 0 3pt; text-align: center; color: #4b5563; font-size: 8pt; line-height: 1.1; }
    .thr-slip-identity { width: 100%; margin-bottom: 4pt; border-collapse: collapse; background: #f8fafc; }
    .thr-slip-identity td { width: 50%; padding: 1.5pt 4pt; vertical-align: top; border-bottom: .5pt solid #e5e7eb; }
    .thr-slip-label { display: inline-block; width: 48pt; color: #6b7280; font-size: 7.5pt; }
    .thr-slip-value { font-weight: 600; }
    .thr-slip-section-title { padding: 2pt 4pt; color: #166534; background: #dcfce7; font-size: 8.5pt; line-height: 1.05; font-weight: 700; letter-spacing: .2pt; }
    .thr-slip-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .thr-slip-table th, .thr-slip-table td { border: .5pt solid #d1d5db; padding: 1.5pt 3pt; vertical-align: top; }
    .thr-slip-table th { background: #f3f4f6; color: #374151; font-size: 7.5pt; line-height: 1.05; text-align: center; }
    .thr-slip-table td { font-size: 8.25pt; line-height: 1.08; }
    .thr-slip-col-no { width: 8%; text-align: center; }
    .thr-slip-col-component { width: 67%; }
    .thr-slip-col-amount { width: 25%; text-align: right; white-space: nowrap; }
    .thr-slip-total td { font-weight: 700; background: #f9fafb; }
    .thr-slip-net { width: 100%; margin-top: 4pt; border-collapse: collapse; background: #dcfce7; border: .75pt solid #86efac; }
    .thr-slip-net td { padding: 4pt 6pt; color: #14532d; font-weight: 700; }
    .thr-slip-net-label { font-size: 10pt; }
    .thr-slip-net-value { text-align: right; font-size: 13pt; white-space: nowrap; }
    .thr-slip-signatures { width: 100%; margin-top: 8pt; border-collapse: collapse; page-break-inside: avoid; }
    .thr-slip-signatures td { width: 50%; padding: 0 8pt; border: 0; text-align: center; vertical-align: top; }
    .thr-slip-signature-title { min-height: 18pt; font-size: 8pt; font-weight: 700; line-height: 1.2; }
    .thr-slip-signature-date { min-height: 10pt; color: #4b5563; font-size: 7.5pt; }
    .thr-slip-signature-space { height: 16mm; }
    .thr-slip-signature-name { font-size: 8pt; line-height: 1.1; word-wrap: break-word; }
</style>

<article class="thr-slip-document" data-testid="thr-slip-document">
    <table class="thr-slip-header">
        <tr>
            <td style="width: 44pt;"><img src="{{ $logoSource }}" alt="Annur" class="thr-slip-logo"></td>
            <td>
                <div class="thr-slip-school">SIT ANNUR NURRAHIM</div>
                <div class="thr-slip-system">Sistem Informasi Pengelolaan THR Pegawai</div>
            </td>
        </tr>
    </table>

    <h1 class="thr-slip-title">SLIP THR</h1>
    <p class="thr-slip-period">{{ $slip['period']['label'] }}</p>

    <table class="thr-slip-identity">
        <tr>
            <td><span class="thr-slip-label">Nama</span><span class="thr-slip-value">{{ $slip['employee']['name'] }}</span></td>
            <td><span class="thr-slip-label">NIP</span><span class="thr-slip-value">{{ $slip['employee']['number'] }}</span></td>
        </tr>
        <tr>
            <td><span class="thr-slip-label">Jabatan</span><span class="thr-slip-value">{{ $slip['employee']['position'] }}</span></td>
            <td><span class="thr-slip-label">Unit</span><span class="thr-slip-value">{{ $slip['employee']['unit'] }}</span></td>
        </tr>
    </table>

    <div class="thr-slip-section-title">KOMPONEN THR</div>
    <table class="thr-slip-table">
        <thead>
            <tr>
                <th class="thr-slip-col-no">NO</th>
                <th class="thr-slip-col-component">KOMPONEN</th>
                <th class="thr-slip-col-amount">JUMLAH</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($slip['components'] as $component)
                <tr>
                    <td class="thr-slip-col-no">{{ $loop->iteration }}</td>
                    <td class="thr-slip-col-component">{{ $component['name'] }}</td>
                    <td class="thr-slip-col-amount">{{ $component['amount_formatted'] }}</td>
                </tr>
            @endforeach
            <tr class="thr-slip-total">
                <td colspan="2">TOTAL THR</td>
                <td class="thr-slip-col-amount">{{ $slip['total']['formatted'] }}</td>
            </tr>
        </tbody>
    </table>

    <table class="thr-slip-net">
        <tr>
            <td class="thr-slip-net-label">TOTAL THR</td>
            <td class="thr-slip-net-value">{{ $slip['total']['formatted'] }}</td>
        </tr>
    </table>

    <table class="thr-slip-signatures" data-testid="thr-slip-signatures">
        <tr>
            <td><div class="thr-slip-signature-title">{{ $slip['signature']['issuer_title'] }}</div></td>
            <td><div class="thr-slip-signature-title">{{ $slip['signature']['recipient_title'] }}</div></td>
        </tr>
        <tr>
            <td><div class="thr-slip-signature-date">{{ $slip['signature']['date'] }}</div></td>
            <td><div class="thr-slip-signature-date">{{ $slip['signature']['date'] }}</div></td>
        </tr>
        <tr>
            <td><div class="thr-slip-signature-space"></div></td>
            <td><div class="thr-slip-signature-space"></div></td>
        </tr>
        <tr>
            <td><div class="thr-slip-signature-name">{{ $slip['signature']['issuer_name'] }}</div></td>
            <td><div class="thr-slip-signature-name">( {{ $slip['signature']['recipient_name'] }} )</div></td>
        </tr>
    </table>
</article>
