<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Input Data Payroll</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Input quantity dan nominal manual komponen payroll yang diizinkan untuk periode terpilih.</p>
        </div>
        @if ($canSynchronizeAttendance || $canSynchronizePayroll || ($columns->isNotEmpty() && $payrolls->getCollection()->contains(fn ($payroll) => $payroll->status === \App\Enums\PayrollStatus::Draft && $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Unpaid)))
            <div class="flex flex-wrap items-center gap-3">
                @if ($canSynchronizeAttendance)
                    <button type="button" wire:click="openAttendanceSyncConfirmation" wire:loading.attr="disabled" wire:target="openAttendanceSyncConfirmation,synchronizeAttendance" data-testid="sync-payroll-attendance" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">refresh</span>
                        <span>Sinkronisasi Absensi</span>
                    </button>
                @endif
                @if ($canSynchronizePayroll)
                    <button type="button" wire:click="openPayrollSyncConfirmation" wire:loading.attr="disabled" wire:target="openPayrollSyncConfirmation,synchronizePayrollConfiguration" data-testid="sync-payroll-configuration" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">layers</span>
                        <span>Sinkronisasi Payroll</span>
                    </button>
                    <button type="button" wire:click="openUnitSyncConfirmation" wire:loading.attr="disabled" wire:target="openUnitSyncConfirmation,synchronizeUnits" data-testid="sync-payroll-unit" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">apartment</span>
                        <span>Sinkronisasi Unit</span>
                    </button>
                @endif
                @if ($payrolls->getCollection()->contains(fn ($payroll) => $payroll->status === \App\Enums\PayrollStatus::Draft && $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Unpaid))
                    <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-testid="save-payroll-quantities" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="save" class="material-symbols-outlined text-[20px]" aria-hidden="true">save</span>
                        <span wire:loading wire:target="save" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                        <span wire:loading.remove wire:target="save">Simpan</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </button>
                @endif
            </div>
        @endif
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter input data payroll">
        <div class="mb-4 rounded-xl bg-surface-container-low px-4 py-3">
            <p class="font-label-lg text-on-surface">{{ $monthLabel }}</p>
            <p class="mt-0.5 text-body-sm text-on-surface-variant" data-testid="payroll-quantity-period">{{ $periodLabel }}</p>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 {{ $isTuUnit ? 'xl:grid-cols-3' : 'xl:grid-cols-4' }}">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN
                <input type="search" wire:model.live.debounce.300ms="search" data-testid="payroll-quantity-search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
            </label>
            <label class="text-label-sm text-on-surface-variant">BULAN
                <select wire:model.live="month" data-testid="payroll-quantity-month" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($months as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">TAHUN
                <select wire:model.live="year" data-testid="payroll-quantity-year" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($years as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>
            </label>
            @if (! $isTuUnit)
                <label class="text-label-sm text-on-surface-variant">UNIT
                    <select wire:model.live="unitFilter" data-testid="payroll-quantity-unit" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                        <option value="">Semua Unit</option>
                        @foreach ($schoolUnits as $unit)
                            <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>
    </section>

    @error('quantities')
        <div class="rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
    @enderror
    @error('unit')
        <div class="rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
    @enderror

    @if (! $hasPayrollForPeriod)
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-12 text-center text-on-surface-variant">
            <span class="material-symbols-outlined text-4xl" aria-hidden="true">receipt_long</span>
            <p class="mt-3 font-label-lg text-on-surface">Penggajian pada periode ini belum tersedia.</p>
            <p class="mt-1 text-body-sm">Silakan hubungi Admin Payroll.</p>
        </section>
    @elseif ($payrolls->isEmpty())
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-12 text-center text-on-surface-variant">
            <p class="font-label-lg text-on-surface">Tidak ada penggajian yang sesuai pencarian atau filter.</p>
        </section>
    @elseif ($columns->isEmpty())
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-12 text-center text-on-surface-variant">
            <span class="material-symbols-outlined text-4xl" aria-hidden="true">edit_off</span>
            <p class="mt-3 font-label-lg text-on-surface">Tidak ada komponen payroll yang perlu diinput.</p>
        </section>
    @else
        @php
            $rateColumnComponentIds = $itemsByPayroll
                ->flatMap(fn ($items) => $items->values())
                ->filter(fn ($item) => in_array((string) $item->component_code, ['INSENTIF_PRAMUKA', 'INSENTIF_EKSKUL', 'INSENTIF_BIMBEL_PROYEK'], true))
                ->pluck('payroll_component_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();
        @endphp
        <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
            <div class="max-w-full overflow-x-auto">
                <table class="w-full min-w-max text-left">
                    <thead class="border-b border-outline-variant bg-surface-container-low">
                        <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                            <th class="w-16 px-4 py-3 text-center">No</th>
                            <th class="sticky left-0 z-10 min-w-64 bg-surface-container-low px-5 py-3">Nama Pegawai / NIP</th>
                            <th class="min-w-40 px-5 py-3">Unit</th>
                            @foreach ($columns as $column)
                                @php
                                    $isManualAmountColumn = $column->calculation_method === \App\Enums\PayrollCalculationMethod::ManualMonthlyAmount;
                                    $showsRateColumn = in_array((int) $column->payroll_component_id, $rateColumnComponentIds, true);
                                @endphp
                                <th wire:key="quantity-heading-{{ $column->payroll_component_id }}" class="px-5 py-3 text-center {{ $isManualAmountColumn ? 'min-w-56' : ($showsRateColumn ? 'min-w-64' : 'min-w-48') }}">{{ $column->component_name }}</th>
                            @endforeach
                            <th class="min-w-36 px-5 py-3 text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant">
                        @foreach ($payrolls as $payroll)
                            @php
                                $rowItems = $itemsByPayroll->get($payroll->id, collect());
                                $isEditable = $payroll->status === \App\Enums\PayrollStatus::Draft
                                    && $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Unpaid;
                            @endphp
                            <tr wire:key="payroll-quantity-row-{{ $payroll->id }}" class="hover:bg-surface-container-low/50">
                                <td class="px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $payrolls->firstItem() + $loop->index }}</td>
                                <td class="sticky left-0 z-[5] bg-surface-container-lowest px-5 py-4">
                                    <p class="font-label-lg text-on-surface">{{ $payroll->employee_name }}</p>
                                    <p class="font-numeric-data text-body-sm text-on-surface-variant">{{ $payroll->employee_number }}</p>
                                </td>
                                <td class="px-5 py-4 text-body-md text-on-surface">{{ $payroll->primary_unit_name }}</td>
                                @foreach ($columns as $column)
                                    @php
                                        $item = $rowItems->get($column->payroll_component_id);
                                        $isManualAmount = $item?->calculation_method === \App\Enums\PayrollCalculationMethod::ManualMonthlyAmount;
                                        $showRate = $item !== null && in_array((int) $column->payroll_component_id, $rateColumnComponentIds, true);
                                        $rateLabel = $showRate ? 'Rp'.number_format((float) $item->rate, 0, ',', '.') : null;
                                    @endphp
                                    <td wire:key="payroll-quantity-cell-{{ $payroll->id }}-{{ $column->payroll_component_id }}" class="px-5 py-3 text-center">
                                        @if ($item === null)
                                            <span class="text-on-surface-variant">—</span>
                                        @elseif ($isEditable)
                                            @if ($isManualAmount)
                                                <div class="mx-auto w-44 [&_input]:h-11" data-testid="payroll-manual-amount-item-{{ $item->id }}">
                                                    <x-money-input model="amountInputs.{{ $item->id }}" :value="$amountInputs[$item->id] ?? ''" :max-decimals="2" />
                                                </div>
                                            @elseif (! $showRate)
                                                <div class="mx-auto w-28" data-testid="payroll-quantity-single-layout-{{ $item->id }}">
                                                    <input type="text" inputmode="decimal" wire:model="quantityInputs.{{ $item->id }}" data-testid="payroll-quantity-item-{{ $item->id }}" class="h-11 w-28 rounded-lg border-outline-variant text-right font-numeric-data tabular-nums focus:border-primary focus:ring-primary" aria-label="{{ $column->component_name }} untuk {{ $payroll->employee_name }}">
                                                </div>
                                            @else
                                                <div class="mx-auto grid w-[15rem] grid-cols-[7rem_7rem] items-center gap-2 whitespace-nowrap" data-testid="payroll-quantity-layout-{{ $item->id }}">
                                                    <input type="text" inputmode="decimal" wire:model="quantityInputs.{{ $item->id }}" data-testid="payroll-quantity-item-{{ $item->id }}" class="h-11 w-28 shrink-0 rounded-lg border-outline-variant text-right font-numeric-data tabular-nums focus:border-primary focus:ring-primary" aria-label="{{ $column->component_name }} untuk {{ $payroll->employee_name }}">
                                                    <span class="block w-28 shrink-0 whitespace-nowrap text-left font-numeric-data text-label-sm tabular-nums text-on-surface-variant" data-testid="payroll-quantity-rate-slot-{{ $item->id }}">
                                                        @if ($showRate)
                                                            <span data-testid="payroll-quantity-rate-{{ $item->id }}">{{ $rateLabel }}</span>
                                                        @endif
                                                    </span>
                                                </div>
                                            @endif
                                        @else
                                            @if ($isManualAmount)
                                                <span class="whitespace-nowrap font-numeric-data tabular-nums text-on-surface">Rp{{ number_format((float) $item->amount, 0, ',', '.') }}</span>
                                            @elseif (! $showRate)
                                                <span class="mx-auto block w-28 text-center font-numeric-data tabular-nums text-on-surface" data-testid="payroll-quantity-single-layout-{{ $item->id }}">{{ str_contains((string) ($item->quantity ?? '0'), '.') ? rtrim(rtrim((string) $item->quantity, '0'), '.') : (string) ($item->quantity ?? '0') }}</span>
                                            @else
                                                <div class="mx-auto grid w-[15rem] grid-cols-[7rem_7rem] items-center gap-2 whitespace-nowrap">
                                                    <span class="block w-28 text-right font-numeric-data tabular-nums text-on-surface">{{ str_contains((string) ($item->quantity ?? '0'), '.') ? rtrim(rtrim((string) $item->quantity, '0'), '.') : (string) ($item->quantity ?? '0') }}</span>
                                                    <span class="block w-28 whitespace-nowrap text-left font-numeric-data text-label-sm tabular-nums text-on-surface-variant">
                                                        @if ($showRate)
                                                            <span data-testid="payroll-quantity-rate-{{ $item->id }}">{{ $rateLabel }}</span>
                                                        @endif
                                                    </span>
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-5 py-4 text-center">
                                    @if ($isEditable)
                                        <span class="inline-flex rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant">Draft · Belum Dibayar</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-primary-fixed px-3 py-1 text-label-sm text-on-primary-fixed">Read-only</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-outline-variant p-4">{{ $payrolls->links(data: ['scrollTo' => false]) }}</div>
        </section>
    @endif

    @include('livewire.payroll.partials.payroll-bulk-sync-confirmation')
</div>
