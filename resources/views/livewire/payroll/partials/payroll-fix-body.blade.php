<section class="rounded-2xl border border-outline-variant bg-surface-container-low p-4 sm:px-5" aria-label="Informasi pegawai dan periode penggajian">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div class="flex min-w-0 flex-1 items-center gap-4">
            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-primary-fixed text-on-primary-fixed">
                <span class="material-symbols-outlined text-[26px]" aria-hidden="true">person</span>
            </div>
            <div class="min-w-0">
                <p class="truncate text-title-lg font-bold text-on-surface" data-testid="payroll-fix-employee-name">{{ $payroll->employee_name }}</p>
                <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-body-sm text-on-surface-variant">
                    <span class="font-numeric-data">{{ $payroll->employee_number }}</span>
                    <span aria-hidden="true">•</span>
                    <span>{{ $payroll->primary_unit_name }}</span>
                    <span aria-hidden="true">•</span>
                    <span>{{ $payroll->position ?: 'Tanpa Jabatan' }}</span>
                </div>
            </div>
        </div>
        <div class="hidden h-14 w-px shrink-0 bg-outline-variant lg:block" aria-hidden="true"></div>
        <div class="flex shrink-0 items-center gap-3 border-t border-outline-variant pt-4 lg:min-w-[25rem] lg:border-t-0 lg:pl-2 lg:pt-0">
            <span class="material-symbols-outlined text-[24px] text-primary" aria-hidden="true">calendar_month</span>
            <div>
                <p class="text-label-sm text-on-surface-variant">Periode Penggajian</p>
                <p class="mt-0.5 font-numeric-data text-body-md font-semibold text-on-surface" data-testid="payroll-fix-period">{{ $periodLabel }}</p>
            </div>
        </div>
    </div>
</section>

<section class="rounded-2xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-labelledby="payroll-fix-attendance-summary-title" data-testid="payroll-fix-attendance-summary">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 id="payroll-fix-attendance-summary-title" class="text-title-md font-bold text-on-surface">Ringkasan Absensi</h2>
            <p class="mt-0.5 text-body-sm text-on-surface-variant">Periode {{ $periodLabel }}</p>
        </div>
        <span class="inline-flex w-fit shrink-0 rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant" data-testid="payroll-fix-attendance-unit">Satuan: {{ $attendanceUnit }}</span>
    </div>

    <div class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach ([
            ['key' => 'hadir', 'label' => 'Hadir', 'tone' => 'border-emerald-200 bg-emerald-50 text-emerald-900'],
            ['key' => 'izin', 'label' => 'Izin', 'tone' => 'border-amber-200 bg-amber-50 text-amber-950'],
            ['key' => 'sakit', 'label' => 'Sakit', 'tone' => 'border-blue-200 bg-blue-50 text-blue-900'],
            ['key' => 'alfa', 'label' => 'Alfa', 'tone' => 'border-red-200 bg-red-50 text-red-900'],
        ] as $attendanceStat)
            <article class="rounded-xl border p-3.5 {{ $attendanceStat['tone'] }}" data-testid="payroll-fix-attendance-{{ $attendanceStat['key'] }}">
                <p class="text-label-md font-semibold">{{ $attendanceStat['label'] }}</p>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="font-numeric-data text-headline-sm font-bold">{{ $attendanceSummary[$attendanceStat['key']] }}</span>
                    <span class="text-body-sm opacity-75">{{ $attendanceUnit }}</span>
                </div>
            </article>
        @endforeach
    </div>

    @if (! $attendanceSummaryAvailable)
        <p class="mt-3 text-body-sm text-on-surface-variant" data-testid="payroll-fix-attendance-fallback">Rekap absensi pegawai pada periode ini belum tersedia. Ringkasan ditampilkan dengan nilai 0.</p>
    @endif
</section>

@if ($isEditable)
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center" data-testid="payroll-sync-actions">
        <button type="button" wire:click="openAttendanceSyncConfirmation" wire:loading.attr="disabled" wire:target="synchronizeAttendance" class="inline-flex min-h-10 items-center justify-center gap-2 whitespace-nowrap rounded-xl border border-primary px-4 py-2 font-label-md text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
            <span wire:loading.remove wire:target="synchronizeAttendance" class="material-symbols-outlined text-[19px]" aria-hidden="true">sync</span>
            <span wire:loading wire:target="synchronizeAttendance" class="material-symbols-outlined animate-spin text-[19px]" aria-hidden="true">progress_activity</span>
            <span>Sinkronisasi Absensi</span>
        </button>
        <button type="button" wire:click="openPayrollSyncConfirmation" wire:loading.attr="disabled" wire:target="synchronizePayrollConfiguration" class="inline-flex min-h-10 items-center justify-center gap-2 whitespace-nowrap rounded-xl border border-primary px-4 py-2 font-label-md text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
            <span wire:loading.remove wire:target="synchronizePayrollConfiguration" class="material-symbols-outlined text-[19px]" aria-hidden="true">layers</span>
            <span wire:loading wire:target="synchronizePayrollConfiguration" class="material-symbols-outlined animate-spin text-[19px]" aria-hidden="true">progress_activity</span>
            <span>Sinkronisasi Payroll</span>
        </button>
    </div>
@endif

@error('payroll')
    <div class="rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
@enderror
@error('payroll_items')
    <div class="rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
@enderror

@if (! $isEditable)
    <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant" role="status">
        Payroll dengan status Final atau Sudah Dibayar hanya dapat dilihat. Perubahan tidak dapat disimpan.
    </div>
@endif

@foreach ($itemSections as $section)
    <section class="overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest" aria-label="Komponen {{ $section['label'] }}">
        <div class="border-b border-outline-variant px-4 py-3 sm:px-5">
            <h2 class="text-title-md font-bold text-on-surface">{{ $section['label'] }}</h2>
        </div>
        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-[860px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-14 px-3 py-2.5 text-center">No</th>
                        <th class="px-4 py-2.5">Komponen</th>
                        <th class="w-36 px-3 py-2.5 text-right">Quantity</th>
                        <th class="w-48 px-3 py-2.5 text-right">Tarif</th>
                        <th class="w-52 px-3 py-2.5 text-right">Nominal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($section['items'] as $index => $item)
                        <tr wire:key="payroll-fix-{{ $section['testId'] }}-{{ $item->id }}" class="hover:bg-surface-container-low/50">
                            <td class="px-3 py-2.5 text-center font-numeric-data text-on-surface-variant">{{ $index + 1 }}</td>
                            <td class="px-4 py-2.5 font-label-lg text-on-surface">{{ $item->component_name }}</td>
                            <td class="px-3 py-2.5 text-right">
                                @if ($item->calculation_method->usesQuantity())
                                    @if ($isEditable)
                                        <input type="text" inputmode="decimal" wire:model.live.debounce.500ms="quantityInputs.{{ $item->id }}" data-testid="payroll-fix-quantity-{{ $item->id }}" aria-label="Quantity {{ $item->component_name }}" class="mx-auto w-24 rounded-lg border-outline-variant py-2 text-right font-numeric-data focus:border-primary focus:ring-primary">
                                    @else
                                        <span class="font-numeric-data text-on-surface">{{ str_contains((string) ($item->quantity ?? '0'), '.') ? rtrim(rtrim((string) $item->quantity, '0'), '.') : (string) ($item->quantity ?? '0') }}</span>
                                    @endif
                                @else
                                    <span class="text-on-surface-variant" aria-hidden="true">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5">
                                @if ($item->calculation_method->usesQuantity())
                                    @if ($isEditable)
                                        <div x-on:change="$wire.recalculateAmount({{ $item->id }})" data-testid="payroll-fix-rate-{{ $item->id }}">
                                            <x-money-input model="rateInputs.{{ $item->id }}" :value="$rateInputs[$item->id] ?? ''" :max-decimals="2" />
                                        </div>
                                    @else
                                        <p class="text-right font-numeric-data text-on-surface">{{ $this->formatMoney($item->rate) }}</p>
                                    @endif
                                @else
                                    <p class="text-right text-on-surface-variant" aria-hidden="true">—</p>
                                @endif
                            </td>
                            <td class="px-3 py-2.5">
                                @if ($isEditable)
                                    <div x-on:change="$wire.refreshTotals()" data-testid="payroll-fix-amount-{{ $item->id }}">
                                        <x-money-input model="amountInputs.{{ $item->id }}" :value="$amountInputs[$item->id] ?? ''" :max-decimals="2" />
                                    </div>
                                @else
                                    <p class="text-right font-numeric-data font-semibold text-on-surface">{{ $this->formatMoney($item->amount) }}</p>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-10 text-center text-body-sm text-on-surface-variant">Belum ada komponen {{ strtolower($section['label']) }} pada transaksi ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endforeach
