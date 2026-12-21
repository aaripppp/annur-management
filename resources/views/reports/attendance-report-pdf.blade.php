<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Laporan Absensi Pegawai</title>
    @php
        $dates = $projection['period']['dates'];
        $dateCount = max(count($dates), 1);
        $unitLabel = $projection['all_units']
            ? 'Semua Unit'
            : trim((string) (($projection['filter_unit']['code'] ?? '') . ' - ' . ($projection['filter_unit']['name'] ?? '')), ' -');
        $dateWidth = number_format(68.5 / $dateCount, 4, '.', '');
        $formatTime = static function (?string $value): string {
            if ($value === null || $value === '') {
                return '-';
            }

            return \Carbon\CarbonImmutable::parse($value)->timezone('Asia/Jakarta')->format('H:i');
        };
        $categories = [
            ['key' => \App\Services\AttendanceRecapService::EXPORT_CATEGORY_GENERAL, 'label' => 'GURU & STAFF'],
            ['key' => \App\Services\AttendanceRecapService::EXPORT_CATEGORY_SECURITY, 'label' => 'SATPAM'],
        ];
        $statusStyles = [
            'I' => 'background:#dbeafe;color:#1e3a8a;',
            'S' => 'background:#fef3c7;color:#78350f;',
            'A' => 'background:#ffe4e6;color:#881337;',
            'H' => 'background:#d1fae5;color:#065f46;',
            'B' => 'background:#f3f4f6;color:#374151;',
            '?' => 'background:#e0f2fe;color:#0c4a6e;',
            '—' => 'background:#ffffff;color:#6b7280;',
        ];
    @endphp
    <style>
        @page { size: 330mm 216mm; margin: 6mm 5mm 7mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111827; background: #fff; font-family: "DejaVu Sans", sans-serif; font-size: 6.2px; line-height: 1.15; }
        .category { page-break-inside: auto; }
        .category + .category { page-break-before: always; }
        .document-header { width: 100%; margin-bottom: 4px; border-collapse: collapse; }
        .document-header td { vertical-align: middle; }
        .logo-cell { width: 18%; }
        .logo { width: auto; height: 34px; }
        .title-cell { width: 64%; text-align: center; }
        .institution { font-size: 8.5px; font-weight: bold; letter-spacing: 0.4px; }
        .title { font-size: 11px; font-weight: bold; letter-spacing: 0.2px; }
        .subtitle { margin-top: 2px; font-size: 8px; font-weight: bold; }
        .meta { width: 100%; margin: 0 0 4px; border-collapse: collapse; font-size: 6.6px; }
        .meta td { padding: 1px 0; vertical-align: top; }
        .meta-label { width: 45px; font-weight: bold; }
        .meta-sep { width: 8px; }
        .report-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .report-table thead { display: table-header-group; }
        .report-table tfoot { display: table-footer-group; }
        .report-table th, .report-table td { border: 0.45px solid #6b7280; padding: 2px 1px; vertical-align: middle; }
        .report-table th { background: #eef2f0; color: #374151; font-size: 5.8px; font-weight: bold; text-align: center; }
        .col-no { width: 3%; }
        .col-name { width: 11%; }
        .col-unit { width: 5%; }
        .col-total { width: 2.5%; }
        .cell-no { text-align: center; font-size: 5.8px; }
        .cell-name { text-align: left; padding: 2px 2px; font-size: 6px; line-height: 1.2; word-wrap: break-word; overflow-wrap: break-word; }
        .cell-unit { text-align: center; font-size: 5.8px; }
        .cell-date { text-align: center; padding: 2px 1px; }
        .cell-status { text-align: center; font-weight: bold; font-size: 5.8px; }
        .cell-total { text-align: center; font-weight: bold; font-size: 6px; }
        .time-line { display: block; white-space: nowrap; font-size: 5.4px; line-height: 1.25; }
        .session-entry { display: block; padding: 1px 0; }
        .late { background: #FECDD3; color: #9F1239; }
        .status-label { display: inline-block; padding: 1px 2px; font-size: 5.4px; font-weight: bold; line-height: 1.2; }
        .day { display: block; white-space: nowrap; font-size: 5.2px; }
        .date { display: block; white-space: nowrap; margin-top: 1px; font-size: 5.8px; color: #111827; }
        .empty-row td { padding: 10px 4px; text-align: center; font-size: 7px; color: #6b7280; }
        .legend { margin-top: 3px; font-size: 6px; color: #374151; }
        .legend-late { display: inline-block; width: 7px; height: 7px; margin-right: 2px; background: #FECDD3; vertical-align: middle; }
        tr.data-row { page-break-inside: avoid; }
    </style>
</head>
<body>
@foreach($categories as $index => $category)
    @php
        $rows = $rowsByCategory[$category['key']] ?? [];
    @endphp
    <section class="category" data-testid="pdf-category-{{ $category['key'] }}" @if($index > 0) style="page-break-before: always;" @endif>
        <table class="document-header">
            <tr>
                <td class="logo-cell"><img src="{{ public_path('images/annur_logo2.png') }}" alt="Annur" class="logo"></td>
                <td class="title-cell">
                    <div class="institution">SIT ANNUR NURRAHIM</div>
                    <div class="title">LAPORAN ABSENSI PEGAWAI</div>
                    <div class="subtitle">{{ $category['label'] }}</div>
                </td>
                <td class="logo-cell"></td>
            </tr>
        </table>

        <table class="meta">
            <tr>
                <td class="meta-label">Periode</td>
                <td class="meta-sep">:</td>
                <td>{{ $projection['period']['label'] }}</td>
                <td class="meta-label">Unit</td>
                <td class="meta-sep">:</td>
                <td>{{ $unitLabel }}</td>
            </tr>
        </table>

        <table class="report-table">
            <colgroup>
                <col class="col-no">
                <col class="col-name">
                <col class="col-unit">
                @foreach($dates as $date)
                    <col style="width: {{ $dateWidth }}%;">
                @endforeach
                <col class="col-total">
                <col class="col-total">
                <col class="col-total">
                <col class="col-total">
                <col class="col-total">
            </colgroup>
            <thead>
                <tr>
                    <th class="col-no">NO</th>
                    <th class="col-name">NAMA</th>
                    <th class="col-unit">UNIT</th>
                    @foreach($dates as $date)
                        @php
                            $headerDate = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $date['date'], 'Asia/Jakarta')->locale('id');
                        @endphp
                        <th data-testid="pdf-date-header-{{ $date['date'] }}">
                            <span class="day">{{ strtoupper($headerDate->translatedFormat('l')) }}</span>
                            <span class="date">{{ $headerDate->format('d') }} {{ strtoupper($headerDate->translatedFormat('M')) }}</span>
                        </th>
                    @endforeach
                    <th class="col-total">H</th>
                    <th class="col-total">I</th>
                    <th class="col-total">S</th>
                    <th class="col-total">A</th>
                    <th class="col-total">T</th>
                </tr>
            </thead>
            <tbody>
            @forelse($rows as $row)
                <tr class="data-row" data-testid="pdf-row-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}">
                    <td class="cell-no" data-testid="pdf-no-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}">{{ $loop->iteration }}</td>
                    <td class="cell-name" data-testid="pdf-name-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}">{{ $row['employee']['name'] ?? '' }}</td>
                    <td class="cell-unit" data-testid="pdf-unit-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}">{{ $row['primary_unit']['code'] ?? 'Tanpa Unit Utama' }}</td>
                    @foreach($dates as $date)
                        @php
                            $cell = $row['cells'][$date['date']] ?? [];
                            $indicator = (string) ($cell['indicator'] ?? '—');
                            $sessions = is_array($cell['sessions'] ?? null) ? $cell['sessions'] : [];
                            $hasActualTime = collect($sessions)->contains(
                                static fn (mixed $session): bool => is_array($session)
                                    && (($session['check_in_at'] ?? null) !== null || ($session['check_out_at'] ?? null) !== null),
                            );
                             $statusStyle = $statusStyles[$indicator] ?? $statusStyles['—'];
                             $reportSessionEntries = is_array($cell['report_session_entries'] ?? null)
                                 ? $cell['report_session_entries']
                                 : [];
                             $useSessionDisplay = $category['key'] === \App\Services\AttendanceRecapService::EXPORT_CATEGORY_SECURITY
                                 && ! (($cell['is_administrative'] ?? false) && in_array($indicator, ['I', 'S', 'A'], true))
                                 && collect($reportSessionEntries)->contains(
                                     static fn (array $entry): bool => ($entry['display_lines'] ?? []) !== [],
                                 );
                         @endphp
                        @if($useSessionDisplay)
                             <td class="cell-date" data-testid="pdf-cell-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}-{{ $date['date'] }}" data-indicator="{{ $indicator }}">
                                 @foreach($reportSessionEntries as $entry)
                                    @php
                                        $entryIndicator = $entry['indicator'] ?? null;
                                        $entryHasActualAttendance = ($entry['has_actual_attendance'] ?? false) === true;
                                         $entryStyle = is_string($entryIndicator) ? ($statusStyles[$entryIndicator] ?? '') : '';
                                         $entryIsLate = ($entry['is_late'] ?? false) === true;
                                     @endphp
                                     <span class="session-entry{{ $entryIsLate ? ' late' : '' }}" data-is-late="{{ $entryIsLate ? 'true' : 'false' }}">
                                         @foreach(($entry['display_lines'] ?? []) as $displayLine)
                                             @if(in_array($entryIndicator, ['I', 'S', 'A'], true) || ($entryIndicator === 'H' && ! $entryHasActualAttendance))
                                                 <span class="time-line status-label" style="{{ $entryStyle }}">{{ $displayLine }}</span>
                                             @else
                                                 <span class="time-line">{{ $displayLine }}</span>
                                             @endif
                                         @endforeach
                                     </span>
                                @endforeach
                            </td>
                        @elseif(in_array($indicator, ['I', 'S', 'A', 'B', '?', '—'], true) || ($indicator === 'H' && ! $hasActualTime))
                            @php
                                $label = match ($indicator) {
                                    'I' => 'IZIN',
                                    'S' => 'SAKIT',
                                    'A' => 'ALFA',
                                    'H' => 'HADIR',
                                    default => $indicator,
                                };
                            @endphp
                            <td class="cell-date cell-status" data-testid="pdf-cell-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}-{{ $date['date'] }}" data-indicator="{{ $indicator }}" style="{{ $statusStyle }}">
                                <span class="status-label">{{ $label }}</span>
                            </td>
                        @else
                            <td class="cell-date" data-testid="pdf-cell-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}-{{ $date['date'] }}" data-indicator="{{ $indicator }}" style="{{ ($cell['is_late'] ?? false) ? 'background:#FECDD3;color:#9F1239;' : $statusStyle }}">
                                @foreach($sessions as $session)
                                    @php($sessionData = is_array($session) ? $session : [])
                                    <span class="time-line">{{ $formatTime($sessionData['check_in_at'] ?? null) }}</span>
                                    <span class="time-line">{{ $formatTime($sessionData['check_out_at'] ?? null) }}</span>
                                @endforeach
                            </td>
                        @endif
                    @endforeach
                    <td class="cell-total" data-testid="pdf-total-h-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}" style="background:#ecfdf5;color:#065f46;">{{ (int) ($row['report_total_hadir'] ?? 0) }}</td>
                    <td class="cell-total" data-testid="pdf-total-i-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}" style="background:#eff6ff;color:#1e3a8a;">{{ (int) ($row['report_total_izin'] ?? 0) }}</td>
                    <td class="cell-total" data-testid="pdf-total-s-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}" style="background:#fffbeb;color:#78350f;">{{ (int) ($row['report_total_sakit'] ?? 0) }}</td>
                    <td class="cell-total" data-testid="pdf-total-a-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}" style="background:#fff1f2;color:#881337;">{{ (int) ($row['report_total_alfa'] ?? 0) }}</td>
                    <td class="cell-total" data-testid="pdf-total-t-{{ $category['key'] }}-{{ $row['employee']['id'] ?? '' }}" style="background:#FECDD3;color:#9F1239;">{{ (int) ($row['report_total_late'] ?? 0) }}</td>
                </tr>
            @empty
                <tr class="empty-row">
                    <td colspan="{{ 8 + count($dates) }}">Tidak ada pegawai yang sesuai dengan filter.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
        <div class="legend"><span class="legend-late"></span>Merah: Hadir terlambat &nbsp;&nbsp; <strong>T:</strong> Total Telat</div>
    </section>
@endforeach
</body>
</html>
