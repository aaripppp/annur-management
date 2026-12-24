<div class="min-w-0 space-y-6">
    @php
        $cellTone = fn (string $status): string => match ($status) {
            'administrative_present' => 'border-emerald-500 bg-emerald-100 text-emerald-900 ring-2 ring-violet-400',
            'administrative_permitted' => 'border-blue-500 bg-blue-100 text-blue-900 ring-2 ring-violet-400',
            'administrative_sick' => 'border-violet-500 bg-violet-100 text-violet-900 ring-2 ring-violet-400',
            'administrative_absent' => 'border-red-500 bg-red-100 text-red-900 ring-2 ring-violet-400',
            'present_evidence' => 'border-emerald-500 bg-emerald-100 text-emerald-900',
            'not_checked_in' => 'border-amber-500 bg-amber-100 text-amber-950',
            'shift_unresolved', 'review' => 'border-sky-500 bg-sky-100 text-sky-900',
            default => 'border-outline bg-surface-container-high text-on-surface-variant',
        };
        $statusBadge = 'inline-flex h-9 min-w-11 shrink-0 items-center justify-center whitespace-nowrap rounded-lg border px-2 font-label-lg';
        $time = fn (?string $value): string => $value === null ? '—' : \Carbon\CarbonImmutable::parse($value)->timezone(config('app.timezone', 'Asia/Jakarta'))->format('H.i');
    @endphp

    <header>
        <h1 class="text-display-sm font-display-sm text-on-surface">Rekap Absensi</h1>
        <p class="mt-1 text-body-md text-on-surface-variant">Rekap bukti absensi periode 26–25. Status pada halaman ini belum merupakan keputusan payroll final.</p>
    </header>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter rekap absensi">
        <div class="grid gap-4 lg:grid-cols-4">
            <label class="text-label-md text-on-surface">Cari Pegawai
                <span class="relative mt-1 block">
                    <span class="material-symbols-outlined pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[20px] text-on-surface-variant" aria-hidden="true">search</span>
                    <input type="search" wire:model.live.debounce.300ms="search" data-testid="recap-search" maxlength="100" class="block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest pl-10 text-body-md focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
                </span>
                @error('search')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>
            <div class="text-label-md text-on-surface">
                <span>Periode Rekap</span>
                <div class="mt-1 flex items-center gap-2">
                    <button type="button" wire:click="previousPeriod" data-testid="recap-previous-period" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-outline-variant bg-surface-container-lowest hover:bg-surface-container-low" aria-label="Periode sebelumnya">
                        <span class="material-symbols-outlined" aria-hidden="true">chevron_left</span>
                    </button>
                    <input type="month" wire:model.live="periodMonth" data-testid="recap-period" class="block min-h-11 min-w-0 flex-1 rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                    <button type="button" wire:click="nextPeriod" data-testid="recap-next-period" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-outline-variant bg-surface-container-lowest hover:bg-surface-container-low" aria-label="Periode berikutnya">
                        <span class="material-symbols-outlined" aria-hidden="true">chevron_right</span>
                    </button>
                </div>
                @error('periodMonth')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </div>

            <label class="text-label-md text-on-surface">Unit Utama
                <select wire:model.live="unitFilter" data-testid="recap-unit-filter" @disabled($isTuUnit) class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary disabled:bg-surface-container-low disabled:text-on-surface-variant">
                    @unless($isTuUnit)<option value="">Semua Unit</option>@endunless
                    @foreach($unitOptions as $unit)
                        <option value="{{ $unit['id'] }}">{{ filled($unit['name'] ?? null) ? $unit['name'] : $unit['code'] }}</option>
                    @endforeach
                </select>
                @error('unitFilter')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>

            <label class="text-label-md text-on-surface">Jenis Pegawai
                <select wire:model.live="employmentTypeFilter" data-testid="recap-employment-type-filter" class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                    <option value="">Semua Jenis</option>
                    @foreach($employmentTypeOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>

        </div>
    </section>

    <section class="max-w-full overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest" aria-labelledby="recap-table-title">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant px-4 py-3 sm:px-5">
            <div>
                <h2 id="recap-table-title" class="text-title-lg font-title-lg text-on-surface">Periode {{ $report['period']['label'] }}</h2>
                <p class="text-body-sm text-on-surface-variant">{{ number_format($employees->total(), 0, ',', '.') }} pegawai · satu pegawai satu baris</p>
            </div>
            <span class="rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant">{{ count($report['period']['dates']) }} hari</span>
        </div>

        <div class="max-w-full overflow-x-auto" data-testid="recap-horizontal-scroll">
            <table class="min-w-max border-separate border-spacing-0 text-left">
                <thead class="bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="sticky left-0 z-30 w-16 min-w-16 border-b border-r border-outline-variant bg-surface-container-low px-3 py-3 text-center">No</th>
                        <th class="sticky left-16 z-30 w-64 min-w-64 border-b border-r border-outline-variant bg-surface-container-low px-4 py-3">Pegawai</th>
                        <th class="sticky left-80 z-30 w-32 min-w-32 border-b border-r border-outline-variant bg-surface-container-low px-4 py-3">Unit</th>
                        @foreach($report['period']['dates'] as $date)
                            @php
                                $headerDate = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $date['date'], 'Asia/Jakarta')->locale('id');
                            @endphp
                            <th data-testid="recap-date-header-{{ $date['date'] }}" class="w-16 min-w-16 border-b border-r border-outline-variant px-2 py-2 text-center last:border-r-0">
                                <span class="block normal-case tracking-normal text-on-surface-variant">{{ $headerDate->translatedFormat('D') }}</span>
                                <span class="block font-numeric-data text-title-md font-bold leading-tight text-on-surface">{{ $headerDate->format('d') }}</span>
                                <span class="block normal-case tracking-normal text-on-surface-variant">{{ $headerDate->translatedFormat('M') }}</span>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse($employees as $row)
                        <tr wire:key="recap-employee-{{ $row['employee']['id'] }}" class="align-top hover:bg-surface-container-low/40">
                            <td data-testid="recap-row-number-{{ $row['employee']['id'] }}" class="sticky left-0 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-3 py-3 text-center align-middle font-numeric-data text-body-sm text-on-surface-variant">{{ $employees->firstItem() + $loop->index }}</td>
                            <td data-testid="recap-employee-{{ $row['employee']['id'] }}" class="sticky left-16 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-4 py-3">
                                <p class="font-label-lg font-semibold text-on-surface">{{ $row['employee']['name'] }}</p>
                                <p class="mt-0.5 text-label-sm text-on-surface-variant">{{ $row['employee']['employment_type_label'] }}</p>
                            </td>
                            <td class="sticky left-80 z-20 border-b border-r border-outline-variant bg-surface-container-lowest px-4 py-3 text-center align-middle text-body-sm text-on-surface">
                                <span>{{ $row['primary_unit']['code'] ?? 'Tanpa Unit Utama' }}</span>
                                @if($row['unit_changed_in_period'])
                                    <span class="mt-1 block text-label-sm text-primary">Unit berubah</span>
                                @endif
                            </td>
                            @foreach($report['period']['dates'] as $date)
                                @php
                                    $cell = $row['cells'][$date['date']];
                                @endphp
                                <td class="border-b border-r border-outline-variant px-1.5 py-2 text-center align-middle last:border-r-0">
                                    <button type="button" wire:click="openCorrection({{ $row['employee']['id'] }}, '{{ $date['date'] }}')" wire:loading.attr="disabled" data-testid="recap-cell-{{ $row['employee']['id'] }}-{{ $date['date'] }}" title="{{ $cell['label'] }}" class="relative mx-auto {{ $statusBadge }} transition-transform hover:scale-105 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60 {{ $cellTone($cell['status']) }}">
                                        {{ $cell['indicator'] }}@if($cell['session_count'] > 1)<sup class="ml-0.5 text-[9px]">{{ $cell['session_count'] }}</sup>@endif
                                        @if($cell['has_missing_checkout'])<span class="absolute right-0.5 top-0.5 h-1.5 w-1.5 rounded-full bg-orange-500" aria-label="Belum check-out"></span>@endif
                                        @if($cell['is_administrative'] ?? false)<span class="absolute -bottom-1 left-1/2 h-1.5 w-5 -translate-x-1/2 rounded-full bg-violet-500" aria-label="Keputusan admin"></span>@endif
                                    </button>
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ 3 + count($report['period']['dates']) }}" class="border-b border-outline-variant px-6 py-12 text-center text-body-md text-on-surface-variant">Tidak ada pegawai yang sesuai filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-outline-variant bg-surface-container-low px-4 py-4 sm:px-5" data-testid="recap-legend" aria-labelledby="recap-legend-title">
            <strong id="recap-legend-title" class="block text-label-lg text-on-surface">Keterangan:</strong>
            <div class="mt-3 grid min-w-0 gap-3 text-body-sm sm:grid-cols-2 xl:flex xl:flex-wrap xl:items-center xl:gap-x-5">
                <span class="flex min-w-0 items-center gap-2">
                    <span class="{{ $statusBadge }} {{ $cellTone('present_evidence') }}" aria-hidden="true">H</span>
                    <span class="min-w-0 text-on-surface-variant">Hadir / ada bukti absensi</span>
                </span>
                <span class="flex min-w-0 items-center gap-2">
                    <span class="{{ $statusBadge }} {{ $cellTone('not_checked_in') }}" aria-hidden="true">B</span>
                    <span class="min-w-0 text-on-surface-variant">Belum absen (sementara)</span>
                </span>
                <span class="flex min-w-0 items-center gap-2">
                    <span class="{{ $statusBadge }} {{ $cellTone('review') }}" aria-hidden="true">?</span>
                    <span class="min-w-0 text-on-surface-variant">Perlu review</span>
                </span>
                <span class="flex min-w-0 items-center gap-2">
                    <span class="{{ $statusBadge }} {{ $cellTone('not_scheduled') }}" aria-hidden="true">—</span>
                    <span class="min-w-0 text-on-surface-variant">Tidak dijadwalkan</span>
                </span>
                <span class="flex min-w-0 items-center gap-2 sm:col-span-2 xl:col-span-1">
                    <span class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap" aria-hidden="true">
                        <span class="{{ $statusBadge }} {{ $cellTone('administrative_present') }}">H</span>
                        <span class="{{ $statusBadge }} {{ $cellTone('administrative_permitted') }}">I</span>
                        <span class="{{ $statusBadge }} {{ $cellTone('administrative_sick') }}">S</span>
                        <span class="{{ $statusBadge }} {{ $cellTone('administrative_absent') }}">A</span>
                    </span>
                    <span class="min-w-0 text-on-surface-variant">Keputusan administratif harian</span>
                </span>
                <span class="flex min-w-0 items-center gap-3 sm:col-span-2 xl:col-span-1">
                    <span class="inline-flex h-3 w-3 shrink-0 rounded-full bg-orange-500 ring-2 ring-orange-100" aria-hidden="true"></span>
                    <span class="min-w-0 text-on-surface-variant">Check-out belum tercatat</span>
                </span>
            </div>
        </div>

        @if($employees->hasPages())
            <div class="border-t border-outline-variant px-4 py-3 sm:px-5">
                {{ $employees->links() }}
            </div>
        @endif
    </section>

    @if($isCorrectionOpen && $correctionDetail !== [])
        @php
            $selectedSession = collect($correctionDetail['sessions'] ?? [])->firstWhere('occurrence_key', $selectedOccurrenceKey);
            $modalDate = \Carbon\CarbonImmutable::parse($correctionDetail['work_date'])->locale('id')->translatedFormat('l, d F Y');
        @endphp
        <div class="fixed inset-0 z-[100] overflow-y-auto bg-inverse-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="attendance-correction-title" @click.self="if (!$wire.pendingCancellationType) $wire.closeCorrection()" data-testid="attendance-correction-modal" x-data x-init="$nextTick(() => $refs.close.focus())" @keydown.escape.window="$wire.pendingCancellationType ? $wire.dismissCancellation() : $wire.closeCorrection()">
            <div class="mx-auto flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-[22px] border border-outline-variant bg-surface-container-lowest shadow-2xl">
                <header class="shrink-0 border-b border-outline-variant px-4 py-4 sm:px-6">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <h2 id="attendance-correction-title" class="text-headline-sm font-headline-sm uppercase tracking-tight text-on-surface">Koreksi Absensi</h2>
                            <p class="mt-2 truncate text-title-md font-bold text-on-surface">{{ $correctionDetail['employee']['name'] }}</p>
                            <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-body-sm text-on-surface-variant">
                                <span><span class="font-semibold">NIP</span> <span class="font-numeric-data">{{ $correctionDetail['employee']['employee_number'] }}</span></span>
                                <span class="text-outline" aria-hidden="true">•</span>
                                <span>{{ $correctionDetail['primary_unit']['name'] ?? 'Tanpa Unit Utama' }}</span>
                            </div>
                            <p class="mt-1.5 inline-flex items-center gap-1.5 text-body-sm font-semibold text-on-surface"><span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">calendar_today</span>{{ $modalDate }}</p>
                        </div>
                        <button x-ref="close" type="button" wire:click="closeCorrection" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-on-surface-variant hover:bg-surface-container-high hover:text-error" aria-label="Tutup modal"><span class="material-symbols-outlined">close</span></button>
                    </div>
                    @unless($canCorrect)
                        <div class="mt-3 rounded-xl border border-blue-200 bg-blue-50 px-3 py-2 text-body-sm text-blue-800">Mode baca saja. Akun ini tidak memiliki hak koreksi absensi.</div>
                    @endunless
                </header>

                <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain p-4 sm:p-6">
                    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.25fr)_minmax(20rem,0.75fr)]" data-testid="correction-two-column-layout">
                        <section class="min-w-0 space-y-5" aria-labelledby="session-correction-title" data-testid="session-correction-column">
                            <div>
                                <p class="text-label-sm font-bold uppercase tracking-[0.14em] text-primary">Sesi Absensi</p>
                                <h3 id="session-correction-title" class="mt-1 text-title-lg font-title-lg text-on-surface">Koreksi per sesi kerja</h3>
                                <p class="mt-1 text-body-sm leading-relaxed text-on-surface-variant">Koreksi sesi tidak mengubah bukti check-in, GPS, selfie, atau jam operasional.</p>
                            </div>

                            @if(($correctionDetail['sessions'] ?? []) === [])
                                <div class="rounded-2xl border border-dashed border-outline-variant px-5 py-8 text-center" data-testid="correction-no-session">
                                    <span class="material-symbols-outlined text-4xl text-outline">event_busy</span>
                                    <p class="mt-2 font-label-lg text-on-surface">Belum ada sesi absensi.</p>
                                    <p class="mt-1 text-body-sm text-on-surface-variant">{{ $correctionDetail['resolution_state'] === 'selected_shift_unresolved' ? 'Shift wajib belum dapat dipastikan.' : 'Tidak ada jadwal sesi pada tanggal ini.' }}</p>
                                </div>
                            @else
                                <div class="grid min-w-0 gap-2 sm:grid-cols-2" data-testid="correction-session-options">
                                    @foreach($correctionDetail['sessions'] as $session)
                                        <button type="button" wire:click="selectCorrectionSession('{{ $session['occurrence_key'] }}')" data-testid="correction-session-{{ $loop->iteration }}" class="min-w-0 rounded-xl border p-3 text-left transition-all {{ $selectedOccurrenceKey === $session['occurrence_key'] ? 'border-primary bg-primary-fixed/40 ring-2 ring-primary/30' : 'border-outline-variant bg-surface-container-lowest hover:border-outline hover:bg-surface-container-low' }}">
                                            <span class="flex min-w-0 items-center justify-between gap-2">
                                                <span class="text-label-sm font-bold uppercase text-on-surface-variant">Sesi {{ $loop->iteration }}</span>
                                                <span class="inline-flex shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-label-sm font-semibold {{ $session['administrative_decision'] ? 'bg-violet-100 text-violet-800' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $session['administrative_decision']['status_label'] ?? 'Belum dikoreksi' }}</span>
                                            </span>
                                            <span class="mt-1 block truncate font-label-lg text-on-surface">{{ $session['shift']['name'] ?? 'Jadwal Reguler' }}</span>
                                            <span class="mt-0.5 block font-numeric-data text-body-sm text-on-surface-variant">{{ $time($session['scheduled_start_at']) }}–{{ $time($session['scheduled_end_at']) }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif

                            @if(is_array($selectedSession))
                                <article class="space-y-4 rounded-xl border border-outline-variant bg-surface-container-low p-4" data-testid="selected-session-detail">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <p class="text-label-sm font-bold uppercase tracking-[0.1em] text-on-surface-variant">Bukti Absensi Asli</p>
                                            <p class="font-label-lg text-on-surface">{{ $selectedSession['shift']['name'] ?? 'Jadwal Reguler' }}</p>
                                            <p class="font-numeric-data text-body-sm text-on-surface-variant">Jadwal {{ $time($selectedSession['scheduled_start_at']) }}–{{ $time($selectedSession['scheduled_end_at']) }}</p>
                                        </div>
                                        <span class="inline-flex shrink-0 whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm font-semibold {{ $selectedSession['has_original_attendance'] ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">{{ $selectedSession['has_original_attendance'] ? 'Attendance Aktual' : 'Sesi virtual jadwal' }}</span>
                                    </div>

                                    @if($selectedSession['evidence'])
                                        @php
                                            $evidence = $selectedSession['evidence'];
                                        @endphp
                                        <div class="grid gap-3 sm:grid-cols-2">
                                            @foreach([['title' => 'Check-in', 'type' => 'check-in', 'at' => $evidence['check_in_at'], 'meta' => $evidence['check_in']], ['title' => 'Check-out', 'type' => 'check-out', 'at' => $evidence['check_out_at'], 'meta' => $evidence['check_out']]] as $side)
                                                <div wire:key="correction-evidence-{{ $evidence['attendance_id'] }}-{{ $side['type'] }}" class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-3" data-testid="original-{{ $side['type'] }}">
                                                    <p class="text-label-sm font-bold uppercase text-on-surface-variant">{{ $side['title'] }}</p>
                                                    <p class="mt-1 font-numeric-data text-xl font-bold text-on-surface">{{ $side['at'] === null && $side['title'] === 'Check-out' ? 'Belum check-out' : $time($side['at']) }}</p>
                                                    <p class="mt-2 text-body-sm text-on-surface-variant">{{ $side['meta']['location_name'] ?? 'Lokasi tidak tersedia' }}</p>
                                                    <p class="mt-0.5 break-words text-[12px] text-on-surface-variant">GPS: {{ $side['meta']['latitude'] ?? '—' }}, {{ $side['meta']['longitude'] ?? '—' }}</p>
                                                    <p class="mt-0.5 text-[12px] text-on-surface-variant">Akurasi {{ $side['meta']['accuracy_meters'] ?? '—' }} m · Jarak {{ $side['meta']['distance_meters'] ?? '—' }} m</p>
                                                    @if($side['meta']['selfie_deleted'] ?? false)
                                                        <div data-testid="correction-selfie-deleted-{{ $side['type'] }}" class="mt-3 flex aspect-[4/3] w-full items-center justify-center overflow-hidden rounded-lg bg-surface-container-low p-4 text-center text-body-sm text-on-surface-variant">
                                                            <span><span class="material-symbols-outlined mb-1 block text-3xl text-outline" aria-hidden="true">image_not_supported</span>Foto telah dihapus</span>
                                                        </div>
                                                    @elseif($side['meta']['selfie_available'])
                                                        <div
                                                            x-data="{ imageFailed: false }"
                                                            data-testid="correction-selfie-{{ $side['type'] }}"
                                                            class="mt-3 aspect-[4/3] w-full overflow-hidden rounded-lg bg-surface-container-low"
                                                        >
                                                            <span class="sr-only">Selfie tersedia</span>
                                                            <img
                                                                x-show="!imageFailed"
                                                                x-on:error="imageFailed = true"
                                                                src="{{ route('daily-attendance-monitoring.selfie', ['attendance' => $evidence['attendance_id'], 'type' => $side['type']]) }}"
                                                                alt="Selfie {{ strtolower($side['title']) }} {{ $correctionDetail['employee']['name'] }}"
                                                                class="aspect-[4/3] h-full w-full object-contain"
                                                                loading="lazy"
                                                                referrerpolicy="no-referrer"
                                                            >
                                                            <div x-show="imageFailed" x-cloak data-testid="correction-selfie-fallback-{{ $side['type'] }}" class="flex h-full w-full items-center justify-center p-4 text-center text-body-sm text-on-surface-variant">
                                                                <span><span class="material-symbols-outlined mb-1 block text-3xl text-outline" aria-hidden="true">broken_image</span>Foto tidak tersedia</span>
                                                            </div>
                                                        </div>
                                                    @else
                                                        <div data-testid="correction-selfie-unavailable-{{ $side['type'] }}" class="mt-3 flex aspect-[4/3] w-full items-center justify-center overflow-hidden rounded-lg bg-surface-container-low p-4 text-center text-body-sm text-on-surface-variant">
                                                            <span><span class="material-symbols-outlined mb-1 block text-3xl text-outline" aria-hidden="true">add_a_photo</span>Foto tidak tersedia</span>
                                                        </div>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @else
                                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-body-sm text-amber-800">Belum ada bukti absensi aktual. Penetapan Hadir di bawah adalah keputusan administratif, bukan bukti GPS.</div>
                                    @endif

                                </article>

                                <div class="space-y-4 rounded-xl border border-violet-200 bg-violet-50/60 p-4" data-testid="session-correction-form-card">
                                    <div>
                                        <p class="font-label-lg text-violet-950">Koreksi Satu Sesi</p>
                                        <p class="mt-0.5 text-body-sm text-violet-800">Berlaku hanya untuk sesi atau shift yang sedang dipilih.</p>
                                    </div>

                                    @if($selectedSession['administrative_decision'])
                                        <div class="rounded-xl border border-violet-200 bg-surface-container-lowest p-3 text-body-sm text-violet-900">
                                            <p class="font-semibold">Keputusan sesi: {{ $selectedSession['administrative_decision']['status_label'] }}</p>
                                            @if(filled($selectedSession['administrative_decision']['reason']))
                                                <p class="mt-1">{{ $selectedSession['administrative_decision']['reason'] }}</p>
                                            @endif
                                            <p class="mt-1 text-label-sm text-violet-700">Terakhir oleh: {{ $selectedSession['administrative_decision']['updated_by'] ?? 'editor yang sudah tidak tersedia' }}</p>
                                        </div>
                                    @endif

                                    @if($canCorrect)
                                        <form wire:submit="saveSessionCorrection" class="space-y-3">
                                            <label class="block text-label-md text-on-surface">Status Administratif Sesi
                                                <select wire:model="sessionStatus" class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest">
                                                    <option value="">Pilih status</option>
                                                    @foreach($administrativeStatusOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                                </select>
                                                @error('sessionStatus')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
                                            </label>
                                            <label class="block text-label-md text-on-surface">Alasan Koreksi Sesi (Opsional)
                                                <textarea wire:model="sessionReason" maxlength="1000" rows="3" class="mt-1 block w-full rounded-xl border-outline-variant bg-surface-container-lowest" placeholder="Tambahkan keterangan jika diperlukan..."></textarea>
                                                @error('sessionReason')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
                                                @error('occurrence_key')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
                                            </label>
                                            <div class="flex flex-col gap-2 pt-1 sm:flex-row sm:items-center {{ $sessionDecisionToken !== '' ? 'sm:justify-between' : 'sm:justify-end' }}">
                                                @if($sessionDecisionToken !== '')
                                                    <button type="button" wire:click="confirmCancelSessionCorrection" wire:loading.attr="disabled" wire:target="confirmCancelSessionCorrection,executePendingCancellation" class="w-full rounded-xl border border-error px-4 py-2.5 font-label-md text-error hover:bg-error-container disabled:opacity-60 sm:w-auto">Batalkan Koreksi Sesi</button>
                                                @endif
                                                <button type="submit" wire:loading.attr="disabled" wire:target="saveSessionCorrection" class="w-full rounded-xl bg-primary px-4 py-2.5 font-label-md text-on-primary disabled:opacity-60 sm:w-auto"><span wire:loading.remove wire:target="saveSessionCorrection">Simpan Koreksi Sesi</span><span wire:loading wire:target="saveSessionCorrection">Menyimpan...</span></button>
                                            </div>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </section>

                        <section class="min-w-0 space-y-4 rounded-xl border border-outline-variant bg-surface-container-low p-4" aria-labelledby="daily-correction-title" data-testid="daily-correction-column">
                            <div>
                                <p class="text-label-sm font-bold uppercase tracking-[0.14em] text-primary">Keputusan Rekap Harian</p>
                                <h3 id="daily-correction-title" class="mt-1 text-title-lg font-title-lg text-on-surface">Keputusan satu tanggal</h3>
                                <p class="mt-1 text-body-sm leading-relaxed text-on-surface-variant">Status ini menentukan H/I/S/A pada tabel Rekap untuk tanggal tersebut.</p>
                                <p class="mt-2 rounded-lg bg-surface-container-lowest px-3 py-2 text-label-sm text-on-surface-variant">Terpisah dari koreksi sesi dan berlaku untuk seluruh hari pegawai.</p>
                            </div>

                            @if($correctionDetail['daily_decision'])
                                <div class="rounded-xl border border-violet-200 bg-violet-50 p-4 text-violet-900" data-testid="daily-decision-summary">
                                    <p class="font-label-lg">Keputusan harian: {{ $correctionDetail['daily_decision']['status_label'] }}</p>
                                    @if(filled($correctionDetail['daily_decision']['reason']))
                                        <p class="mt-1 text-body-sm">{{ $correctionDetail['daily_decision']['reason'] }}</p>
                                    @endif
                                    <p class="mt-2 text-label-sm text-violet-700">Terakhir oleh: {{ $correctionDetail['daily_decision']['updated_by'] ?? 'editor yang sudah tidak tersedia' }}</p>
                                </div>
                            @else
                                <div class="rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest p-4 text-body-sm text-on-surface-variant">Belum ada keputusan harian. Rekap masih menggunakan indikator mesin.</div>
                            @endif

                            @if($canCorrect)
                                <form wire:submit="saveDailyDecision" class="space-y-3 rounded-xl border border-outline-variant bg-surface-container-lowest p-4" data-testid="daily-correction-form-card">
                                    <label class="block text-label-md text-on-surface">Status Rekap Harian
                                        <select wire:model="dailyStatus" class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest">
                                            <option value="">Pilih status</option>
                                            @foreach($administrativeStatusOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                        </select>
                                        @error('dailyStatus')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
                                    </label>
                                    <label class="block text-label-md text-on-surface">Alasan Keputusan Harian (Opsional)
                                        <textarea wire:model="dailyReason" maxlength="1000" rows="4" class="mt-1 block w-full rounded-xl border-outline-variant bg-surface-container-lowest" placeholder="Tambahkan keterangan jika diperlukan..."></textarea>
                                        @error('dailyReason')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
                                    </label>
                                    <div class="flex flex-col gap-2 pt-1 sm:flex-row sm:items-stretch {{ $dailyDecisionToken !== '' ? 'sm:justify-between' : 'sm:justify-end' }}">
                                        @if($dailyDecisionToken !== '')
                                            <button type="button" wire:click="confirmCancelDailyDecision" wire:loading.attr="disabled" wire:target="confirmCancelDailyDecision,executePendingCancellation" class="w-full rounded-xl border border-error inline-flex min-h-12 min-w-0 items-center justify-center px-3 py-2.5 text-center font-label-md leading-tight text-error hover:bg-error-container disabled:opacity-60 sm:flex-1 sm:basis-0">Batalkan Keputusan Harian</button>
                                        @endif
                                        <button type="submit" wire:loading.attr="disabled" wire:target="saveDailyDecision" class="w-full rounded-xl bg-primary inline-flex min-h-12 min-w-0 items-center justify-center px-3 py-2.5 text-center font-label-md leading-tight text-on-primary disabled:opacity-60 {{ $dailyDecisionToken !== '' ? 'sm:flex-1 sm:basis-0' : 'sm:w-auto' }}"><span wire:loading.remove wire:target="saveDailyDecision">Simpan Keputusan Harian</span><span wire:loading wire:target="saveDailyDecision">Menyimpan...</span></button>
                                    </div>
                                </form>
                            @endif
                        </section>
                    </div>

                    @if($correctionConflictMessage !== '')
                        <div class="mt-4 rounded-xl border border-error bg-error-container p-3 text-body-sm text-on-error-container" data-testid="correction-conflict">
                            <p>{{ $correctionConflictMessage }}</p>
                            <button type="button" wire:click="refreshCorrectionDecisions" class="mt-2 font-label-md underline">Muat keputusan terbaru</button>
                        </div>
                    @endif
                </div>

                <footer class="flex shrink-0 justify-end border-t border-outline-variant px-4 py-3 sm:px-6">
                    <button type="button" wire:click="closeCorrection" class="rounded-xl border border-outline px-5 py-2.5 font-label-md text-on-surface hover:bg-surface-container-low">Tutup</button>
                </footer>
            </div>

            @if($pendingCancellationType !== '')
                @php
                    $isDailyCancellation = $pendingCancellationType === 'daily';
                    $cancelTitle = $isDailyCancellation ? 'Batalkan Keputusan Harian?' : 'Batalkan Koreksi Sesi?';
                    $cancelDescription = $isDailyCancellation
                        ? 'Status kehadiran akan kembali menggunakan indikator absensi asli. Data GPS, selfie, dan jam absensi tidak berubah.'
                        : 'Status administratif sesi ini akan dihapus dan kembali menggunakan data absensi asli.';
                @endphp
                <div class="fixed inset-0 z-[120] flex items-center justify-center bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="cancel-correction-title" data-testid="cancel-confirmation-modal" @click.self="$wire.dismissCancellation()">
                    <div class="w-full max-w-md rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                        <div class="flex items-start gap-4">
                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-error-container text-error">
                                <span class="material-symbols-outlined" aria-hidden="true">warning</span>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h3 id="cancel-correction-title" class="text-headline-sm font-headline-sm text-on-surface">{{ $cancelTitle }}</h3>
                                <p class="mt-2 text-body-md text-on-surface-variant">{{ $cancelDescription }}</p>
                            </div>
                            <button type="button" wire:click="dismissCancellation" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-on-surface" aria-label="Tutup konfirmasi">
                                <span class="material-symbols-outlined">close</span>
                            </button>
                        </div>

                        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                            <button type="button" wire:click="dismissCancellation" wire:loading.attr="disabled" wire:target="executePendingCancellation" class="min-h-11 rounded-xl border border-outline px-5 py-2.5 font-label-lg text-on-surface hover:bg-surface-container-low disabled:opacity-60">Kembali</button>
                            <button type="button" wire:click="executePendingCancellation" wire:loading.attr="disabled" wire:target="executePendingCancellation" data-testid="confirm-cancel-action" class="min-h-11 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error disabled:opacity-60">
                                <span wire:loading.remove wire:target="executePendingCancellation">Ya, Batalkan</span>
                                <span wire:loading wire:target="executePendingCancellation">Membatalkan...</span>
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
