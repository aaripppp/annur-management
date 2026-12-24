<div class="space-y-6">
    @php
        $statusClass = fn (string $code): string => match ($code) {
            'completed' => 'border-[#86EFAC] bg-[#BBF7D0] text-[#166534]',
            'present' => 'border-[#93C5FD] bg-[#BFDBFE] text-[#1E40AF]',
            'not_checked_in' => 'border-[#FCD34D] bg-[#FDE68A] text-[#92400E]',
            'waiting_checkout' => 'border-[#FDE047] bg-[#FEF08A] text-[#854D0E]',
            'checkout_open' => 'border-[#C4B5FD] bg-[#DDD6FE] text-[#5B21B6]',
            'missing_checkout' => 'border-[#FDBA74] bg-[#FED7AA] text-[#9A3412]',
            'temporary_absent' => 'border-[#FCA5A5] bg-[#FECACA] text-[#991B1B]',
            'no_shift_session' => 'border-[#67E8F9] bg-[#A5F3FC] text-[#155E75]',
            'no_schedule' => 'border-[#CBD5E1] bg-[#E2E8F0] text-[#334155]',
            default => 'border-[#CBD5E1] bg-[#E2E8F0] text-[#334155]',
        };
        $statusLabel = fn (string $code, string $fallback): string => match ($code) {
            'checkout_open' => 'Waktunya Pulang',
            'no_shift_session' => 'Belum Ada Sesi',
            default => $fallback,
        };
        $lateShort = function (int $minutes): string {
            if ($minutes <= 0) {
                return '0m';
            }

            $hours = intdiv($minutes, 60);
            $remainingMinutes = $minutes % 60;

            return trim(($hours > 0 ? $hours.'j' : '').($hours > 0 && $remainingMinutes > 0 ? ' ' : '').($remainingMinutes > 0 ? $remainingMinutes.'m' : ''));
        };
        $lateLong = function (int $minutes): string {
            if ($minutes <= 0) {
                return 'Tidak terlambat';
            }

            $hours = intdiv($minutes, 60);
            $remainingMinutes = $minutes % 60;

            return trim(($hours > 0 ? $hours.' jam' : '').($hours > 0 && $remainingMinutes > 0 ? ' ' : '').($remainingMinutes > 0 ? $remainingMinutes.' menit' : ''));
        };
        $time = fn (?string $value): string => $value === null ? '—' : \Carbon\CarbonImmutable::parse($value)->timezone(config('app.timezone', 'Asia/Jakarta'))->format('H.i');
        $dateLabel = fn (string $value): string => \Carbon\CarbonImmutable::parse($value)->locale('id')->translatedFormat('d M Y');
        $fullDateLabel = fn (string $value): string => \Carbon\CarbonImmutable::parse($value)->locale('id')->translatedFormat('l, d F Y');
        $dateTimeLabel = fn (?string $value): string => $value === null ? '—' : \Carbon\CarbonImmutable::parse($value)->timezone(config('app.timezone', 'Asia/Jakarta'))->locale('id')->translatedFormat('d M Y, H.i');
        $number = fn (mixed $value, int $decimals = 1): string => $value === null ? '—' : number_format((float) $value, $decimals, ',', '.');
        $distance = function (mixed $value): ?string {
            if ($value === null) {
                return null;
            }

            $distance = (float) $value;
            $decimals = $distance === floor($distance) ? 0 : 1;

            return number_format($distance, $decimals, ',', '.').' m';
        };
        $summaryCards = [
            ['key' => 'total_employees', 'label' => 'TOTAL PEGAWAI', 'icon' => 'groups', 'tone' => 'bg-slate-100 text-slate-700'],
            ['key' => 'checked_in', 'label' => 'SUDAH ABSEN', 'icon' => 'check_circle', 'tone' => 'bg-emerald-50 text-emerald-700'],
            ['key' => 'not_checked_in', 'label' => 'BELUM ABSEN', 'icon' => 'schedule', 'tone' => 'bg-amber-50 text-amber-700'],
        ];
        if (($report['summary']['not_scheduled'] ?? 0) > 0) {
            $summaryCards[] = ['key' => 'not_scheduled', 'label' => 'BELUM TERJADWAL', 'icon' => 'event_busy', 'tone' => 'bg-orange-50 text-orange-700', 'highlight' => 'border-orange-200 bg-orange-50/60'];
        }
    @endphp

    <header class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            <h1 class="text-display-sm font-display-sm text-on-surface">Monitoring Absensi</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Pantau kehadiran, sesi shift, GPS, dan selfie pegawai berdasarkan waktu server.</p>
        </div>
        <button
            type="button"
            data-testid="monitoring-refresh"
            wire:click="refreshData"
            wire:loading.attr="disabled"
            wire:target="refreshData"
            class="inline-flex min-h-10 shrink-0 items-center justify-center gap-2 self-start rounded-xl border border-outline-variant bg-surface-container-lowest px-3.5 py-2 text-label-md font-semibold text-on-surface shadow-sm transition-colors hover:bg-surface-container-low focus:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-wait disabled:opacity-60 sm:self-auto"
        >
            <span class="material-symbols-outlined text-[18px]" wire:loading.remove wire:target="refreshData" aria-hidden="true">refresh</span>
            <span class="material-symbols-outlined animate-spin text-[18px]" wire:loading wire:target="refreshData" aria-hidden="true">progress_activity</span>
            Refresh Data
        </button>
    </header>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter monitoring absensi">
        <div class="grid gap-4 md:grid-cols-3">
            <label class="text-label-md text-on-surface">Cari Pegawai
                <span class="relative mt-1 block">
                    <span class="material-symbols-outlined pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[20px] text-on-surface-variant" aria-hidden="true">search</span>
                    <input type="search" wire:model.live.debounce.300ms="search" data-testid="monitoring-search" maxlength="100" class="block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest pl-10 text-body-md focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
                </span>
                @error('search')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>
            <label class="text-label-md text-on-surface">Tanggal Monitoring
                <input type="date" wire:model.live="monitoringDate" data-testid="monitoring-date" class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                @error('monitoringDate')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>
            <label class="text-label-md text-on-surface">Unit Utama
                <select wire:model.live="unitFilter" data-testid="monitoring-unit-filter" @disabled($isTuUnit) class="mt-1 block min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary disabled:bg-surface-container-low disabled:text-on-surface-variant">
                    @unless($isTuUnit)<option value="">Semua Unit</option>@endunless
                    @foreach ($unitOptions as $unit)
                        <option value="{{ $unit['id'] }}">{{ $unit['code'] }} · {{ $unit['name'] }}</option>
                    @endforeach
                </select>
                @error('unitFilter')<span class="mt-1 block text-body-sm text-error">{{ $message }}</span>@enderror
            </label>
        </div>
    </section>

    <section aria-labelledby="daily-summary-title">
        <div class="mb-3">
            <h2 id="daily-summary-title" class="text-title-lg font-title-lg text-on-surface">Ringkasan Harian</h2>
            <p class="mt-1 text-body-sm text-on-surface-variant">{{ $dateLabel($report['work_date']) }} · setiap pegawai dihitung sekali</p>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($summaryCards as $card)
                <article data-testid="summary-{{ $card['key'] }}" class="rounded-xl border p-4 shadow-sm transition-shadow hover:shadow-md {{ $card['highlight'] ?? 'border-outline-variant bg-surface-container-lowest' }}">
                    <div class="flex items-center justify-between gap-3">
                        <span class="material-symbols-outlined rounded-lg p-2 text-[20px] {{ $card['tone'] }}" aria-hidden="true">{{ $card['icon'] }}</span>
                        <strong class="font-numeric-data text-headline-md text-on-surface">{{ $report['summary'][$card['key']] }}</strong>
                    </div>
                    <p class="mt-2 text-label-md font-semibold text-on-surface">{{ $card['label'] }}</p>
                </article>
            @endforeach
        </div>
    </section>

    <section class="relative overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest" aria-labelledby="attendance-list-title">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant px-4 py-3 sm:px-5">
            <div>
                <h2 id="attendance-list-title" class="text-title-lg font-title-lg text-on-surface">Daftar Pegawai</h2>
                <p class="text-body-sm text-on-surface-variant">{{ number_format($employees->total(), 0, ',', '.') }} pegawai ditemukan</p>
            </div>
            <span class="rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant">Waktu server {{ $time($report['server_now']) }}</span>
        </div>

        <div class="flex gap-2 overflow-x-auto border-b border-outline-variant px-4 py-3 sm:px-5" role="tablist" aria-label="Status Check-in pegawai">
            @foreach ([
                ['value' => 'checked_in', 'label' => 'SUDAH ABSEN', 'count' => $report['summary']['checked_in']],
                ['value' => 'not_checked_in', 'label' => 'BELUM ABSEN', 'count' => $report['summary']['not_checked_in']],
            ] as $tab)
                <button
                    type="button"
                    role="tab"
                    data-testid="monitoring-tab-{{ $tab['value'] }}"
                    wire:click="$set('attendanceTab', '{{ $tab['value'] }}')"
                    aria-selected="{{ $attendanceTab === $tab['value'] ? 'true' : 'false' }}"
                    class="inline-flex min-h-10 shrink-0 items-center gap-2 rounded-xl border px-3.5 py-2 text-label-sm font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary {{ $attendanceTab === $tab['value'] ? 'border-primary bg-primary text-on-primary shadow-sm' : 'border-outline-variant bg-surface-container-lowest text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface' }}"
                >
                    {{ $tab['label'] }}
                    <span data-testid="monitoring-tab-count-{{ $tab['value'] }}" data-count="{{ $tab['count'] }}" class="rounded-full px-2 py-0.5 font-numeric-data text-[11px] {{ $attendanceTab === $tab['value'] ? 'bg-on-primary/15 text-on-primary' : 'bg-surface-container-high text-on-surface' }}">{{ $tab['count'] }}</span>
                </button>
            @endforeach
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[1440px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-4 py-3">Pegawai</th>
                        <th class="px-4 py-3">Unit</th>
                        <th class="px-4 py-3">Jadwal / Shift</th>
                        <th class="px-4 py-3">Masuk</th>
                        <th class="min-w-56 px-4 py-3">Lokasi Absen</th>
                        <th class="px-4 py-3">Pulang</th>
                        <th class="min-w-64 px-3 py-3">Status</th>
                        <th class="w-20 px-4 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($employees as $row)
                        <tr wire:key="monitoring-employee-{{ $row['employee']['id'] }}" class="align-middle transition-colors hover:bg-surface-container-low/60">
                            <td data-testid="monitoring-row-number-{{ $row['employee']['id'] }}" class="px-4 py-2.5 text-center font-numeric-data text-body-sm text-on-surface-variant">{{ $employees->firstItem() + $loop->index }}</td>
                            <td class="px-4 py-2.5">
                                <p class="font-label-lg text-on-surface">{{ $row['employee']['name'] }}</p>
                                <p class="mt-0.5 font-numeric-data text-body-sm text-on-surface-variant">{{ $row['employee']['employee_number'] }}</p>
                            </td>
                            <td class="px-4 py-2.5 text-body-sm text-on-surface">{{ $row['primary_unit']['code'] ?? 'Tanpa Unit Utama' }}</td>
                            <td class="px-4 py-2.5">
                                @if ($row['sessions'] !== [])
                                    <div class="space-y-1.5">
                                        @foreach ($row['sessions'] as $session)
                                            <div class="text-body-sm text-on-surface">
                                                <span class="font-label-md">{{ count($row['sessions']) > 1 ? 'Shift '.$loop->iteration.' · ' : '' }}{{ $session['shift']['name'] ?? 'Jadwal Reguler' }}</span>
                                                <span class="block text-on-surface-variant">{{ $time($session['scheduled_start_at']) }}–{{ $time($session['scheduled_end_at']) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @elseif (($row['schedule']['is_working_day'] ?? false) === true)
                                    <p class="text-body-sm text-on-surface">Jadwal Reguler<span class="block text-on-surface-variant">{{ $time($row['schedule']['scheduled_start_at']) }}–{{ $time($row['schedule']['scheduled_end_at']) }}</span></p>
                                @else
                                    <span class="text-body-sm text-on-surface-variant">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="space-y-1.5 font-numeric-data text-body-sm text-on-surface">
                                    @forelse ($row['sessions'] as $session)
                                        <p>{{ count($row['sessions']) > 1 ? 'S'.$loop->iteration.' · ' : '' }}{{ $time($session['check_in_at']) }}</p>
                                    @empty
                                        <p>—</p>
                                    @endforelse
                                </div>
                            </td>
                            <td data-testid="table-location-{{ $row['employee']['id'] }}" class="min-w-56 max-w-72 px-4 py-2.5 align-middle">
                                <div class="space-y-1.5">
                                    @forelse ($row['sessions'] as $session)
                                        @if ($session['check_in_at'] === null)
                                            <p data-testid="table-session-location-{{ $session['id'] }}" class="text-body-sm text-on-surface-variant">—</p>
                                        @else
                                            <div data-testid="table-session-location-{{ $session['id'] }}" class="flex items-start gap-2 text-body-sm">
                                                <span class="material-symbols-outlined mt-0.5 shrink-0 text-[18px] text-primary" aria-hidden="true">location_on</span>
                                                <div class="min-w-0">
                                                    <p class="line-clamp-2 break-words font-label-md leading-5 text-on-surface">{{ filled($session['check_in']['location_name'] ?? null) ? $session['check_in']['location_name'] : 'Lokasi tidak tersedia' }}</p>
                                                    @if (($sessionDistance = $distance($session['check_in']['distance_meters'] ?? null)) !== null)
                                                        <p data-testid="table-session-distance-{{ $session['id'] }}" class="font-numeric-data text-label-sm text-on-surface-variant">Jarak {{ $sessionDistance }}</p>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                    @empty
                                        <p data-testid="table-location-empty-{{ $row['employee']['id'] }}" class="text-body-sm text-on-surface-variant">—</p>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="space-y-1.5 font-numeric-data text-body-sm text-on-surface">
                                    @forelse ($row['sessions'] as $session)
                                        <p>{{ count($row['sessions']) > 1 ? 'S'.$loop->iteration.' · ' : '' }}{{ $time($session['check_out_at']) }}</p>
                                    @empty
                                        <p>—</p>
                                    @endforelse
                                </div>
                            </td>
                            <td class="min-w-64 px-3 py-2.5">
                                <div data-testid="table-status-{{ $row['employee']['id'] }}" class="flex flex-wrap items-center gap-1.5">
                                    @if ($row['sessions'] !== [])
                                        @foreach ($row['sessions'] as $session)
                                            <span class="inline-flex flex-wrap items-center gap-1.5" data-testid="table-session-status-{{ $session['id'] }}">
                                                @if (count($row['sessions']) > 1)
                                                    <span class="font-numeric-data text-[11px] font-semibold text-on-surface-variant">S{{ $loop->iteration }}</span>
                                                @endif
                                                <span data-testid="table-primary-status-{{ $session['id'] }}" class="inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $statusClass($session['status']['code']) }}">{{ $statusLabel($session['status']['code'], $session['status']['label']) }}</span>
                                                @if ($session['is_late'] && $session['late_minutes'] > 0)
                                                    <span data-testid="table-late-status-{{ $session['id'] }}" class="inline-flex items-center whitespace-nowrap rounded-full border border-[#FDA4AF] bg-[#FECDD3] px-2 py-0.5 text-[11px] font-semibold text-[#9F1239]">Telat {{ $lateShort($session['late_minutes']) }}</span>
                                                @endif
                                                @if (($session['administrative_decision'] ?? null) !== null)
                                                    <span data-testid="table-session-correction-{{ $session['id'] }}" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full border border-violet-300 bg-violet-100 px-2 py-0.5 text-[11px] font-semibold text-violet-800">Dikoreksi Admin: {{ $session['administrative_decision']['label'] }}</span>
                                                @endif
                                            </span>
                                            @if (! $loop->last)<span class="text-outline" aria-hidden="true">·</span>@endif
                                        @endforeach
                                    @else
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $statusClass($row['status']['code']) }}">{{ $statusLabel($row['status']['code'], $row['status']['label']) }}</span>
                                        @foreach (($row['session_corrections'] ?? []) as $occurrenceKey => $correction)
                                            <span data-testid="table-virtual-correction-{{ $row['employee']['id'] }}" data-occurrence-key="{{ $occurrenceKey }}" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full border border-violet-300 bg-violet-100 px-2 py-0.5 text-[11px] font-semibold text-violet-800">Dikoreksi Admin: {{ $correction['label'] }}</span>
                                        @endforeach
                                    @endif
                                    @if (($row['daily_decision'] ?? null) !== null)
                                        <span data-testid="table-daily-decision-{{ $row['employee']['id'] }}" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full border border-violet-400 bg-violet-50 px-2 py-0.5 text-[11px] font-semibold text-violet-900">Admin: {{ $row['daily_decision']['label'] }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openDetail({{ $row['employee']['id'] }})" wire:loading.attr="disabled" wire:target="openDetail({{ $row['employee']['id'] }})" data-testid="monitoring-detail-{{ $row['employee']['id'] }}" class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-primary transition-colors hover:bg-primary/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60" title="Lihat detail" aria-label="Lihat detail {{ $row['employee']['name'] }}">
                                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">visibility</span>
                                </button>
                            </td>
                        </tr>
                    @empty
                        @php
                            $emptyMessage = match (true) {
                                $report['summary']['total_employees'] === 0 => 'Tidak ada pegawai pada tanggal dan unit ini.',
                                trim($search) !== '' => 'Tidak ada pegawai yang sesuai dengan pencarian.',
                                $attendanceTab === 'checked_in' => 'Belum ada pegawai yang melakukan Check-in pada tanggal ini.',
                                default => 'Semua pegawai sudah melakukan Check-in pada tanggal ini.',
                            };
                        @endphp
                        <tr><td colspan="9" class="px-5 py-14 text-center"><span class="material-symbols-outlined text-4xl text-outline" aria-hidden="true">person_search</span><p data-testid="monitoring-empty-state" class="mt-2 text-body-md text-on-surface-variant">{{ $emptyMessage }}</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($employees->hasPages())
            <div class="border-t border-outline-variant p-4">{{ $employees->links(data: ['scrollTo' => false]) }}</div>
        @endif

        <div wire:loading.flex wire:target="monitoringDate,unitFilter,search,attendanceTab,gotoPage,previousPage,nextPage" class="absolute inset-0 z-10 items-center justify-center bg-surface-container-lowest/75 backdrop-blur-[1px]" role="status">
            <span class="inline-flex items-center gap-2 rounded-full bg-surface-container-high px-4 py-2 text-label-md text-on-surface"><span class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>Memuat data...</span>
        </div>
    </section>

    @if ($isDetailOpen && $detail !== [])
        @php
            $avatarInitials = collect(preg_split('/\s+/', trim($detail['employee']['name'])) ?: [])
                ->filter()
                ->take(2)
                ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
                ->implode('');
            $headerLateMinutes = (int) (collect($detail['sessions'])->where('is_late', true)->max('late_minutes') ?? 0);
        @endphp
        <div class="fixed inset-0 z-[90] flex items-center justify-center overflow-hidden bg-inverse-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="attendance-detail-title" wire:click.self="closeDetail" data-testid="attendance-detail-modal" x-data x-init="$nextTick(() => $refs.close.focus())" @keydown.escape.window="$wire.closeDetail()">
            <div class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-[22px] border border-outline-variant bg-surface-container-lowest shadow-2xl">
                <header class="shrink-0 border-b border-outline-variant px-4 pb-4 pt-4 sm:px-6 sm:pb-5 sm:pt-5">
                    <div class="flex items-center justify-between gap-4">
                        <h2 id="attendance-detail-title" class="text-[22px] font-bold leading-tight text-on-surface sm:text-2xl">Detail Absensi</h2>
                        <button x-ref="close" type="button" wire:click="closeDetail" data-testid="attendance-detail-close" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-on-surface-variant transition-colors hover:bg-surface-container-high hover:text-error focus:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Tutup detail"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                    </div>

                    <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex min-w-0 items-center gap-3" data-testid="detail-employee-identity">
                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-primary-fixed font-semibold text-primary" data-testid="detail-employee-avatar" aria-hidden="true">{{ $avatarInitials }}</div>
                            <div class="min-w-0">
                                <p class="truncate text-base font-bold text-on-surface" data-testid="detail-employee-name">{{ $detail['employee']['name'] }}</p>
                                <p class="mt-0.5 truncate text-body-sm text-on-surface-variant"><span class="font-numeric-data" data-testid="detail-employee-number">{{ $detail['employee']['employee_number'] }}</span> · <span data-testid="detail-employee-unit">{{ $detail['primary_unit']['name'] ?? 'Tanpa Unit Utama' }}</span></p>
                                <p class="mt-0.5 text-body-sm text-on-surface-variant" data-testid="detail-work-date">{{ $fullDateLabel($detail['work_date']) }}</p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 sm:justify-end" data-testid="detail-header-badges">
                            <span class="inline-flex items-center whitespace-nowrap rounded-full border px-2.5 py-1 text-label-sm font-semibold {{ $statusClass($detail['status']['code']) }}">{{ $statusLabel($detail['status']['code'], $detail['status']['label']) }}</span>
                            @if ($detail['is_late'] && $headerLateMinutes > 0)
                                <span class="inline-flex items-center whitespace-nowrap rounded-full border border-[#FDA4AF] bg-[#FECDD3] px-2.5 py-1 text-label-sm font-semibold text-[#9F1239]">Terlambat {{ $lateLong($headerLateMinutes) }}</span>
                            @endif
                            @if (($detail['daily_decision'] ?? null) !== null)
                                <span data-testid="detail-daily-decision-badge" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full border border-violet-400 bg-violet-50 px-2.5 py-1 text-label-sm font-semibold text-violet-900">Admin: {{ $detail['daily_decision']['label'] }}</span>
                            @endif
                        </div>
                    </div>
                </header>

                <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain p-4 sm:p-6">
                    @if (($detail['daily_decision'] ?? null) !== null)
                        <section data-testid="detail-daily-decision" class="mb-5 rounded-xl border border-violet-200 bg-violet-50 p-4 text-violet-950" aria-label="Keputusan administratif harian">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="text-label-sm font-semibold uppercase tracking-wide text-violet-700">Keputusan Administratif Harian</p>
                                    <p class="mt-1 text-title-md font-semibold">{{ $detail['daily_decision']['label'] }}</p>
                                </div>
                                <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-violet-100 px-2.5 py-1 text-label-sm font-semibold text-violet-800">Admin: {{ $detail['daily_decision']['label'] }}</span>
                            </div>
                            @if (filled($detail['daily_decision']['reason'] ?? null))
                                <p class="mt-2 text-body-sm">{{ $detail['daily_decision']['reason'] }}</p>
                            @endif
                            @if (filled($detail['daily_decision']['updated_by'] ?? null) || filled($detail['daily_decision']['updated_at'] ?? null))
                                <p class="mt-2 text-label-sm text-violet-700">
                                    Terakhir diperbarui
                                    @if (filled($detail['daily_decision']['updated_by'] ?? null))
                                        oleh {{ $detail['daily_decision']['updated_by'] }}
                                    @endif
                                    @if (filled($detail['daily_decision']['updated_at'] ?? null))
                                        · {{ $dateTimeLabel($detail['daily_decision']['updated_at']) }}
                                    @endif
                                </p>
                            @endif
                        </section>
                    @endif

                    @if ($detail['sessions'] === [])
                        <div class="rounded-2xl border border-dashed border-outline-variant px-5 py-10 text-center">
                            <span class="material-symbols-outlined text-4xl text-outline" aria-hidden="true">event_busy</span>
                            <p class="mt-2 text-title-md text-on-surface">Belum ada sesi absensi</p>
                            <p class="mt-1 text-body-sm text-on-surface-variant">{{ $statusLabel($detail['status']['code'], $detail['status']['label']) }}</p>
                        </div>
                        @foreach (($detail['session_corrections'] ?? []) as $occurrenceKey => $correction)
                            <section data-testid="detail-virtual-session-correction" data-occurrence-key="{{ $occurrenceKey }}" class="mt-4 rounded-xl border border-violet-200 bg-violet-50 p-4 text-violet-950" aria-label="Koreksi administratif sesi virtual">
                                <p class="text-label-sm font-semibold uppercase tracking-wide text-violet-700">Koreksi Sesi · Tanpa Attendance Fisik</p>
                                <p class="mt-1 text-title-md font-semibold">{{ $correction['label'] }}</p>
                                @if (filled($correction['reason'] ?? null))<p class="mt-2 text-body-sm">{{ $correction['reason'] }}</p>@endif
                                @if (filled($correction['updated_by'] ?? null) || filled($correction['updated_at'] ?? null))
                                    <p class="mt-2 text-label-sm text-violet-700">
                                        Terakhir diperbarui
                                        @if (filled($correction['updated_by'] ?? null))
                                            oleh {{ $correction['updated_by'] }}
                                        @endif
                                        @if (filled($correction['updated_at'] ?? null))
                                            · {{ $dateTimeLabel($correction['updated_at']) }}
                                        @endif
                                    </p>
                                @endif
                            </section>
                        @endforeach
                    @else
                        <div class="space-y-6">
                            @foreach ($detail['sessions'] as $session)
                                <article class="space-y-4" data-testid="detail-session-{{ $session['id'] }}">
                                    @if (count($detail['sessions']) > 1)
                                        <div class="flex items-center gap-2">
                                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-surface-container-high font-numeric-data text-label-sm font-bold text-on-surface">{{ $loop->iteration }}</span>
                                            <h3 class="text-title-md font-semibold text-on-surface">Sesi {{ $loop->iteration }}</h3>
                                        </div>
                                    @endif

                                    <section class="flex flex-col gap-3 rounded-xl border border-blue-100 bg-blue-50 p-3.5 sm:flex-row sm:items-center sm:justify-between sm:px-4" aria-label="Jadwal sesi">
                                        <div class="flex min-w-0 items-center gap-3">
                                            <span class="material-symbols-outlined flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-blue-100 text-[20px] text-blue-700" aria-hidden="true">calendar_month</span>
                                            <div class="min-w-0">
                                                <p class="truncate text-label-md font-semibold text-blue-950">{{ $session['shift']['name'] ?? 'Jadwal Reguler' }}</p>
                                                @if (str_contains($session['scheduled_end_at'], \Carbon\CarbonImmutable::parse($session['work_date'])->addDay()->toDateString()))
                                                    <p class="text-[11px] font-medium text-blue-700">Shift lintas hari</p>
                                                @endif
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                            <p class="font-numeric-data text-base font-bold text-blue-950">{{ $time($session['scheduled_start_at']) }} – {{ $time($session['scheduled_end_at']) }}</p>
                                            @if (count($detail['sessions']) > 1)
                                                <span data-testid="detail-primary-status-{{ $session['id'] }}" class="inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $statusClass($session['status']['code']) }}">{{ $statusLabel($session['status']['code'], $session['status']['label']) }}</span>
                                                @if ($session['is_late'] && $session['late_minutes'] > 0)<span data-testid="detail-late-status-{{ $session['id'] }}" class="inline-flex items-center whitespace-nowrap rounded-full border border-[#FDA4AF] bg-[#FECDD3] px-2 py-0.5 text-[11px] font-semibold text-[#9F1239]">Terlambat {{ $lateLong($session['late_minutes']) }}</span>@endif
                                            @endif
                                        </div>
                                    </section>

                                    @if (($session['administrative_decision'] ?? null) !== null)
                                        <section data-testid="detail-session-correction-{{ $session['id'] }}" class="rounded-xl border border-violet-200 bg-violet-50 p-4 text-violet-950" aria-label="Koreksi administratif sesi">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <div>
                                                    <p class="text-label-sm font-semibold uppercase tracking-wide text-violet-700">Dikoreksi Admin</p>
                                                    <p class="mt-1 text-title-md font-semibold">{{ $session['administrative_decision']['label'] }}</p>
                                                </div>
                                                <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-violet-100 px-2.5 py-1 text-label-sm font-semibold text-violet-800">Koreksi Sesi: {{ $session['administrative_decision']['label'] }}</span>
                                            </div>
                                            @if (filled($session['administrative_decision']['reason'] ?? null))
                                                <p class="mt-2 text-body-sm">{{ $session['administrative_decision']['reason'] }}</p>
                                            @endif
                                            @if (filled($session['administrative_decision']['updated_by'] ?? null) || filled($session['administrative_decision']['updated_at'] ?? null))
                                                <p class="mt-2 text-label-sm text-violet-700">
                                                    Terakhir diperbarui
                                                    @if (filled($session['administrative_decision']['updated_by'] ?? null))
                                                        oleh {{ $session['administrative_decision']['updated_by'] }}
                                                    @endif
                                                    @if (filled($session['administrative_decision']['updated_at'] ?? null))
                                                        · {{ $dateTimeLabel($session['administrative_decision']['updated_at']) }}
                                                    @endif
                                                </p>
                                            @endif
                                        </section>
                                    @endif

                                    <div class="grid gap-4 sm:grid-cols-2">
                                        @foreach ([['key' => 'check_in', 'title' => 'Check-in', 'subtitle' => 'Masuk', 'actual' => $session['check_in_at'], 'type' => 'check-in', 'icon' => 'login', 'iconTone' => 'bg-emerald-50 text-emerald-700'], ['key' => 'check_out', 'title' => 'Check-out', 'subtitle' => 'Pulang', 'actual' => $session['check_out_at'], 'type' => 'check-out', 'icon' => 'logout', 'iconTone' => 'bg-rose-50 text-rose-700']] as $side)
                                            @php($metadata = $session[$side['key']])
                                            <section class="min-w-0 rounded-2xl border border-outline-variant bg-surface-container-lowest p-3.5" data-testid="selfie-card-{{ $side['type'] }}-{{ $session['id'] }}">
                                                <div class="flex items-start justify-between gap-3">
                                                    <div class="flex min-w-0 items-center gap-2.5">
                                                        <span class="material-symbols-outlined flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[20px] {{ $side['iconTone'] }}" aria-hidden="true">{{ $side['icon'] }}</span>
                                                        <div class="min-w-0">
                                                            <h4 class="truncate text-label-md font-semibold text-on-surface">{{ $side['title'] }} <span class="font-normal text-on-surface-variant">({{ $side['subtitle'] }})</span></h4>
                                                            <p class="mt-0.5 font-numeric-data text-xl font-bold leading-tight text-on-surface">{{ $time($side['actual']) }}</p>
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="mt-3 aspect-[4/3] overflow-hidden rounded-xl bg-surface-container-low">
                                                    @if ($metadata['selfie_deleted'])
                                                        <div data-testid="selfie-deleted-{{ $side['type'] }}-{{ $session['id'] }}" class="flex h-full min-h-44 flex-col items-center justify-center gap-2 p-4 text-center text-body-sm text-on-surface-variant"><span class="material-symbols-outlined text-3xl text-outline" aria-hidden="true">image_not_supported</span>Foto telah dihapus</div>
                                                    @elseif ($metadata['selfie_available'])
                                                        <div
                                                            wire:key="monitoring-selfie-{{ $session['id'] }}-{{ $side['type'] }}"
                                                            x-data="{ imageFailed: false }"
                                                            data-testid="selfie-available-{{ $side['type'] }}-{{ $session['id'] }}"
                                                            class="h-full w-full"
                                                        >
                                                            <span class="sr-only">Selfie tersedia</span>
                                                            <img
                                                                x-show="!imageFailed"
                                                                x-on:error="imageFailed = true"
                                                                src="{{ route('daily-attendance-monitoring.selfie', ['attendance' => $session['id'], 'type' => $side['type']]) }}"
                                                                alt="Selfie {{ strtolower($side['title']) }} {{ $detail['employee']['name'] }}"
                                                                class="h-full w-full object-contain"
                                                                loading="lazy"
                                                                referrerpolicy="no-referrer"
                                                            >
                                                            <div x-show="imageFailed" x-cloak data-testid="selfie-fallback-{{ $side['type'] }}-{{ $session['id'] }}" class="flex h-full min-h-44 flex-col items-center justify-center gap-2 p-4 text-center text-body-sm text-on-surface-variant">
                                                                <span class="material-symbols-outlined text-3xl text-outline" aria-hidden="true">broken_image</span>Foto tidak tersedia
                                                            </div>
                                                        </div>
                                                    @else
                                                        <div data-testid="selfie-unavailable-{{ $side['type'] }}-{{ $session['id'] }}" class="flex h-full min-h-44 flex-col items-center justify-center gap-2 p-4 text-center text-body-sm text-on-surface-variant"><span class="material-symbols-outlined text-3xl text-outline" aria-hidden="true">add_a_photo</span>Foto tidak tersedia</div>
                                                    @endif
                                                </div>

                                                <div class="mt-3 flex items-start gap-2 text-body-sm text-on-surface-variant">
                                                    <span class="material-symbols-outlined mt-0.5 text-[18px] text-blue-700" aria-hidden="true">location_on</span>
                                                    <div class="min-w-0">
                                                        <p class="truncate font-medium text-on-surface">{{ $metadata['location_name'] ?? '—' }}</p>
                                                        <p class="mt-0.5 text-[12px]">Akurasi: {{ $metadata['gps_accuracy_meters'] === null ? '—' : $number($metadata['gps_accuracy_meters']).' m' }} <span class="mx-1 text-outline">|</span> Jarak: {{ $metadata['distance_meters'] === null ? '—' : $number($metadata['distance_meters']).' m' }}</p>
                                                    </div>
                                                </div>
                                            </section>
                                        @endforeach
                                    </div>

                                    <dl class="overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest" aria-label="Informasi sesi absensi">
                                        @foreach ([
                                            ['icon' => 'schedule', 'label' => 'Jadwal Masuk – Pulang', 'value' => $time($session['scheduled_start_at']).' – '.$time($session['scheduled_end_at']), 'late' => false],
                                            ['icon' => 'login', 'label' => 'Check-in Aktual', 'value' => $time($session['check_in_at']), 'late' => false],
                                            ['icon' => 'logout', 'label' => 'Check-out Aktual', 'value' => $time($session['check_out_at']), 'late' => false],
                                            ['icon' => 'timer', 'label' => 'Keterlambatan', 'value' => $session['is_late'] && $session['late_minutes'] > 0 ? $lateLong($session['late_minutes']) : 'Tidak terlambat', 'late' => $session['is_late'] && $session['late_minutes'] > 0],
                                            ['icon' => 'timer_off', 'label' => 'Toleransi Keterlambatan', 'value' => $session['late_tolerance_minutes'].' menit', 'late' => false],
                                            ['icon' => 'location_on', 'label' => 'Lokasi Masuk', 'value' => $session['check_in']['location_name'] ?? '—', 'late' => false],
                                            ['icon' => 'location_on', 'label' => 'Lokasi Pulang', 'value' => $session['check_out']['location_name'] ?? '—', 'late' => false],
                                        ] as $information)
                                            <div class="flex items-center justify-between gap-4 px-4 py-3 {{ $loop->last ? '' : 'border-b border-outline-variant' }}">
                                                <div class="flex min-w-0 items-center gap-2.5">
                                                    <span class="material-symbols-outlined shrink-0 text-[18px] text-on-surface-variant" aria-hidden="true">{{ $information['icon'] }}</span>
                                                    <dt class="text-body-sm text-on-surface-variant">{{ $information['label'] }}</dt>
                                                </div>
                                                <dd class="max-w-[55%] text-right text-body-sm font-semibold {{ $information['late'] ? 'text-red-700' : 'text-on-surface' }}">{{ $information['value'] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </div>

                <footer class="flex shrink-0 justify-end border-t border-outline-variant bg-surface-container-lowest px-4 py-3 sm:px-6">
                    <button type="button" wire:click="closeDetail" data-testid="attendance-detail-footer-close" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-outline px-5 py-2 text-label-md font-semibold text-on-surface transition-colors hover:bg-surface-container-low focus:outline-none focus-visible:ring-2 focus-visible:ring-primary">Tutup</button>
                </footer>
            </div>
        </div>
    @endif
</div>
