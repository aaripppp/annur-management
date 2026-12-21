<div class="min-w-0 space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-display-sm font-display-sm text-on-surface">Laporan Absensi Pegawai</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Laporan absensi final berdasarkan periode dan keputusan admin.</p>
        </div>
        <div class="flex shrink-0 flex-wrap items-center gap-3">
            <a href="{{ $pdfUrl }}" target="_blank" rel="noopener noreferrer" data-testid="attendance-report-pdf" class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-2.5 font-label-lg text-on-surface hover:bg-surface-container-low">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">picture_as_pdf</span>
                Cetak PDF
            </a>
            <a href="{{ $exportUrl }}" data-testid="attendance-report-export" class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">download</span>
                Export Excel
            </a>
        </div>
    </header>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter laporan absensi">
        <div class="grid gap-4 lg:grid-cols-4">
            <label class="text-label-md text-on-surface">Cari Pegawai
                <span class="relative mt-1 block">
                    <span class="material-symbols-outlined pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[20px] text-on-surface-variant" aria-hidden="true">search</span>
                    <input type="search" wire:model.live.debounce.300ms="search" data-testid="attendance-report-search" maxlength="100" class="block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest pl-10 text-body-md focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
                </span>
                @error('search')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>
            <div class="text-label-md text-on-surface">
                <span>Periode</span>
                <div class="mt-1 flex items-center gap-2">
                    <button type="button" wire:click="previousPeriod" data-testid="attendance-report-previous-period" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-outline-variant bg-surface-container-lowest hover:bg-surface-container-low" aria-label="Periode sebelumnya">
                        <span class="material-symbols-outlined" aria-hidden="true">chevron_left</span>
                    </button>
                    <input type="month" wire:model.live="periodMonth" data-testid="attendance-report-period" class="block min-h-11 min-w-0 flex-1 rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                    <button type="button" wire:click="nextPeriod" data-testid="attendance-report-next-period" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-outline-variant bg-surface-container-lowest hover:bg-surface-container-low" aria-label="Periode berikutnya">
                        <span class="material-symbols-outlined" aria-hidden="true">chevron_right</span>
                    </button>
                </div>
                @error('periodMonth')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </div>

            <label class="text-label-md text-on-surface">Unit
                <select wire:model.live="unitFilter" data-testid="attendance-report-unit-filter" @disabled($isTuUnit) class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary disabled:bg-surface-container-low disabled:text-on-surface-variant">
                    @unless($isTuUnit)<option value="">Semua Unit</option>@endunless
                    @foreach($unitOptions as $unit)
                        <option value="{{ $unit['id'] }}">{{ filled($unit['name'] ?? null) ? $unit['name'] : $unit['code'] }}</option>
                    @endforeach
                </select>
                @error('unitFilter')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>

            <label class="text-label-md text-on-surface">Jenis Pegawai
                <select wire:model.live="employmentTypeFilter" data-testid="attendance-report-employment-type-filter" class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                    <option value="">Semua Jenis</option>
                    @foreach($employmentTypeOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @error('employmentTypeFilter')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>

        </div>
        <p class="mt-4 text-body-sm text-on-surface-variant">Periode aktif: <span class="font-semibold text-on-surface">{{ $period['label'] }}</span> (26–25).</p>
    </section>

    @php
        $time = fn (?string $value): string => $value === null
            ? '-'
            : \Carbon\CarbonImmutable::parse($value)->timezone('Asia/Jakarta')->format('H:i');
        $statusPresentation = [
            'I' => ['label' => 'IZIN', 'cell' => 'bg-blue-100 text-blue-900', 'badge' => 'bg-blue-50 ring-blue-200'],
            'S' => ['label' => 'SAKIT', 'cell' => 'bg-amber-100 text-amber-950', 'badge' => 'bg-amber-50 ring-amber-200'],
            'A' => ['label' => 'ALFA', 'cell' => 'bg-rose-100 text-rose-900', 'badge' => 'bg-rose-50 ring-rose-200'],
        ];
        $otherStatusPresentation = [
            'B' => ['cell' => 'bg-surface-container-low text-on-surface', 'badge' => 'bg-surface-container-high ring-outline-variant'],
            '?' => ['cell' => 'bg-sky-50 text-sky-900', 'badge' => 'bg-sky-100 ring-sky-200'],
            '—' => ['cell' => 'bg-surface-container-lowest text-on-surface-variant', 'badge' => 'bg-surface-container-low ring-outline-variant'],
        ];
        $sessionStatusPresentation = [
            'H' => 'bg-emerald-50 text-emerald-900 ring-emerald-200',
            'I' => 'bg-blue-50 text-blue-900 ring-blue-200',
            'S' => 'bg-amber-50 text-amber-950 ring-amber-200',
            'A' => 'bg-rose-50 text-rose-900 ring-rose-200',
        ];
        $tables = [
            [
                'key' => 'general',
                'title' => 'Guru & Karyawan',
                'icon' => 'groups',
                'report' => $generalReport,
                'empty' => 'Tidak ada Guru & Karyawan yang sesuai filter.',
                'previous' => 'previousGeneralPage',
                'next' => 'nextGeneralPage',
            ],
            [
                'key' => 'security',
                'title' => 'Satpam',
                'icon' => 'shield_person',
                'report' => $securityReport,
                'empty' => 'Tidak ada Satpam yang sesuai filter.',
                'previous' => 'previousSecurityPage',
                'next' => 'nextSecurityPage',
            ],
        ];
    @endphp

    @foreach($tables as $table)
        @php
            $tableKey = $table['key'];
            $tableReport = $table['report'];
            $employees = $tableReport['employees'];
            $sessionSlotCount = $tableReport['session_slot_count'];
            $totalColumnCount = 3 + count($tableReport['period']['dates']) + 5;
        @endphp
        <section class="relative max-w-full overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-sm" aria-labelledby="{{ $tableKey }}-attendance-report-title" data-testid="{{ $tableKey }}-attendance-report-section">
            <div class="flex flex-wrap items-center justify-between gap-4 border-b border-outline-variant bg-surface-container-low px-4 py-4 sm:px-5">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary-container text-on-primary-container" aria-hidden="true">
                        <span class="material-symbols-outlined">{{ $table['icon'] }}</span>
                    </span>
                    <div class="min-w-0">
                        <p class="text-label-sm font-bold uppercase tracking-[0.12em] text-primary">Laporan Absensi</p>
                        <h2 id="{{ $tableKey }}-attendance-report-title" class="mt-0.5 text-title-lg font-title-lg text-on-surface">{{ $table['title'] }}</h2>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-label-sm text-on-surface-variant">
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-outline-variant bg-surface-container-lowest px-3 py-1.5">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">person</span>
                        <strong class="font-numeric-data text-on-surface">{{ number_format($employees->total(), 0, ',', '.') }}</strong> pegawai
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-outline-variant bg-surface-container-lowest px-3 py-1.5">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">schedule</span>
                        <strong class="font-numeric-data text-on-surface">{{ $sessionSlotCount }}</strong> sesi per hari
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-outline-variant bg-surface-container-lowest px-3 py-1.5">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">date_range</span>
                        {{ $tableReport['period']['label'] }}
                    </span>
                </div>
            </div>

            <div class="max-w-full overflow-x-auto overscroll-x-contain" data-testid="{{ $tableKey }}-attendance-report-scroll">
                <table class="min-w-max border-separate border-spacing-0 text-left" data-testid="{{ $tableKey }}-attendance-report-table">
                    <thead class="bg-surface-container-low">
                        <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                            <th scope="col" class="sticky left-0 top-0 z-40 h-16 w-16 min-w-16 border-b border-r border-outline-variant bg-surface-container-low px-3 py-3 text-center">No</th>
                            <th scope="col" class="sticky left-16 top-0 z-40 h-16 w-64 min-w-64 border-b border-r border-outline-variant bg-surface-container-low px-4 py-3">Nama</th>
                            <th scope="col" class="sticky left-80 top-0 z-40 h-16 w-32 min-w-32 border-b border-r border-outline-variant bg-surface-container-low px-4 py-3">Unit</th>
                            @foreach($tableReport['period']['dates'] as $date)
                                @php
                                    $headerDate = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $date['date'], 'Asia/Jakarta')->locale('id');
                                @endphp
                                <th scope="col" data-testid="{{ $tableKey }}-date-header-{{ $date['date'] }}" data-day="{{ strtoupper($headerDate->translatedFormat('l')) }}" class="sticky top-0 z-30 h-16 min-w-20 border-b border-r border-outline-variant bg-surface-container-low px-3 py-2 text-center text-on-surface-variant">
                                    <span class="block whitespace-nowrap text-label-sm font-bold tracking-[0.08em]">{{ strtoupper($headerDate->translatedFormat('l')) }}</span>
                                    <span class="mt-0.5 block whitespace-nowrap font-numeric-data text-title-sm font-bold text-on-surface">{{ $headerDate->format('d') }} {{ strtoupper($headerDate->translatedFormat('M')) }}</span>
                                </th>
                            @endforeach
                            @foreach(['H', 'I', 'S', 'A', 'T'] as $totalIndicator)
                                <th scope="col" data-testid="{{ $tableKey }}-total-header-{{ strtolower($totalIndicator) }}" class="sticky top-0 z-30 h-16 w-14 min-w-14 whitespace-nowrap border-b border-r border-outline-variant bg-surface-container-low px-2 py-2 text-center font-bold text-on-surface-variant last:border-r-0"><span class="sr-only">Total </span>{{ $totalIndicator }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant">
                        @forelse($employees as $row)
                            <tr wire:key="{{ $tableKey }}-attendance-report-employee-{{ $row['employee']['id'] }}" class="align-top hover:bg-surface-container-low/40">
                                <td data-testid="{{ $tableKey }}-row-number-{{ $row['employee']['id'] }}" class="sticky left-0 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-3 py-3 text-center align-middle font-numeric-data text-body-sm text-on-surface-variant">{{ $employees->firstItem() + $loop->index }}</td>
                                <td class="sticky left-16 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-4 py-3">
                                    <p class="font-label-lg font-semibold text-on-surface">{{ $row['employee']['name'] }}</p>
                                    <p data-testid="{{ $tableKey }}-employment-type-{{ $row['employee']['id'] }}" class="mt-0.5 text-label-sm text-on-surface-variant">{{ $row['employee']['employment_type_label'] }}</p>
                                </td>
                                <td data-testid="{{ $tableKey }}-unit-{{ $row['employee']['id'] }}" class="sticky left-80 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-4 py-3 text-center align-middle text-body-sm text-on-surface">
                                    {{ $row['primary_unit']['code'] ?? 'Tanpa Unit Utama' }}
                                </td>
                                @foreach($tableReport['period']['dates'] as $date)
                                    @php
                                        $cell = $row['cells'][$date['date']];
                                        $indicator = $cell['indicator'];
                                        $sessions = $cell['sessions'];
                                         $hasActualTime = collect($sessions)->contains(
                                            fn (array $session): bool => $session['check_in_at'] !== null || $session['check_out_at'] !== null,
                                         );
                                         $reportSessionEntries = is_array($cell['report_session_entries'] ?? null)
                                             ? $cell['report_session_entries']
                                             : [];
                                         $useSessionDisplay = $row['is_satpam']
                                             && ! ($cell['is_administrative'] && in_array($indicator, ['I', 'S', 'A'], true))
                                             && collect($reportSessionEntries)->contains(
                                                 fn (array $entry): bool => ($entry['display_lines'] ?? []) !== [],
                                             );
                                         $timeLines = [];

                                        if ($indicator === 'H' && $hasActualTime) {
                                            foreach ($sessions as $session) {
                                                $timeLines[] = $time($session['check_in_at']);
                                                $timeLines[] = $time($session['check_out_at']);
                                            }
                                        }
                                     @endphp
                                    @if($useSessionDisplay)
                                        <td data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" class="border-b border-r border-outline-variant px-2 py-3 text-center align-middle font-numeric-data text-body-sm font-medium tabular-nums text-on-surface">
                                            <span class="flex flex-col items-center gap-1">
                                                @php
                                                    $displayTimeIndex = 0;
                                                @endphp
                                                @foreach($reportSessionEntries as $entry)
                                                    @php
                                                        $entryIndicator = $entry['indicator'] ?? null;
                                                        $entryHasActualAttendance = ($entry['has_actual_attendance'] ?? false) === true;
                                                        $entryIsLate = ($entry['is_late'] ?? false) === true;
                                                    @endphp
                                                    <span data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}-session-{{ $loop->iteration }}" class="flex w-full flex-col items-center rounded px-1 py-0.5 {{ $entryIsLate ? 'bg-[#FECDD3] text-[#9F1239]' : '' }}">
                                                        @foreach(($entry['display_lines'] ?? []) as $displayLine)
                                                            @if(in_array($entryIndicator, ['I', 'S', 'A'], true) || ($entryIndicator === 'H' && ! $entryHasActualAttendance))
                                                                <span data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}-session-status-{{ $loop->parent->iteration }}" class="inline-flex min-h-6 items-center justify-center rounded-full px-2 font-label-sm font-bold ring-1 {{ $sessionStatusPresentation[$entryIndicator] }}">{{ $displayLine }}</span>
                                                            @else
                                                                @php
                                                                    $displayTimeIndex++;
                                                                @endphp
                                                                <span data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}-time-{{ $displayTimeIndex }}" class="block whitespace-nowrap leading-5">{{ $displayLine }}</span>
                                                            @endif
                                                        @endforeach
                                                    </span>
                                                @endforeach
                                            </span>
                                        </td>
                                    @elseif(isset($statusPresentation[$indicator]))
                                        <td data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" class="border-b border-r border-outline-variant px-2 py-3 text-center align-middle {{ $statusPresentation[$indicator]['cell'] }}">
                                            <span class="inline-flex min-h-8 items-center justify-center rounded-full px-3 font-label-md font-bold ring-1 {{ $statusPresentation[$indicator]['badge'] }}">{{ $statusPresentation[$indicator]['label'] }}</span>
                                        </td>
                                    @elseif($indicator === 'H' && $hasActualTime)
                                        <td data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" class="border-b border-r border-outline-variant px-2 py-3 text-center align-middle font-numeric-data text-body-sm font-medium tabular-nums {{ ($cell['is_late'] ?? false) ? 'bg-[#FECDD3] text-[#9F1239]' : 'text-on-surface' }}">
                                            <span class="flex flex-col items-center gap-0.5">
                                                @foreach($timeLines as $timeLine)
                                                    <span data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}-time-{{ $loop->iteration }}" class="block whitespace-nowrap leading-5">{{ $timeLine }}</span>
                                                @endforeach
                                            </span>
                                        </td>
                                    @elseif($indicator === 'H')
                                        <td data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" class="border-b border-r border-outline-variant bg-emerald-100 px-2 py-3 text-center align-middle text-emerald-900">
                                            <span class="inline-flex min-h-8 items-center justify-center rounded-full bg-emerald-50 px-3 font-label-md font-bold ring-1 ring-emerald-200">HADIR</span>
                                        </td>
                                    @else
                                        <td data-testid="{{ $tableKey }}-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" class="border-b border-r border-outline-variant px-2 py-3 text-center align-middle {{ $otherStatusPresentation[$indicator]['cell'] }}">
                                            <span class="inline-flex min-h-8 items-center justify-center rounded-full px-3 font-label-md font-bold ring-1 {{ $otherStatusPresentation[$indicator]['badge'] }}">{{ $indicator }}</span>
                                        </td>
                                    @endif
                                @endforeach
                                <td data-testid="{{ $tableKey }}-total-h-{{ $row['employee']['id'] }}" class="border-b border-r border-outline-variant bg-emerald-50 px-3 py-3 text-center align-middle font-numeric-data font-bold text-emerald-900">{{ $row['report_total_hadir'] }}</td>
                                <td data-testid="{{ $tableKey }}-total-i-{{ $row['employee']['id'] }}" class="border-b border-r border-outline-variant bg-blue-50 px-3 py-3 text-center align-middle font-numeric-data font-bold text-blue-900">{{ $row['report_total_izin'] }}</td>
                                <td data-testid="{{ $tableKey }}-total-s-{{ $row['employee']['id'] }}" class="border-b border-r border-outline-variant bg-amber-50 px-3 py-3 text-center align-middle font-numeric-data font-bold text-amber-950">{{ $row['report_total_sakit'] }}</td>
                                <td data-testid="{{ $tableKey }}-total-a-{{ $row['employee']['id'] }}" class="border-b border-outline-variant bg-rose-50 px-3 py-3 text-center align-middle font-numeric-data font-bold text-rose-900">{{ $row['report_total_alfa'] }}</td>
                                <td data-testid="{{ $tableKey }}-total-t-{{ $row['employee']['id'] }}" class="border-b border-outline-variant bg-[#FECDD3] px-3 py-3 text-center align-middle font-numeric-data font-bold text-[#9F1239]">{{ $row['report_total_late'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $totalColumnCount }}" class="border-b border-outline-variant px-6 py-12 text-center text-body-md text-on-surface-variant" data-testid="{{ $tableKey }}-attendance-report-empty">{{ $table['empty'] }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap gap-x-5 gap-y-1 border-t border-outline-variant bg-surface-container-low px-4 py-2 text-label-sm text-on-surface-variant sm:px-5" data-testid="{{ $tableKey }}-attendance-report-legend">
                <span><span class="mr-1 inline-block size-3 rounded-sm bg-[#FECDD3] align-middle"></span>Merah: Hadir terlambat</span>
                <span><strong class="text-on-surface">T:</strong> Total Telat</span>
            </div>

            @if($employees->hasPages())
                <nav class="flex flex-wrap items-center justify-between gap-3 border-t border-outline-variant bg-surface-container-low px-4 py-3 sm:px-5" aria-label="Pagination {{ $table['title'] }}" data-testid="{{ $tableKey }}-attendance-report-pagination">
                    <p class="text-body-sm text-on-surface-variant">Halaman <span class="font-numeric-data font-bold text-on-surface">{{ $employees->currentPage() }}</span> dari <span class="font-numeric-data font-bold text-on-surface">{{ $employees->lastPage() }}</span></p>
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="{{ $table['previous'] }}" wire:loading.attr="disabled" @disabled($employees->onFirstPage()) class="inline-flex min-h-10 items-center gap-1 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 text-label-md text-on-surface disabled:cursor-not-allowed disabled:opacity-50" data-testid="{{ $tableKey }}-previous-page">
                            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">chevron_left</span>
                            Sebelumnya
                        </button>
                        <button type="button" wire:click="{{ $table['next'] }}" wire:loading.attr="disabled" @disabled(! $employees->hasMorePages()) class="inline-flex min-h-10 items-center gap-1 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 text-label-md text-on-surface disabled:cursor-not-allowed disabled:opacity-50" data-testid="{{ $tableKey }}-next-page">
                            Berikutnya
                            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">chevron_right</span>
                        </button>
                    </div>
                </nav>
            @endif
        </section>
    @endforeach
</div>
