<div class="space-y-6">
    <div>
        <h1 class="text-display-sm font-display-sm text-on-surface">Dashboard Payroll</h1>
        <p class="mt-1 text-body-md text-on-surface-variant">Ringkasan pengeluaran gaji dan riwayat payroll bulanan.</p>
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter dashboard payroll">
        <div class="mb-4 rounded-xl bg-surface-container-low px-4 py-3">
            <p class="font-label-lg text-on-surface">{{ $monthLabel }}</p>
            <p class="mt-0.5 text-body-sm text-on-surface-variant">Periode payroll: {{ $periodLabel }}</p>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <label class="text-label-sm text-on-surface-variant">BULAN
                <select wire:model.live="month" data-testid="payroll-dashboard-month" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($months as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">TAHUN
                <select wire:model.live="year" data-testid="payroll-dashboard-year" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($years as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">UNIT
                <select wire:model.live="unitFilter" data-testid="payroll-dashboard-unit" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Unit</option>
                    @foreach ($schoolUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                    @endforeach
                </select>
            </label>
        </div>
    </section>

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Ringkasan payroll">
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Pegawai</p>
                    <p class="mt-2 font-numeric-data text-headline-md text-on-surface" data-testid="payroll-dashboard-employee-count">{{ number_format($statistics['employee_count'], 0, ',', '.') }}</p>
                </div>
                <span class="material-symbols-outlined rounded-lg bg-primary-fixed p-2 text-on-primary-fixed" aria-hidden="true">groups</span>
            </div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Gaji Bersih</p>
                    <p class="mt-2 whitespace-nowrap font-numeric-data text-headline-sm text-on-surface" data-testid="payroll-dashboard-total-net">{{ $this->formatMoney($statistics['total_net']) }}</p>
                </div>
                <span class="material-symbols-outlined rounded-lg bg-secondary-container p-2 text-on-secondary-container" aria-hidden="true">payments</span>
            </div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Sudah Dibayarkan</p>
                    <p class="mt-2 whitespace-nowrap font-numeric-data text-headline-sm text-on-surface" data-testid="payroll-dashboard-paid-net">{{ $this->formatMoney($statistics['paid_net']) }}</p>
                </div>
                <span class="material-symbols-outlined rounded-lg bg-emerald-100 p-2 text-emerald-800" aria-hidden="true">check_circle</span>
            </div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Belum Dibayarkan</p>
                    <p class="mt-2 whitespace-nowrap font-numeric-data text-headline-sm text-on-surface" data-testid="payroll-dashboard-unpaid-net">{{ $this->formatMoney($statistics['unpaid_net']) }}</p>
                </div>
                <span class="material-symbols-outlined rounded-lg bg-error-container p-2 text-on-error-container" aria-hidden="true">pending_actions</span>
            </div>
        </article>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest" aria-labelledby="payroll-history-title">
        <div class="border-b border-outline-variant px-4 py-4 sm:px-5">
            <h2 id="payroll-history-title" class="text-title-lg font-bold text-on-surface">Riwayat Payroll Bulanan</h2>
            <p class="mt-1 text-body-sm text-on-surface-variant">Ringkasan payroll tahun {{ $year }} berdasarkan unit terpilih.</p>
        </div>

        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-max text-left" data-testid="payroll-dashboard-history">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 whitespace-nowrap px-4 py-3 text-center">NO</th>
                        <th class="whitespace-nowrap px-5 py-3">PERIODE</th>
                        <th class="whitespace-nowrap px-5 py-3 text-center">PEGAWAI</th>
                        <th class="whitespace-nowrap px-5 py-3 text-right">TOTAL GAJI</th>
                        <th class="whitespace-nowrap px-5 py-3 text-right">DIBAYARKAN</th>
                        <th class="whitespace-nowrap px-5 py-3 text-right">SISA</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($history as $row)
                        <tr wire:key="payroll-dashboard-history-{{ $year }}-{{ $row['month'] }}" class="hover:bg-surface-container-low/50">
                            <td class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $loop->iteration }}</td>
                            <td class="whitespace-nowrap px-5 py-4 font-label-lg text-on-surface">{{ $row['period_label'] }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-center font-numeric-data text-on-surface">{{ number_format($row['employee_count'], 0, ',', '.') }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data text-on-surface">{{ $this->formatMoney($row['total_net']) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data text-on-surface">{{ $this->formatMoney($row['paid_net']) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data text-on-surface">{{ $this->formatMoney($row['unpaid_net']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-12 text-center text-on-surface-variant">
                                <p class="font-label-lg text-on-surface">Belum ada riwayat payroll pada tahun dan unit terpilih.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($history->isNotEmpty())
                    <tfoot class="border-t border-outline-variant bg-surface-container-low">
                        <tr class="font-semibold text-on-surface">
                            <td colspan="3" class="whitespace-nowrap px-5 py-4 text-left uppercase tracking-wide">TOTAL TAHUNAN</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data">{{ $this->formatMoney($yearlyTotals['total_net']) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data">{{ $this->formatMoney($yearlyTotals['paid_net']) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data">{{ $this->formatMoney($yearlyTotals['unpaid_net']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </section>
</div>
