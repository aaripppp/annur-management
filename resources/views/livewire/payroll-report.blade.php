<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Laporan Payroll</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Laporan rincian penggajian pegawai berdasarkan snapshot payroll periode terpilih.</p>
        </div>
        <a
            href="{{ $this->exportUrl(app(\App\Services\PayrollReportService::class)) }}"
            wire:loading.attr="aria-disabled"
            data-testid="export-payroll-report"
            class="inline-flex min-h-11 w-fit items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90"
        >
            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">download</span>
            <span class="whitespace-nowrap">Export Excel</span>
        </a>
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter laporan payroll">
        <div class="mb-4 rounded-xl bg-surface-container-low px-4 py-3">
            <p class="font-label-lg text-on-surface">{{ $selectedPeriodLabel }}</p>
            <p class="mt-0.5 text-body-sm text-on-surface-variant">Nominal dan identitas mengikuti snapshot payroll. Draft ditampilkan sebagai data pengecekan, bukan laporan final.</p>
        </div>

        <div class="grid grid-cols-1 gap-3 md:grid-cols-12 md:items-end">
            <div class="md:col-span-4">
                <label for="payroll-report-search" class="mb-1.5 block font-label-md text-on-surface">Pencarian</label>
                <input
                    id="payroll-report-search"
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    data-testid="payroll-report-search"
                    class="min-h-11 w-full rounded-xl border border-outline-variant bg-surface px-3 py-2 text-body-md text-on-surface placeholder:text-on-surface-variant/70 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                    placeholder="Nama atau NIP pegawai..."
                >
            </div>

            <div class="md:col-span-2">
                <label for="payroll-report-month" class="mb-1.5 block font-label-md text-on-surface">Bulan</label>
                <select
                    id="payroll-report-month"
                    wire:model.live="month"
                    data-testid="payroll-report-month"
                    class="min-h-11 w-full rounded-xl border border-outline-variant bg-surface px-3 py-2 text-body-md text-on-surface focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                >
                    @foreach ($monthOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="md:col-span-2">
                <label for="payroll-report-year" class="mb-1.5 block font-label-md text-on-surface">Tahun</label>
                <select
                    id="payroll-report-year"
                    wire:model.live="year"
                    data-testid="payroll-report-year"
                    class="min-h-11 w-full rounded-xl border border-outline-variant bg-surface px-3 py-2 text-body-md text-on-surface focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                >
                    @foreach ($yearOptions as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>
            </div>

            <div class="md:col-span-2">
                <label for="payroll-report-unit" class="mb-1.5 block font-label-md text-on-surface">Unit</label>
                <select
                    id="payroll-report-unit"
                    wire:model.live="unitFilter"
                    data-testid="payroll-report-unit"
                    class="min-h-11 w-full rounded-xl border border-outline-variant bg-surface px-3 py-2 text-body-md text-on-surface focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                >
                    <option value="">Semua Unit</option>
                    @foreach ($units as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="md:col-span-2">
                <label for="payroll-report-status" class="mb-1.5 block font-label-md text-on-surface">Status</label>
                <select
                    id="payroll-report-status"
                    wire:model.live="statusFilter"
                    data-testid="payroll-report-status"
                    class="min-h-11 w-full rounded-xl border border-outline-variant bg-surface px-3 py-2 text-body-md text-on-surface focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                >
                    <option value="final">Final</option>
                    <option value="draft">Draft</option>
                    <option value="all">Semua</option>
                </select>
            </div>
        </div>

        @if ($showStatus)
            <p class="mt-3 text-body-sm text-amber-800" data-testid="payroll-report-status-note">
                Menampilkan Draft dan Final. Nominal Draft masih dapat berubah sebelum finalisasi.
            </p>
        @endif
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest" aria-label="Tabel laporan payroll">
        <div class="overflow-x-auto">
            <table class="min-w-max w-full border-separate border-spacing-0 text-body-sm" data-testid="payroll-report-table">
                <thead>
                    <tr class="text-label-sm uppercase tracking-wider">
                        @php
                            $identityCount = 6 + ($showStatus ? 1 : 0);
                            $earningSpan = count($components['earnings']) + 1;
                            $deductionSpan = count($components['deductions']) + 1;
                            $thBase = 'sticky top-0 z-20 whitespace-nowrap border-b border-r border-outline-variant px-4 py-3 text-center align-middle';
                            $thSubBase = 'sticky top-[45px] z-10 whitespace-nowrap border-b border-r border-outline-variant px-4 py-3 align-middle';
                            $thSubStickyNo = 'md:sticky md:left-0 md:top-[45px] z-40 whitespace-nowrap border-b border-r border-outline-variant bg-surface-container-low px-4 py-3 text-center align-middle w-[3.5rem] min-w-[3.5rem] text-on-surface-variant';
                            $thSubStickyName = 'md:sticky md:left-[3.5rem] md:top-[45px] z-40 whitespace-nowrap border-b border-r border-outline-variant bg-surface-container-low px-4 py-3 text-left align-middle md:min-w-[220px] text-on-surface-variant';
                        @endphp
                        <th colspan="{{ $identityCount }}" class="{{ $thBase }} bg-surface-container-low text-on-surface-variant">Identitas Pegawai</th>
                        <th colspan="{{ $earningSpan }}" class="{{ $thBase }} bg-emerald-100 text-emerald-900">Pendapatan</th>
                        <th colspan="{{ $deductionSpan }}" class="{{ $thBase }} bg-rose-100 text-rose-900">Potongan</th>
                        <th rowspan="2" class="sticky top-0 z-20 whitespace-nowrap border-b border-outline-variant bg-blue-100 px-4 py-3 text-center align-middle font-semibold text-blue-900">Gaji Bersih</th>
                    </tr>
                    <tr class="text-label-sm uppercase tracking-wider">
                        <th class="{{ $thSubStickyNo }} text-on-surface-variant">NO</th>
                        <th class="{{ $thSubStickyName }} text-on-surface-variant">Nama Pegawai</th>
                        <th class="{{ $thSubBase }} bg-surface-container-low text-left text-on-surface-variant">Jabatan</th>
                        <th class="{{ $thSubBase }} bg-surface-container-low text-left text-on-surface-variant">TMT</th>
                        <th class="{{ $thSubBase }} bg-surface-container-low text-left text-on-surface-variant">Masa Kerja</th>
                        <th class="{{ $thSubBase }} bg-surface-container-low text-left text-on-surface-variant">Unit</th>
                        @if ($showStatus)
                            <th class="{{ $thSubBase }} bg-surface-container-low text-left text-on-surface-variant">Status</th>
                        @endif

                        @foreach ($components['earnings'] as $component)
                            <th class="{{ $thSubBase }} bg-emerald-50 text-right text-emerald-900">{{ $component['component_name'] }}</th>
                        @endforeach
                        <th class="{{ $thSubBase }} bg-emerald-100 text-right font-semibold text-emerald-900">Jumlah Pendapatan</th>

                        @foreach ($components['deductions'] as $component)
                            <th class="{{ $thSubBase }} bg-rose-50 text-right text-rose-900">{{ $component['component_name'] }}</th>
                        @endforeach
                        <th class="{{ $thSubBase }} bg-rose-100 text-right font-semibold text-rose-900">Jumlah Potongan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($rows as $row)
                        @php
                            $tdBase = 'whitespace-nowrap border-r border-outline-variant px-4 py-3 align-middle';
                            $tdStickyNo = 'md:sticky md:left-0 z-20 whitespace-nowrap border-r border-outline-variant bg-surface-container-lowest px-4 py-3 text-center align-middle text-on-surface-variant w-[3.5rem] min-w-[3.5rem]';
                            $tdStickyName = 'md:sticky md:left-[3.5rem] z-20 whitespace-nowrap border-r border-outline-variant bg-surface-container-lowest px-4 py-3 text-left align-middle text-on-surface md:min-w-[220px]';
                        @endphp
                        <tr class="group bg-surface-container-lowest hover:bg-surface-container-low/40">
                            <td class="{{ $tdStickyNo }} group-hover:bg-surface-container-low">{{ $row['number'] }}</td>
                            <td class="{{ $tdStickyName }} group-hover:bg-surface-container-low">{{ $row['employee_name'] }}</td>
                            <td class="{{ $tdBase }} text-left text-on-surface-variant">{{ $row['position'] }}</td>
                            <td class="{{ $tdBase }} text-left text-on-surface-variant">{{ $row['joined_at_label'] }}</td>
                            <td class="{{ $tdBase }} text-left text-on-surface-variant">{{ $row['tenure'] }}</td>
                            <td class="{{ $tdBase }} text-left text-on-surface-variant">{{ $row['unit_name'] }}</td>
                            @if ($showStatus)
                                <td class="{{ $tdBase }} text-left">
                                    @if ($row['status'] === 'draft')
                                        <span class="inline-flex whitespace-nowrap rounded-full bg-amber-100 px-2.5 py-1 text-label-sm font-label-sm text-amber-800">Draft</span>
                                    @elseif (str_contains($row['status_label'], 'Dibayar'))
                                        <span class="inline-flex whitespace-nowrap rounded-full bg-emerald-100 px-2.5 py-1 text-label-sm font-label-sm text-emerald-800">{{ $row['status_label'] }}</span>
                                    @else
                                        <span class="inline-flex whitespace-nowrap rounded-full bg-sky-100 px-2.5 py-1 text-label-sm font-label-sm text-sky-800">{{ $row['status_label'] }}</span>
                                    @endif
                                </td>
                            @endif

                            @foreach ($components['earnings'] as $component)
                                <td class="{{ $tdBase }} text-right tabular-nums text-on-surface">{{ number_format((float) $row['components'][$component['key']], 0, ',', '.') }}</td>
                            @endforeach
                            <td class="{{ $tdBase }} text-right font-semibold tabular-nums text-on-surface">{{ number_format((float) $row['total_earnings'], 0, ',', '.') }}</td>

                            @foreach ($components['deductions'] as $component)
                                <td class="{{ $tdBase }} text-right tabular-nums text-on-surface">{{ number_format((float) $row['components'][$component['key']], 0, ',', '.') }}</td>
                            @endforeach
                            <td class="{{ $tdBase }} text-right font-semibold tabular-nums text-on-surface">{{ number_format((float) $row['total_deductions'], 0, ',', '.') }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right align-middle font-semibold tabular-nums text-on-surface">{{ number_format((float) $row['net_amount'], 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $identityCount + $earningSpan + $deductionSpan + 1 }}" class="px-4 py-10 text-center text-body-md text-on-surface-variant">
                                Tidak ada data payroll untuk filter yang dipilih.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($rows !== [])
                    <tfoot>
                        <tr class="bg-amber-50 text-on-surface">
                            <td colspan="{{ $identityCount }}" class="whitespace-nowrap border-t border-r border-outline-variant bg-amber-50 px-4 py-3 text-left align-middle font-semibold uppercase tracking-wider text-on-surface">TOTAL</td>

                            @foreach ($components['earnings'] as $component)
                                <td class="whitespace-nowrap border-t border-r border-outline-variant px-4 py-3 text-right align-middle font-semibold tabular-nums">{{ number_format((float) ($totals['components'][$component['key']] ?? '0.00'), 0, ',', '.') }}</td>
                            @endforeach
                            <td class="whitespace-nowrap border-t border-r border-outline-variant px-4 py-3 text-right align-middle font-semibold tabular-nums">{{ number_format((float) $totals['total_earnings'], 0, ',', '.') }}</td>

                            @foreach ($components['deductions'] as $component)
                                <td class="whitespace-nowrap border-t border-r border-outline-variant px-4 py-3 text-right align-middle font-semibold tabular-nums">{{ number_format((float) ($totals['components'][$component['key']] ?? '0.00'), 0, ',', '.') }}</td>
                            @endforeach
                            <td class="whitespace-nowrap border-t border-r border-outline-variant px-4 py-3 text-right align-middle font-semibold tabular-nums">{{ number_format((float) $totals['total_deductions'], 0, ',', '.') }}</td>
                            <td class="whitespace-nowrap border-t border-outline-variant px-4 py-3 text-right align-middle font-semibold tabular-nums">{{ number_format((float) $totals['net_amount'], 0, ',', '.') }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($payrolls->hasPages())
            <div class="border-t border-outline-variant px-4 py-3">
                {{ $payrolls->links() }}
            </div>
        @endif
    </section>
</div>
