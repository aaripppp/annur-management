<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Penggajian Bulanan</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Generate dan pantau transaksi penggajian pegawai berdasarkan periode absensi.</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" wire:click="openPayrollSyncConfirmation" wire:loading.attr="disabled" wire:target="openPayrollSyncConfirmation,synchronizePayrollConfiguration" data-testid="monthly-sync-payroll" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">layers</span>
                <span>Sinkronisasi Payroll</span>
            </button>
            <button type="button" wire:click="openUnitSyncConfirmation" wire:loading.attr="disabled" wire:target="openUnitSyncConfirmation,synchronizeUnits" data-testid="monthly-sync-unit" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">apartment</span>
                <span>Sinkronisasi Unit</span>
            </button>
            <button type="button" wire:click="openGenerateConfirmation" wire:loading.attr="disabled" data-testid="open-generate-payroll" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add_card</span>
                Generate Gaji
            </button>
        </div>
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter penggajian bulanan">
        <div class="mb-4 rounded-xl bg-surface-container-low px-4 py-3">
            <p class="font-label-lg text-on-surface">{{ $payrollMonthLabel }}</p>
            <p class="mt-0.5 text-body-sm text-on-surface-variant" data-testid="payroll-period-label">{{ $periodLabel }}</p>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-7">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN
                <input type="search" wire:model.live.debounce.300ms="search" data-testid="payroll-search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
            </label>
            <label class="text-label-sm text-on-surface-variant">BULAN
                <select wire:model.live="month" data-testid="payroll-month-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($months as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">TAHUN
                <select wire:model.live="year" data-testid="payroll-year-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($years as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">UNIT
                <select wire:model.live="unitFilter" data-testid="payroll-unit-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Unit</option>
                    @foreach ($schoolUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">STATUS PENGGAJIAN
                <select wire:model.live="payrollStatusFilter" data-testid="payroll-status-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Status</option>
                    <option value="draft">Draft</option>
                    <option value="final">Final</option>
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">STATUS PEMBAYARAN
                <select wire:model.live="paymentStatusFilter" data-testid="payroll-payment-status-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Status</option>
                    <option value="unpaid">Belum Dibayar</option>
                    <option value="paid">Sudah Dibayar</option>
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">STATUS SLIP
                <select wire:model.live="publicationStatusFilter" data-testid="payroll-publication-status-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua</option>
                    <option value="unpublished">Belum Terbit</option>
                    <option value="published">Terbit</option>
                </select>
            </label>
        </div>
    </section>

    @if ($generateResult !== [])
        <section class="rounded-xl border border-primary/30 bg-primary-fixed p-4 text-on-primary-fixed sm:p-5" data-testid="payroll-generate-result">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="font-title-md text-on-primary-fixed">Generate Gaji selesai.</h2>
                    <p class="mt-1 text-body-sm">Payroll yang sudah tersedia tidak diubah.</p>
                </div>
                <button type="button" wire:click="dismissGenerateResult" class="rounded-lg p-1 hover:bg-on-primary-fixed/10" aria-label="Tutup ringkasan generate"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
            </div>

            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Total kandidat</dt><dd data-testid="generate-candidate-count" class="mt-1 font-numeric-data text-title-lg">{{ $generateResult['candidate_count'] }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Berhasil dibuat</dt><dd data-testid="generate-created-count" class="mt-1 font-numeric-data text-title-lg">{{ $generateResult['created_count'] }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Sudah tersedia</dt><dd data-testid="generate-existing-count" class="mt-1 font-numeric-data text-title-lg">{{ $generateResult['existing_count'] }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Dilewati</dt><dd data-testid="generate-skipped-count" class="mt-1 font-numeric-data text-title-lg">{{ $generateResult['skipped_count'] }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Belum punya rekening</dt><dd data-testid="generate-no-bank-count" class="mt-1 font-numeric-data text-title-lg">{{ count($generateResult['employees_without_bank_account']) }}</dd></div>
            </dl>

            @if ($generateResult['skipped_employees'] !== [])
                <div class="mt-4 rounded-lg bg-surface-container-lowest/70 p-3">
                    <h3 class="font-label-lg">Pegawai yang dilewati</h3>
                    <ul class="mt-2 space-y-1 text-body-sm">
                        @foreach ($generateResult['skipped_employees'] as $employee)
                            <li wire:key="skipped-payroll-employee-{{ $employee['employee_id'] }}"><span class="font-label-md">{{ $employee['name'] }} ({{ $employee['employee_number'] }})</span> — {{ $employee['reason'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($generateResult['employees_without_bank_account'] !== [])
                <div class="mt-4 rounded-lg bg-surface-container-lowest/70 p-3">
                    <h3 class="font-label-lg">Pegawai belum memiliki rekening aktif</h3>
                    <p class="mt-1 text-body-sm">Rekening kosong tidak menggagalkan generate.</p>
                    <ul class="mt-2 space-y-1 text-body-sm">
                        @foreach ($generateResult['employees_without_bank_account'] as $employee)
                            <li wire:key="no-bank-payroll-employee-{{ $employee['employee_id'] }}">{{ $employee['name'] }} ({{ $employee['employee_number'] }})</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>
    @endif

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Ringkasan penggajian">
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3"><div><p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Pegawai</p><p data-testid="summary-total-employees" data-value="{{ $summary['total_employees'] }}" class="mt-2 font-numeric-data text-headline-md text-on-surface">{{ number_format($summary['total_employees'], 0, ',', '.') }}</p></div><span class="material-symbols-outlined rounded-lg bg-primary-fixed p-2 text-on-primary-fixed" aria-hidden="true">groups</span></div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3"><div><p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Gaji Bersih</p><p data-testid="summary-total-net" data-value="{{ $summary['total_net_amount'] }}" class="mt-2 font-numeric-data text-headline-sm text-on-surface">{{ $this->formatMoney($summary['total_net_amount']) }}</p></div><span class="material-symbols-outlined rounded-lg bg-secondary-container p-2 text-on-secondary-container" aria-hidden="true">payments</span></div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3"><div><p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Draft</p><p data-testid="summary-draft-count" data-value="{{ $summary['draft_count'] }}" class="mt-2 font-numeric-data text-headline-md text-on-surface">{{ number_format($summary['draft_count'], 0, ',', '.') }}</p></div><span class="material-symbols-outlined rounded-lg bg-surface-container-high p-2 text-on-surface-variant" aria-hidden="true">draft</span></div>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <div class="flex items-start justify-between gap-3"><div><p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Sudah Dibayar</p><p data-testid="summary-paid-count" data-value="{{ $summary['paid_count'] }}" class="mt-2 font-numeric-data text-headline-md text-on-surface">{{ number_format($summary['paid_count'], 0, ',', '.') }}</p></div><span class="material-symbols-outlined rounded-lg bg-primary-fixed p-2 text-on-primary-fixed" aria-hidden="true">check_circle</span></div>
        </article>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="border-b border-outline-variant">
            <div class="max-w-full overflow-x-auto">
                <div class="flex min-w-max flex-nowrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
                    <div @class([
                        'flex shrink-0 items-center gap-2.5 whitespace-nowrap rounded-lg border px-3 py-2',
                        'border-emerald-200 bg-emerald-50 text-emerald-800' => $selectionSummary['selected_count'] > 0,
                        'border-outline-variant bg-surface-container-low text-on-surface-variant' => $selectionSummary['selected_count'] === 0,
                    ])>
                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">check_circle</span>
                        <span class="font-label-md" data-testid="payroll-selection-count">{{ number_format($selectionSummary['selected_count'], 0, ',', '.') }} pegawai terpilih</span>
                        <span class="h-6 w-px bg-current opacity-20" aria-hidden="true"></span>
                        <span class="text-label-sm opacity-80">Total gaji bersih</span>
                        <span class="font-numeric-data font-semibold" data-testid="payroll-selection-net" data-value="{{ $selectionSummary['selected_net_amount'] }}">{{ $this->formatMoney($selectionSummary['selected_net_amount']) }}</span>
                    </div>

                    <div class="flex shrink-0 flex-nowrap items-center gap-1.5">
                        @if ($selectionSummary['selected_count'] > 0)
                            <button type="button" wire:click="clearSelection" class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-outline-variant px-2.5 py-1.5 font-label-sm text-on-surface-variant hover:bg-surface-container-high">
                                <span class="material-symbols-outlined text-[17px]" aria-hidden="true">close</span>
                                <span>Batalkan Pilihan</span>
                            </button>
                        @endif
                        <button type="button" wire:click="openReturnToDraftConfirmation" wire:loading.attr="disabled" data-testid="open-return-to-draft-payroll" @disabled($selectionSummary['return_to_draft_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1.5 font-label-sm text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">undo</span>
                            <span>Kembalikan ke Draft</span>
                        </button>
                        <button type="button" wire:click="openFinalizeConfirmation" wire:loading.attr="disabled" data-testid="open-finalize-payroll" @disabled($selectionSummary['eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-2.5 py-1.5 font-label-sm text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">lock</span>
                            <span>Finalisasi Gaji</span>
                        </button>
                        <button type="button" wire:click="openMarkAsPaidConfirmation" wire:loading.attr="disabled" data-testid="open-mark-paid-payroll" @disabled($selectionSummary['mark_paid_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-emerald-600 px-2.5 py-1.5 font-label-sm text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">check_circle</span>
                            <span>Tandai Sudah Dibayar</span>
                        </button>
                        <button type="button" wire:click="openCancelPaymentConfirmation" wire:loading.attr="disabled" data-testid="open-cancel-payment-payroll" @disabled($selectionSummary['cancel_payment_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-error/40 bg-error-container px-2.5 py-1.5 font-label-sm text-on-error-container hover:bg-error-container/80 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">cancel</span>
                            <span>Batalkan Pembayaran</span>
                        </button>
                        <button type="button" wire:click="openBankTransferExport" wire:loading.attr="disabled" data-testid="open-bank-transfer-export" @disabled($selectionSummary['bank_transfer_export_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-emerald-600 bg-surface-container-lowest px-2.5 py-1.5 font-label-sm text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">download</span>
                            <span>Export Transfer Bank</span>
                        </button>
                        <button type="button" wire:click="openSlipPublicationConfirmation" wire:loading.attr="disabled" data-testid="open-slip-publication" @disabled($selectionSummary['publish_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-emerald-600 px-2.5 py-1.5 font-label-sm text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span class="material-symbols-outlined text-[17px]" aria-hidden="true">send</span>
                            <span>Terbitkan Slip</span>
                        </button>
                    </div>
                </div>
            </div>
            @error('selectedPayrolls')
                <p class="px-4 pb-3 text-body-sm text-error sm:px-5">{{ $message }}</p>
            @enderror
        </div>

        @if ($selectionSummary['all_page_selected'] && ! $allFilteredSelected && $filteredTotalCount > count($pageIds))
            <div class="border-b border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant sm:px-5" data-testid="select-all-filtered-banner">
                <span>{{ number_format(count($pageIds), 0, ',', '.') }} pegawai di halaman ini dipilih.</span>
                <button type="button" wire:click="selectAllFilteredResults" class="ml-1 font-label-md text-primary underline underline-offset-2">
                    Pilih semua {{ number_format($filteredTotalCount, 0, ',', '.') }} pegawai sesuai filter
                </button>
            </div>
        @elseif ($allFilteredSelected)
            <div class="border-b border-outline-variant bg-primary-fixed/40 px-4 py-3 text-body-sm text-on-primary-fixed sm:px-5" data-testid="all-filtered-selected-banner">
                Semua {{ number_format($selectionSummary['selected_count'], 0, ',', '.') }} pegawai sesuai filter dipilih.
                <button type="button" wire:click="clearSelection" class="ml-1 font-label-md underline underline-offset-2">Batalkan pilihan</button>
            </div>
        @endif

        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-[1480px] align-middle text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low align-middle whitespace-nowrap">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="w-14 px-3 py-3 text-center">
                            <input type="checkbox" wire:key="payroll-select-page-{{ $selectionSummary['all_page_selected'] ? '1' : '0' }}" wire:change="setSelectCurrentPage($event.target.checked)" @checked($selectionSummary['all_page_selected']) data-testid="payroll-select-page" aria-label="Pilih semua payroll di halaman ini" class="h-4 w-4 rounded border-outline-variant text-primary focus:ring-primary">
                        </th>
                        <th class="px-5 py-3">Nama Pegawai / NIP</th>
                        <th class="px-5 py-3">Unit</th>
                        <th class="px-5 py-3 text-right">Total Pendapatan</th>
                        <th class="px-5 py-3 text-right">Total Potongan</th>
                        <th class="px-5 py-3 text-right">Gaji Bersih</th>
                        <th class="min-w-40 px-5 py-3 text-center">Status Penggajian</th>
                        <th class="min-w-40 px-5 py-3 text-center">Metode Pembayaran</th>
                        <th class="min-w-44 px-5 py-3 text-center">Status Pembayaran</th>
                        <th class="min-w-36 px-5 py-3 text-center">Status Slip</th>
                        <th class="w-32 min-w-32 px-4 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant align-middle">
                    @forelse ($payrolls as $payroll)
                        @php($isSelected = $allFilteredSelected || in_array($payroll->id, $selectedPayrollIds, true))
                        <tr wire:key="monthly-payroll-{{ $payroll->id }}" class="{{ $isSelected ? 'bg-primary-fixed/20' : 'hover:bg-surface-container-low/50' }}">
                            <td data-testid="payroll-row-number-{{ $payroll->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $payrolls->firstItem() + $loop->index }}</td>
                            <td class="px-3 py-4 text-center">
                                <input type="checkbox" wire:key="payroll-select-row-{{ $payroll->id }}-{{ $isSelected ? '1' : '0' }}" wire:change="setPayrollSelection({{ $payroll->id }}, $event.target.checked)" @checked($isSelected) data-testid="payroll-select-{{ $payroll->id }}" aria-label="Pilih payroll {{ $payroll->employee_name }}" class="h-4 w-4 rounded border-outline-variant text-primary focus:ring-primary">
                            </td>
                            <td class="whitespace-nowrap px-5 py-4"><p class="whitespace-nowrap font-label-lg text-on-surface">{{ $payroll->employee_name }}</p><p class="whitespace-nowrap font-numeric-data text-body-sm text-on-surface-variant">{{ $payroll->employee_number }}</p></td>
                            <td class="whitespace-nowrap px-5 py-4 text-body-md text-on-surface">{{ $payroll->primary_unit_name }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data text-on-surface">{{ $this->formatMoney($payroll->total_earnings) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data text-on-surface">{{ $this->formatMoney($payroll->total_deductions) }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right font-numeric-data font-semibold text-on-surface">{{ $this->formatMoney($payroll->net_amount) }}</td>
                            <td class="min-w-40 px-5 py-4 text-center"><span class="inline-flex min-h-7 shrink-0 items-center justify-center whitespace-nowrap rounded-full px-3 py-1 text-label-sm leading-none {{ $payroll->status === \App\Enums\PayrollStatus::Draft ? 'bg-surface-container-high text-on-surface-variant' : 'bg-primary-fixed text-on-primary-fixed' }}">{{ $payroll->status === \App\Enums\PayrollStatus::Draft ? 'Draft' : 'Final' }}</span></td>
                            <td class="min-w-40 px-5 py-4 text-center" data-testid="payroll-payment-method-{{ $payroll->id }}">
                                @php($paymentMethod = $paymentMethods[$payroll->id] ?? 'Snapshot Tidak Valid')
                                <span @class([
                                    'inline-flex min-h-7 shrink-0 items-center justify-center whitespace-nowrap rounded-full px-3 py-1 text-label-sm leading-none',
                                    'bg-secondary-container text-on-secondary-container' => $paymentMethod === 'Transfer Bank',
                                    'bg-surface-container-high text-on-surface' => $paymentMethod === 'Tunai',
                                    'bg-error-container text-on-error-container' => $paymentMethod === 'Snapshot Tidak Valid',
                                ])>{{ $paymentMethod }}</span>
                            </td>
                            <td class="min-w-44 px-5 py-4 text-center"><span class="inline-flex min-h-7 shrink-0 items-center justify-center whitespace-nowrap rounded-full px-3 py-1 text-label-sm leading-none {{ $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">{{ $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'Sudah Dibayar' : 'Belum Dibayar' }}</span></td>
                            <td class="min-w-36 px-5 py-4 text-center" data-testid="payroll-publication-status-{{ $payroll->id }}">
                                @if ($payroll->status !== \App\Enums\PayrollStatus::Draft && $payroll->published_at !== null)
                                    <span class="inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full bg-emerald-50 px-3 py-1 text-label-sm leading-none text-emerald-800">Terbit</span>
                                @else
                                    <span class="inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full bg-surface-container-high px-3 py-1 text-label-sm leading-none text-on-surface-variant">Belum Terbit</span>
                                @endif
                            </td>
                            <td class="w-32 min-w-32 px-4 py-4 text-center">
                                <div class="inline-flex flex-nowrap items-center justify-center gap-1.5 whitespace-nowrap">
                                @if ($payroll->status === \App\Enums\PayrollStatus::Draft && $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Unpaid)
                                    <button type="button" wire:click="openPayrollFix({{ $payroll->id }})" data-testid="payroll-action-{{ $payroll->id }}" class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg border border-outline-variant px-3 py-1.5 font-label-sm text-on-surface hover:bg-surface-container-high">
                                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">edit</span>
                                        <span>Fix Gaji</span>
                                    </button>
                                @else
                                    <button type="button" wire:click="openPayrollFix({{ $payroll->id }})" data-testid="payroll-action-{{ $payroll->id }}" title="Lihat Detail" aria-label="Lihat Detail" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant hover:bg-surface-container-high focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">visibility</span>
                                    </button>
                                @endif
                                @if ($payroll->status === \App\Enums\PayrollStatus::Final)
                                    <button type="button" wire:click="openPayrollSlipPreview({{ $payroll->id }})" wire:loading.attr="disabled" wire:target="openPayrollSlipPreview" data-testid="payroll-slip-action-{{ $payroll->id }}" title="Slip Gaji" aria-label="Slip Gaji" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant hover:bg-surface-container-high focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60">
                                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">receipt_long</span>
                                    </button>
                                @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="px-5 py-12 text-center text-on-surface-variant">
                                @if (! $hasPayrollForPeriod)
                                    <p class="font-label-lg text-on-surface">Belum ada penggajian pada periode ini.</p>
                                    <p class="mt-1 text-body-sm">Gunakan tombol Generate Gaji untuk membuat transaksi penggajian.</p>
                                @else
                                    <p class="font-label-lg text-on-surface">Tidak ada penggajian yang sesuai filter.</p>
                                    <p class="mt-1 text-body-sm">Ubah pencarian atau filter untuk menampilkan data lainnya.</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $payrolls->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isPayrollSlipPreviewOpen && $payrollSlipPreview !== [] && $payrollSlipPreviewId !== null)
        <div wire:key="payroll-slip-preview-{{ $payrollSlipPreviewId }}" class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="payroll-slip-preview-title" x-data="{ printLoading: false, downloadLoading: false, async downloadPdf(event) { if (this.downloadLoading) { return; } const downloadUrl = event.currentTarget.href; this.downloadLoading = true; try { const response = await fetch(downloadUrl, { credentials: 'same-origin' }); if (! response.ok) { throw new Error('PDF download failed'); } const blob = await response.blob(); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.download = new URL(downloadUrl, window.location.origin).pathname.split('/').pop() || 'slip-gaji.pdf'; document.body.appendChild(link); link.click(); link.remove(); URL.revokeObjectURL(url); } catch (error) { /* Reset below when the request fails. */ } finally { this.downloadLoading = false; } } }" x-init="$nextTick(() => $refs.closePayrollSlip.focus())" @keydown.escape.window="$wire.closePayrollSlipPreview()">
            <div class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex shrink-0 items-center justify-between gap-4 border-b border-outline-variant px-5 py-4 sm:px-6">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="material-symbols-outlined rounded-lg bg-primary-fixed p-2 text-on-primary-fixed" aria-hidden="true">receipt_long</span>
                        <div class="min-w-0">
                            <h2 id="payroll-slip-preview-title" class="truncate text-headline-sm font-headline-sm text-on-surface">Preview Slip Gaji</h2>
                            <p class="truncate text-body-sm text-on-surface-variant">{{ $payrollSlipPreview['employee']['name'] }} — {{ $payrollSlipPreview['period']['label'] }}</p>
                        </div>
                    </div>
                    <button type="button" wire:click="closePayrollSlipPreview" aria-label="Tutup preview slip gaji" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-surface-container-high">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto bg-surface-container-low p-3 sm:p-6">
                    <div class="mx-auto max-w-[210mm] bg-white p-5 shadow-sm sm:p-8" data-testid="payroll-slip-preview-document">
                        @include('payroll.partials.slip-document', [
                            'slip' => $payrollSlipPreview,
                            'logoSource' => asset('images/annur_logo2.png'),
                        ])
                    </div>
                </div>

                <div class="shrink-0 border-t border-outline-variant bg-surface-container-lowest px-5 py-4 sm:px-6">
                    @if (! $payrollSlipPreview['can_print'])
                        <p class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="payroll-slip-unpaid-note">Slip gaji belum dapat dicetak atau diunduh.</p>
                    @endif
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <button x-ref="closePayrollSlip" type="button" wire:click="closePayrollSlipPreview" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-outline-variant px-4 py-2 font-label-md text-on-surface-variant hover:bg-surface-container-high">Tutup</button>
                        @if ($payrollSlipPreview['can_print'])
                            <a href="{{ route('monthly-payroll.slip-pdf', ['payroll' => $payrollSlipPreviewId, 'mode' => 'print']) }}" target="_blank" rel="noopener" @click="if (printLoading) { $event.preventDefault() } else { printLoading = true }" :class="printLoading && 'pointer-events-none opacity-60'" data-testid="print-payroll-slip" class="inline-flex min-h-10 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-outline-variant px-4 py-2 font-label-md text-on-surface hover:bg-surface-container-high">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">print</span>
                                <span x-text="printLoading ? 'Membuka...' : 'Cetak'">Cetak</span>
                            </a>
                            <a href="{{ route('monthly-payroll.slip-pdf', ['payroll' => $payrollSlipPreviewId, 'mode' => 'download']) }}" @click.prevent="downloadPdf($event)" :class="downloadLoading && 'pointer-events-none opacity-60'" data-testid="download-payroll-slip" class="inline-flex min-h-10 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-4 py-2 font-label-md text-on-primary hover:bg-primary/90">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">download</span>
                                <span x-text="downloadLoading ? 'Menyiapkan...' : 'Unduh PDF'">Unduh PDF</span>
                            </a>
                        @else
                            <button type="button" disabled data-testid="print-payroll-slip" class="inline-flex min-h-10 cursor-not-allowed items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-outline-variant px-4 py-2 font-label-md text-on-surface-variant opacity-50">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">print</span>
                                <span>Cetak</span>
                            </button>
                            <button type="button" disabled data-testid="download-payroll-slip" class="inline-flex min-h-10 cursor-not-allowed items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-4 py-2 font-label-md text-on-primary opacity-50">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">download</span>
                                <span>Unduh PDF</span>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($payrollFix !== null)
        <livewire:payroll-fix :payroll="$payrollFix" :modal="true" :key="'payroll-fix-modal-'.$payrollFix->id" />
    @endif

    @if ($isFinalizeConfirmationOpen && $finalizePreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="finalize-payroll-title" x-data x-init="$nextTick(() => $refs.cancelFinalizePayroll.focus())" @keydown.escape.window="$wire.closeFinalizeConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="finalize-payroll-title" class="text-headline-sm font-headline-sm text-on-surface">Finalisasi Gaji</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Apakah Anda yakin ingin melakukan finalisasi penggajian pegawai terpilih?</p>
                </div>
                <form wire:submit="finalizeSelected" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Periode penggajian</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $payrollMonthLabel }}</dd><dd class="text-body-sm text-on-surface-variant">{{ $periodLabel }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total gaji bersih eligible</dt><dd data-testid="finalize-preview-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($finalizePreview['total_net_amount'] ?? '0.00') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="finalize-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizePreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Eligible / Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface"><span data-testid="finalize-preview-eligible">{{ number_format((int) ($finalizePreview['eligible_count'] ?? 0), 0, ',', '.') }}</span> / <span data-testid="finalize-preview-ineligible">{{ number_format((int) ($finalizePreview['ineligible_count'] ?? 0), 0, ',', '.') }}</span></dd></div>
                        <div class="rounded-lg bg-secondary-container p-3"><dt class="text-label-sm text-on-secondary-container">Transfer Bank</dt><dd data-testid="finalize-preview-transfer-count" class="mt-1 font-numeric-data text-title-lg text-on-secondary-container">{{ number_format((int) ($finalizePreview['transfer_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-high p-3"><dt class="text-label-sm text-on-surface-variant">Tunai</dt><dd data-testid="finalize-preview-cash-count" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizePreview['cash_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if ((int) ($finalizePreview['zero_net_count'] ?? 0) > 0)
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="finalize-preview-zero-warning">
                            Terdapat {{ number_format((int) $finalizePreview['zero_net_count'], 0, ',', '.') }} payroll dengan gaji bersih Rp 0. Payroll ini tetap boleh difinalisasi.
                        </div>
                    @endif

                    @if (($finalizePreview['cash_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface" data-testid="finalize-preview-cash-list">
                            <p class="font-label-md">Informasi Pembayaran Tunai</p>
                            <ul class="mt-2 max-h-40 space-y-2 overflow-y-auto">
                                @foreach ($finalizePreview['cash_rows'] as $row)
                                    <li wire:key="finalize-cash-{{ $row['payroll_id'] }}"><span class="font-label-md">{{ $row['employee_name'] }}</span><br><span class="text-on-surface-variant">{{ $row['reason'] }}</span></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (($finalizePreview['ineligible_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="finalize-preview-ineligible-list">
                            <p class="font-label-md">Payroll yang tidak akan diproses:</p>
                            <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto">
                                @foreach ($finalizePreview['ineligible_rows'] as $row)
                                    <li wire:key="finalize-ineligible-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant">Setelah finalisasi, nominal gaji dan metode pembayaran akan dikunci. Payroll dapat dikembalikan ke Draft selama belum dibayar.</p>

                    @error('selectedPayrolls')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelFinalizePayroll" type="button" wire:click="closeFinalizeConfirmation" wire:loading.attr="disabled" wire:target="finalizeSelected" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="finalizeSelected" data-testid="confirm-finalize-payroll" @disabled((int) ($finalizePreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="finalizeSelected" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">lock</span><span>Finalisasi Gaji</span></span>
                            <span wire:loading wire:target="finalizeSelected" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="finalizeSelected">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($finalizeResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="finalize-result-title" x-data x-init="$nextTick(() => $refs.closeFinalizeResult.focus())" @keydown.escape.window="$wire.dismissFinalizeResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="finalize-result-title" class="text-headline-sm font-headline-sm text-on-surface">Finalisasi Gaji Selesai</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil finalisasi payroll terpilih.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="finalize-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizeResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-primary-fixed/40 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil</dt><dd data-testid="finalize-result-finalized" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizeResult['finalized_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="finalize-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizeResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Nol</dt><dd data-testid="finalize-result-zero" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($finalizeResult['zero_net_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if (($finalizeResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="finalize-result-failed-list">
                            <p class="font-label-md">Payroll yang gagal/dilewati:</p>
                            <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
                                @foreach ($finalizeResult['failed_rows'] as $row)
                                    <li wire:key="finalize-failed-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <button x-ref="closeFinalizeResult" type="button" wire:click="dismissFinalizeResult" data-testid="dismiss-finalize-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isReturnToDraftConfirmationOpen && $returnToDraftPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="return-draft-title" x-data x-init="$nextTick(() => $refs.cancelReturnDraft.focus())" @keydown.escape.window="$wire.closeReturnToDraftConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="return-draft-title" class="text-headline-sm font-headline-sm text-on-surface">Kembalikan ke Draft</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Apakah Anda yakin ingin mengembalikan penggajian pegawai terpilih ke Draft?</p>
                </div>
                <form wire:submit="returnSelectedToDraft" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Periode penggajian</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $payrollMonthLabel }}</dd><dd class="text-body-sm text-on-surface-variant">{{ $periodLabel }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total gaji bersih eligible</dt><dd data-testid="return-draft-preview-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($returnToDraftPreview['total_net_amount'] ?? '0.00') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="return-draft-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($returnToDraftPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Eligible / Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface"><span data-testid="return-draft-preview-eligible">{{ number_format((int) ($returnToDraftPreview['eligible_count'] ?? 0), 0, ',', '.') }}</span> / <span data-testid="return-draft-preview-ineligible">{{ number_format((int) ($returnToDraftPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</span></dd></div>
                    </dl>

                    @if ((int) ($returnToDraftPreview['published_count'] ?? 0) > 0)
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="return-draft-publication-warning">
                            {{ number_format((int) $returnToDraftPreview['published_count'], 0, ',', '.') }} slip gaji sudah diterbitkan. Penerbitan slip tersebut akan otomatis dibatalkan ketika payroll dikembalikan ke Draft.
                        </div>
                    @endif

                    @if (($returnToDraftPreview['ineligible_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="return-draft-preview-ineligible-list">
                            <p class="font-label-md">Payroll yang tidak akan diproses:</p>
                            <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto">
                                @foreach ($returnToDraftPreview['ineligible_rows'] as $row)
                                    <li wire:key="return-draft-ineligible-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant">Penggajian akan dapat dikoreksi kembali. Nominal gaji tetap dipertahankan, namun snapshot rekening dan informasi finalisasi akan dihapus.</p>
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="return-draft-warning">Pastikan gaji pegawai yang dipilih belum ditransfer. Payroll yang sudah ditransfer secara aktual tidak boleh dikembalikan ke Draft, meskipun admin belum memperbarui status pembayaran dalam aplikasi.</p>

                    @error('selectedPayrolls')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelReturnDraft" type="button" wire:click="closeReturnToDraftConfirmation" wire:loading.attr="disabled" wire:target="returnSelectedToDraft" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="returnSelectedToDraft" data-testid="confirm-return-to-draft-payroll" @disabled((int) ($returnToDraftPreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-5 py-2.5 font-label-lg text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="returnSelectedToDraft" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">undo</span><span>Kembalikan ke Draft</span></span>
                            <span wire:loading wire:target="returnSelectedToDraft" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="returnSelectedToDraft">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($returnToDraftResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="return-draft-result-title" x-data x-init="$nextTick(() => $refs.closeReturnDraftResult.focus())" @keydown.escape.window="$wire.dismissReturnToDraftResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="return-draft-result-title" class="text-headline-sm font-headline-sm text-on-surface">Penggajian Dikembalikan ke Draft</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil pengembalian payroll terpilih ke Draft.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="return-draft-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($returnToDraftResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-primary-fixed/40 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil</dt><dd data-testid="return-draft-result-reverted" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($returnToDraftResult['reverted_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="return-draft-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($returnToDraftResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if (($returnToDraftResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="return-draft-result-failed-list">
                            <p class="font-label-md">Payroll yang gagal/dilewati:</p>
                            <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
                                @foreach ($returnToDraftResult['failed_rows'] as $row)
                                    <li wire:key="return-draft-failed-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <button x-ref="closeReturnDraftResult" type="button" wire:click="dismissReturnToDraftResult" data-testid="dismiss-return-draft-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isMarkAsPaidConfirmationOpen && $markAsPaidPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="mark-paid-title" x-data x-init="$nextTick(() => $refs.cancelMarkPaid.focus())" @keydown.escape.window="$wire.closeMarkAsPaidConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="mark-paid-title" class="text-headline-sm font-headline-sm text-on-surface">Tandai Sudah Dibayar</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Apakah Anda yakin ingin menandai penggajian pegawai terpilih sebagai sudah dibayar?</p>
                </div>
                <form wire:submit="markSelectedAsPaid" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Periode penggajian</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $payrollMonthLabel }}</dd><dd class="text-body-sm text-on-surface-variant">{{ $periodLabel }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total pembayaran eligible</dt><dd data-testid="mark-paid-preview-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($markAsPaidPreview['total_net_amount'] ?? '0.00') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="mark-paid-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($markAsPaidPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Eligible / Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface"><span data-testid="mark-paid-preview-eligible">{{ number_format((int) ($markAsPaidPreview['eligible_count'] ?? 0), 0, ',', '.') }}</span> / <span data-testid="mark-paid-preview-ineligible">{{ number_format((int) ($markAsPaidPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</span></dd></div>
                    </dl>

                    @if ((int) ($markAsPaidPreview['zero_net_count'] ?? 0) > 0)
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="mark-paid-preview-zero-warning">
                            Terdapat {{ number_format((int) $markAsPaidPreview['zero_net_count'], 0, ',', '.') }} payroll dengan gaji bersih Rp 0. Payroll ini tidak memerlukan transfer bank, tetapi tetap dapat ditandai sudah dibayar.
                        </div>
                    @endif

                    @if (($markAsPaidPreview['ineligible_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="mark-paid-preview-ineligible-list">
                            <p class="font-label-md">Payroll yang tidak akan diproses:</p>
                            <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto">
                                @foreach ($markAsPaidPreview['ineligible_rows'] as $row)
                                    <li wire:key="mark-paid-ineligible-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="mark-paid-warning-transfer">Pastikan seluruh pembayaran gaji pegawai yang akan diproses telah berhasil dilakukan.</p>
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="mark-paid-warning-locked">Untuk mengembalikan penggajian ke Draft, batalkan pembayaran terlebih dahulu.</p>
                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant" data-testid="mark-paid-warning-slip">Penandaan pembayaran tidak mengubah status publikasi slip gaji.</p>

                    @error('selectedPayrolls')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelMarkPaid" type="button" wire:click="closeMarkAsPaidConfirmation" wire:loading.attr="disabled" wire:target="markSelectedAsPaid" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="markSelectedAsPaid" data-testid="confirm-mark-paid-payroll" @disabled((int) ($markAsPaidPreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="markSelectedAsPaid" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">check_circle</span><span>Tandai Sudah Dibayar</span></span>
                            <span wire:loading wire:target="markSelectedAsPaid" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="markSelectedAsPaid">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($markAsPaidResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="mark-paid-result-title" x-data x-init="$nextTick(() => $refs.closeMarkPaidResult.focus())" @keydown.escape.window="$wire.dismissMarkAsPaidResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="mark-paid-result-title" class="text-headline-sm font-headline-sm text-on-surface">Pencatatan Pembayaran Selesai</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil pencatatan pembayaran payroll terpilih.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="mark-paid-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($markAsPaidResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil</dt><dd data-testid="mark-paid-result-paid" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($markAsPaidResult['paid_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="mark-paid-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($markAsPaidResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total berhasil dibayar</dt><dd data-testid="mark-paid-result-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($markAsPaidResult['total_paid_net_amount'] ?? '0.00') }}</dd></div>
                    </dl>

                    @if (($markAsPaidResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="mark-paid-result-failed-list">
                            <p class="font-label-md">Payroll yang gagal/dilewati:</p>
                            <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
                                @foreach ($markAsPaidResult['failed_rows'] as $row)
                                    <li wire:key="mark-paid-failed-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}, {{ $row['primary_unit_name'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <button x-ref="closeMarkPaidResult" type="button" wire:click="dismissMarkAsPaidResult" data-testid="dismiss-mark-paid-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isCancelPaymentConfirmationOpen && $cancelPaymentPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="cancel-payment-title" x-data x-init="$nextTick(() => $refs.cancelCancelPayment.focus())" @keydown.escape.window="$wire.closeCancelPaymentConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="cancel-payment-title" class="text-headline-sm font-headline-sm text-on-surface">Batalkan Pembayaran</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Batalkan pencatatan pembayaran payroll pegawai terpilih.</p>
                </div>
                <form wire:submit="cancelSelectedPayments" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai dipilih</dt><dd data-testid="cancel-payment-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($cancelPaymentPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total nominal dibatalkan</dt><dd data-testid="cancel-payment-preview-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($cancelPaymentPreview['total_net_amount'] ?? '0.00') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Eligible</dt><dd data-testid="cancel-payment-preview-eligible" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($cancelPaymentPreview['eligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Tidak eligible</dt><dd data-testid="cancel-payment-preview-ineligible" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($cancelPaymentPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if (($cancelPaymentPreview['ineligible_rows'] ?? []) !== [])
                        <div class="max-h-44 overflow-y-auto rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="cancel-payment-preview-ineligible-list">
                            <p class="font-label-md">Payroll yang tidak akan diproses:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach ($cancelPaymentPreview['ineligible_rows'] as $row)
                                    <li wire:key="cancel-payment-ineligible-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="cancel-payment-administrative-warning">Pembatalan ini hanya pencatatan administratif dan bukan pengembalian dana dari bank.</p>
                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant" data-testid="cancel-payment-preservation-note">Status Final, nominal, item, snapshot rekening, dan publikasi slip tetap dipertahankan.</p>
                    @error('selectedPayrolls')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelCancelPayment" type="button" wire:click="closeCancelPaymentConfirmation" wire:loading.attr="disabled" wire:target="cancelSelectedPayments" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="cancelSelectedPayments" data-testid="confirm-cancel-payment-payroll" @disabled((int) ($cancelPaymentPreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="cancelSelectedPayments" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">cancel</span><span>Batalkan Pembayaran</span></span>
                            <span wire:loading wire:target="cancelSelectedPayments" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="cancelSelectedPayments">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($cancelPaymentResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="cancel-payment-result-title" x-data x-init="$nextTick(() => $refs.closeCancelPaymentResult.focus())" @keydown.escape.window="$wire.dismissCancelPaymentResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="cancel-payment-result-title" class="text-headline-sm font-headline-sm text-on-surface">Pembatalan Pembayaran Selesai</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil pembatalan pembayaran payroll terpilih.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="cancel-payment-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($cancelPaymentResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil</dt><dd data-testid="cancel-payment-result-cancelled" class="mt-1 font-numeric-data text-title-lg text-emerald-800">{{ number_format((int) ($cancelPaymentResult['cancelled_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="cancel-payment-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($cancelPaymentResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total nominal</dt><dd data-testid="cancel-payment-result-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($cancelPaymentResult['total_net_amount'] ?? '0.00') }}</dd></div>
                    </dl>

                    @if (($cancelPaymentResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="cancel-payment-result-failed-list">
                            <p class="font-label-md">Payroll yang gagal/dilewati:</p>
                            <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
                                @foreach ($cancelPaymentResult['failed_rows'] as $row)
                                    <li wire:key="cancel-payment-failed-{{ $row['payroll_id'] }}">{{ $row['employee_name'] }} ({{ $row['employee_number'] }}, {{ $row['primary_unit_name'] }}) — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <button x-ref="closeCancelPaymentResult" type="button" wire:click="dismissCancelPaymentResult" data-testid="dismiss-cancel-payment-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isBankTransferExportOpen && $bankTransferExportPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="bank-transfer-export-title" x-data x-init="$nextTick(() => $refs.cancelBankTransferExport.focus())" @keydown.escape.window="$wire.closeBankTransferExport()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="bank-transfer-export-title" class="text-headline-sm font-headline-sm text-on-surface">Export Transfer Bank</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Unduh daftar acuan pembayaran Transfer Bank dan Tunai dari payroll terpilih.</p>
                </div>
                <form wire:submit="downloadBankTransferExport" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Periode penggajian</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $payrollMonthLabel }}</dd><dd class="text-body-sm text-on-surface-variant">{{ $periodLabel }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3">
                            <dt><label for="bank-transfer-payment-filter" class="text-label-sm text-on-surface-variant">Status pembayaran</label></dt>
                            <dd class="mt-1">
                                <select id="bank-transfer-payment-filter" wire:change="setBankTransferPaymentFilter($event.target.value)" data-testid="bank-transfer-payment-filter" class="w-full rounded-lg border-outline-variant bg-surface-container-lowest text-body-md focus:border-primary focus:ring-primary">
                                    @foreach ($bankTransferPaymentFilters as $value => $label)
                                        <option value="{{ $value }}" @selected($bankTransferPaymentFilter === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </dd>
                        </div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="bank-transfer-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($bankTransferExportPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Akan diexport / Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface"><span data-testid="bank-transfer-preview-export-count">{{ number_format((int) ($bankTransferExportPreview['export_count'] ?? 0), 0, ',', '.') }}</span> / <span data-testid="bank-transfer-preview-ineligible-count">{{ number_format((int) ($bankTransferExportPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</span></dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3 sm:col-span-2"><dt class="text-label-sm text-on-surface-variant">Total nominal export</dt><dd data-testid="bank-transfer-preview-net" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($bankTransferExportPreview['total_net_amount'] ?? '0.00') }}</dd></div>
                    </dl>

                    @if (($bankTransferExportPreview['ineligible_reasons'] ?? []) !== [])
                        <div class="rounded-lg border border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface" data-testid="bank-transfer-preview-ineligible-reasons">
                            <p class="font-label-md">Payroll yang tidak memenuhi syarat:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach ($bankTransferExportPreview['ineligible_reasons'] as $index => $reason)
                                    <li wire:key="bank-transfer-reason-{{ $index }}">{{ number_format((int) $reason['count'], 0, ',', '.') }} — {{ $reason['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (($bankTransferExportPreview['includes_paid'] ?? false) === true)
                        <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-body-sm text-amber-900" data-testid="bank-transfer-paid-warning">Data ini mencakup penggajian yang sudah dibayar. Pastikan tidak melakukan transfer ulang terhadap pegawai tersebut.</p>
                    @endif

                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant" data-testid="bank-transfer-readonly-note">Export tidak mengubah status pembayaran.</p>
                    @error('exportTransfer')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelBankTransferExport" type="button" wire:click="closeBankTransferExport" wire:loading.attr="disabled" wire:target="downloadBankTransferExport" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="downloadBankTransferExport" data-testid="download-bank-transfer-export" @disabled((int) ($bankTransferExportPreview['export_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="downloadBankTransferExport" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">download</span><span>Unduh Excel</span></span>
                            <span wire:loading wire:target="downloadBankTransferExport" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="downloadBankTransferExport">Menyiapkan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isSlipPublicationConfirmationOpen && $slipPublicationPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="slip-publication-title" x-data x-init="$nextTick(() => $refs.cancelSlipPublication.focus())" @keydown.escape.window="$wire.closeSlipPublicationConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="slip-publication-title" class="text-headline-sm font-headline-sm text-on-surface">Terbitkan Slip Gaji</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Terbitkan slip gaji untuk payroll terpilih yang memenuhi syarat.</p>
                </div>
                <form wire:submit="publishSelectedSlips" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Periode penggajian</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $payrollMonthLabel }}</dd><dd class="text-body-sm text-on-surface-variant">{{ $periodLabel }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="slip-publication-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($slipPublicationPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Dapat diterbitkan</dt><dd data-testid="slip-publication-preview-eligible" class="mt-1 font-numeric-data text-title-lg text-emerald-800">{{ number_format((int) ($slipPublicationPreview['eligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dilewati</dt><dd data-testid="slip-publication-preview-ineligible" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($slipPublicationPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if (($slipPublicationPreview['ineligible_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="slip-publication-preview-reasons">
                            <p class="font-label-md">Alasan payroll dilewati:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach (collect($slipPublicationPreview['ineligible_rows'])->groupBy('reason') as $reason => $rows)
                                    <li wire:key="slip-publication-reason-{{ $loop->index }}">{{ number_format($rows->count(), 0, ',', '.') }} — {{ $reason }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant" data-testid="slip-publication-readonly-note">Penerbitan slip tidak mengubah status pembayaran maupun nominal gaji.</p>
                    @error('selectedPayrolls')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelSlipPublication" type="button" wire:click="closeSlipPublicationConfirmation" wire:loading.attr="disabled" wire:target="publishSelectedSlips" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="publishSelectedSlips" data-testid="confirm-slip-publication" @disabled((int) ($slipPublicationPreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="publishSelectedSlips" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">send</span><span>Terbitkan Slip</span></span>
                            <span wire:loading wire:target="publishSelectedSlips" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="publishSelectedSlips">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($slipPublicationResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="slip-publication-result-title" x-data x-init="$nextTick(() => $refs.closeSlipPublicationResult.focus())" @keydown.escape.window="$wire.dismissSlipPublicationResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="slip-publication-result-title" class="text-headline-sm font-headline-sm text-on-surface">Penerbitan Slip Gaji Selesai</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil penerbitan slip payroll terpilih.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="slip-publication-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($slipPublicationResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil diterbitkan</dt><dd data-testid="slip-publication-result-published" class="mt-1 font-numeric-data text-title-lg text-emerald-800">{{ number_format((int) ($slipPublicationResult['published_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="slip-publication-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($slipPublicationResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>

                    @if (($slipPublicationResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="slip-publication-result-reasons">
                            <p class="font-label-md">Alasan payroll gagal/dilewati:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach (collect($slipPublicationResult['failed_rows'])->groupBy('reason') as $reason => $rows)
                                    <li wire:key="slip-publication-result-reason-{{ $loop->index }}">{{ number_format($rows->count(), 0, ',', '.') }} — {{ $reason }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <button x-ref="closeSlipPublicationResult" type="button" wire:click="dismissSlipPublicationResult" data-testid="dismiss-slip-publication-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @include('livewire.payroll.partials.payroll-bulk-sync-confirmation')

    @if ($isGenerateConfirmationOpen)
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="generate-payroll-title" x-data x-init="$nextTick(() => $refs.cancelGeneratePayroll.focus())" @keydown.escape.window="$wire.closeGenerateConfirmation()">
            <div class="my-auto w-full max-w-lg overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="generate-payroll-title" class="text-headline-sm font-headline-sm text-on-surface">Generate penggajian {{ $payrollMonthLabel }} untuk {{ $selectedUnitLabel }}?</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Periode {{ $periodLabel }}.</p>
                    <p class="mt-2 rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant">Payroll yang sudah tersedia tidak akan diubah.</p>
                </div>
                <form wire:submit="generatePayroll" class="space-y-4 p-5 sm:p-6">
                    @error('month')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    @error('year')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    @error('unitFilter')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelGeneratePayroll" type="button" wire:click="closeGenerateConfirmation" wire:loading.attr="disabled" wire:target="generatePayroll" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="generatePayroll" data-testid="confirm-generate-payroll" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="generatePayroll">Generate Gaji</span>
                            <span wire:loading wire:target="generatePayroll" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="generatePayroll">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
