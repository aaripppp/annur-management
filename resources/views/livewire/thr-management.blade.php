<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Pengelolaan THR</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Generate dan kelola transaksi THR tahunan pegawai.</p>
        </div>
        <div class="flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="openConfigurationSyncConfirmation" wire:loading.attr="disabled" wire:target="openConfigurationSyncConfirmation,synchronizeConfiguration" data-testid="open-thr-configuration-sync" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-primary px-4 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">sync</span>
                <span>Sinkronisasi Konfigurasi</span>
            </button>
            <button type="button" wire:click="openUnitSyncConfirmation" wire:loading.attr="disabled" wire:target="openUnitSyncConfirmation,synchronizeUnits" data-testid="open-thr-unit-sync" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-primary px-4 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">apartment</span>
                <span>Sinkronisasi Unit</span>
            </button>
            <button type="button" wire:click="openGenerateConfirmation" wire:loading.attr="disabled" wire:target="openGenerateConfirmation,generateThr" data-testid="open-generate-thr" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">redeem</span>
                <span>Generate THR</span>
            </button>
        </div>
    </div>

    @if ($generateResult !== [])
        <section class="rounded-xl border border-primary/30 bg-primary-fixed p-4 text-on-primary-fixed sm:p-5" data-testid="thr-generate-result">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="font-title-md">Generate THR selesai.</h2>
                    <p class="mt-1 text-body-sm">Transaksi THR yang sudah tersedia tidak diubah.</p>
                </div>
                <button type="button" wire:click="dismissGenerateResult" class="rounded-lg p-1 hover:bg-on-primary-fixed/10" aria-label="Tutup ringkasan generate"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Kandidat</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($generateResult['candidate_count'], 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Dibuat</dt><dd data-testid="thr-created-count" class="mt-1 font-numeric-data text-title-lg">{{ number_format($generateResult['created_count'], 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Sudah tersedia</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($generateResult['existing_count'], 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Dilewati</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($generateResult['skipped_count'], 0, ',', '.') }}</dd></div>
            </dl>
        </section>
    @endif

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-3" aria-label="Ringkasan THR">
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Pegawai</p>
            <p data-testid="thr-summary-employees" class="mt-2 font-numeric-data text-headline-md text-on-surface">{{ number_format($summary['total_employees'], 0, ',', '.') }}</p>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total THR</p>
            <p data-testid="thr-summary-total" class="mt-2 font-numeric-data text-headline-sm text-on-surface">{{ $this->formatMoney($summary['total_amount']) }}</p>
        </article>
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Dibayar</p>
            <p data-testid="thr-summary-paid" class="mt-2 font-numeric-data text-headline-sm text-on-surface">{{ $this->formatMoney($summary['paid_amount']) }}</p>
        </article>
    </section>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5" aria-label="Filter THR">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN
                <input type="search" wire:model.live.debounce.300ms="search" data-testid="thr-search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
            </label>
            <label class="text-label-sm text-on-surface-variant">TAHUN THR
                <select wire:model.live="year" data-testid="thr-year-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    @foreach ($years as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">UNIT
                <select wire:model.live="unitFilter" data-testid="thr-unit-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Unit</option>
                    @foreach ($schoolUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">STATUS
                <select wire:model.live="statusFilter" data-testid="thr-status-filter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Status</option>
                    <option value="draft">Draft</option>
                    <option value="final">Final</option>
                </select>
            </label>
        </div>
    </section>

    @if ($hasUnsavedTtmChanges)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="thr-unsaved-warning">
            Perubahan TTM belum disimpan.
        </div>
    @endif

    @error('ttm')
        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</div>
    @enderror

    @error('synchronization')
        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</div>
    @enderror

    @error('selectedThrTransactions')
        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</div>
    @enderror

    @error('exportTransfer')
        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</div>
    @enderror

    @if ($lifecycleResult !== [])
        <section class="rounded-xl border border-primary/30 bg-primary-fixed p-4 text-on-primary-fixed sm:p-5" data-testid="thr-lifecycle-result">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="font-title-md">Proses lifecycle THR selesai.</h2>
                    <p class="mt-1 text-body-sm">Transaksi yang tidak memenuhi validasi ditampilkan sebagai gagal.</p>
                </div>
                <button type="button" wire:click="dismissLifecycleResult" class="rounded-lg p-1 hover:bg-on-primary-fixed/10" aria-label="Tutup ringkasan lifecycle"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span></button>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Terpilih</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecycleResult['selected_count'] ?? 0, 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Berhasil</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecycleResult['finalized_count'] ?? $lifecycleResult['reverted_count'] ?? $lifecycleResult['paid_count'] ?? $lifecycleResult['cancelled_count'] ?? 0, 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecycleResult['ineligible_count'] ?? 0, 0, ',', '.') }}</dd></div>
                <div class="rounded-lg bg-surface-container-lowest/70 p-3"><dt class="text-label-sm">Gagal</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecycleResult['failed_count'] ?? 0, 0, ',', '.') }}</dd></div>
            </dl>
        </section>
    @endif

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="flex flex-col gap-3 border-b border-outline-variant bg-surface-container-low px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5">
            <div class="flex flex-wrap items-center gap-3 text-body-sm text-on-surface-variant">
                <span><strong class="text-on-surface">{{ number_format($selectionSummary['selected_count'], 0, ',', '.') }}</strong> terpilih</span>
                <span>{{ $this->formatMoney($selectionSummary['selected_amount']) }}</span>
                @if ($selectionSummary['all_page_selected'] && ! $allFilteredThrSelected && $transactions->total() > count($transactions->getCollection()))
                    <button type="button" wire:click="selectAllFilteredThrResults" class="font-label-lg text-primary hover:underline">Pilih semua {{ number_format($transactions->total(), 0, ',', '.') }} hasil</button>
                @elseif ($allFilteredThrSelected)
                    <button type="button" wire:click="clearThrSelection" class="font-label-lg text-primary hover:underline">Batalkan semua pilihan</button>
                @endif
            </div>
            <div class="min-w-0 overflow-x-auto">
                <div class="flex w-max shrink-0 flex-nowrap items-center gap-1.5">
                    <button type="button" wire:click="openReturnThrConfirmation" wire:loading.attr="disabled" wire:target="openReturnThrConfirmation,returnThrToDraft" data-testid="open-return-to-draft-thr" @disabled($selectionSummary['return_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1.5 font-label-sm text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">undo</span>
                        <span>Kembalikan ke Draft</span>
                    </button>
                    <button type="button" wire:click="openFinalizeThrConfirmation" wire:loading.attr="disabled" wire:target="openFinalizeThrConfirmation,finalizeThr" data-testid="open-finalize-thr" @disabled($selectionSummary['finalize_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-2.5 py-1.5 font-label-sm text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">lock</span>
                        <span>Finalisasi THR</span>
                    </button>
                    <button type="button" wire:click="openMarkThrPaidConfirmation" wire:loading.attr="disabled" wire:target="openMarkThrPaidConfirmation,markThrAsPaid" data-testid="open-mark-paid-thr" @disabled($selectionSummary['paid_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-emerald-600 px-2.5 py-1.5 font-label-sm text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">check_circle</span>
                        <span>Tandai Sudah Dibayar</span>
                    </button>
                    <button type="button" wire:click="openCancelThrPaymentConfirmation" wire:loading.attr="disabled" wire:target="openCancelThrPaymentConfirmation,cancelThrPayment" data-testid="open-cancel-payment-thr" @disabled($selectionSummary['cancel_payment_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-error/40 bg-error-container px-2.5 py-1.5 font-label-sm text-on-error-container hover:bg-error-container/80 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">cancel</span>
                        <span>Batalkan Pembayaran</span>
                    </button>
                    <button type="button" wire:click="openThrBankTransferExport" wire:loading.attr="disabled" wire:target="openThrBankTransferExport,downloadThrBankTransferExport" data-testid="open-thr-bank-transfer-export" @disabled($selectionSummary['export_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-emerald-600 bg-surface-container-lowest px-2.5 py-1.5 font-label-sm text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">download</span>
                        <span>Export Transfer Bank</span>
                    </button>
                    <button type="button" wire:click="openThrSlipPublicationConfirmation" wire:loading.attr="disabled" wire:target="openThrSlipPublicationConfirmation,publishThrSlips" data-testid="open-thr-slip-publication" @disabled($selectionSummary['publication_eligible_count'] === 0) class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-emerald-600 px-2.5 py-1.5 font-label-sm text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="material-symbols-outlined text-[17px]" aria-hidden="true">send</span>
                        <span>Terbitkan Slip</span>
                    </button>
                </div>
            </div>
        </div>
        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-[1260px] align-middle text-left">
                <thead class="bg-surface-container-low align-middle text-label-sm text-on-surface-variant whitespace-nowrap">
                    <tr>
                        <th class="w-14 px-4 py-3 text-center">
                            <input type="checkbox" wire:key="thr-select-page-{{ $selectionSummary['all_page_selected'] ? '1' : '0' }}" wire:change="setSelectCurrentThrPage($event.target.checked)" @checked($selectionSummary['all_page_selected']) data-testid="thr-select-page" aria-label="Pilih semua transaksi THR di halaman ini" class="h-4 w-4 rounded border-outline-variant text-primary focus:ring-primary">
                        </th>
                        <th class="w-16 px-4 py-3 text-center">NO.</th>
                        <th class="px-4 py-3 text-left">NAMA PEGAWAI</th>
                        <th class="px-4 py-3 text-left">UNIT</th>
                        <th class="px-4 py-3 text-center">GAJI POKOK</th>
                        <th class="px-4 py-3 text-center">TUNJANGAN JABATAN</th>
                        <th class="px-4 py-3 text-center">TUNJANGAN MASA KERJA</th>
                        <th class="px-4 py-3 text-center">TTM</th>
                        <th class="px-4 py-3 text-center">TOTAL THR</th>
                        <th class="px-4 py-3 text-center">STATUS</th>
                        <th class="px-4 py-3 text-center">PEMBAYARAN</th>
                        <th class="px-4 py-3 text-center">PUBLIKASI</th>
                        <th class="px-4 py-3 text-center">AKSI</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant align-middle">
                    @forelse ($transactions as $transaction)
                        @php
                            $items = $transaction->items->keyBy('component_key');
                            $isEditable = $transaction->status === \App\Enums\PayrollStatus::Draft && $transaction->payment_status === \App\Enums\PayrollPaymentStatus::Unpaid;
                            $isSelected = $allFilteredThrSelected || in_array($transaction->id, $selectedThrTransactionIds, true);
                            $storedTtm = (string) ($items['TTM']?->amount ?? '0');
                            $baseTotal = bcsub((string) $transaction->total_amount, $storedTtm, 2);
                            $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
                            $baseTotalJson = json_encode($baseTotal, $jsonFlags);
                            $totalPreview = $this->formatMoney($this->previewTotal($transaction));
                            $fallbackAmountJson = json_encode(str_replace('Rp ', '', $totalPreview), $jsonFlags);
                        @endphp
                        <tr wire:key="thr-transaction-{{ $transaction->id }}" class="text-body-sm text-on-surface">
                            <td class="px-4 py-4 text-center">
                                <input type="checkbox" wire:key="thr-select-row-{{ $transaction->id }}-{{ $isSelected ? '1' : '0' }}" wire:change="setThrSelection({{ $transaction->id }}, $event.target.checked)" @checked($isSelected) data-testid="thr-select-{{ $transaction->id }}" aria-label="Pilih {{ $transaction->employee_name }}" class="h-4 w-4 rounded border-outline-variant text-primary focus:ring-primary">
                            </td>
                            <td class="px-4 py-4 text-center text-on-surface-variant">{{ ($transactions->currentPage() - 1) * $transactions->perPage() + $loop->iteration }}</td>
                            <td class="whitespace-nowrap px-4 py-4 text-left">
                                <p class="whitespace-nowrap font-label-lg">{{ $transaction->employee_name }}</p>
                                <p class="mt-0.5 whitespace-nowrap text-body-xs text-on-surface-variant">{{ $transaction->employee_number }}</p>
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 text-left">{{ $transaction->primary_unit_name }}</td>
                            @foreach (['GAJI_POKOK', 'TUNJANGAN_JABATAN', 'TUNJANGAN_MASA_KERJA'] as $componentKey)
                                @php
                                    $componentAmount = str_replace('Rp ', '', $this->formatMoney($items[$componentKey]?->amount ?? 0));
                                @endphp
                                <td class="whitespace-nowrap px-4 py-4 text-center font-numeric-data">
                                    <span class="mx-auto inline-flex items-baseline gap-1 whitespace-nowrap tabular-nums">
                                        <span class="shrink-0 text-left">Rp.</span>
                                        <span class="min-w-0 flex-1 text-right">{{ $componentAmount }}</span>
                                    </span>
                                </td>
                            @endforeach
                            <td class="w-44 px-4 py-3 text-center align-middle">
                                <div class="mx-auto w-44">
                                    <x-money-input
                                        model="ttmInputs.{{ $transaction->id }}"
                                        :value="$ttmInputs[$transaction->id] ?? '0.00'"
                                        :disabled="!$isEditable"
                                        :readonly="!$isEditable"
                                        :id="'thr-ttm-'.$transaction->id"
                                        aria-label="TTM {{ $transaction->employee_name }}"
                                    />
                                </div>
                            </td>
                            <td
                                wire:key="thr-total-{{ $transaction->id }}-{{ md5((string) $transaction->total_amount.'|'.$baseTotal) }}"
                                class="whitespace-nowrap px-4 py-4 text-center font-numeric-data font-semibold"
                                x-data='{
                                    ttm: $wire.entangle("ttmInputs.{{ $transaction->id }}"),
                                    baseAmount: {!! $baseTotalJson !!},
                                    fallbackAmount: {!! $fallbackAmountJson !!},
                                    parseCents(value) {
                                        const normalized = String(value ?? "").trim();

                                        if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) {
                                            return null;
                                        }

                                        const parts = normalized.split(".");
                                        const integer = BigInt(parts[0]);
                                        const decimal = BigInt((parts[1] ?? "").padEnd(2, "0"));

                                        return (integer * 100n) + decimal;
                                    },
                                    formatMoney(cents) {
                                        const integer = (cents / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
                                        const decimal = (cents % 100n).toString().padStart(2, "0").replace(/0+$/, "");

                                        return "Rp. " + integer + (decimal === "" ? "" : "," + decimal);
                                    },
                                    renderTotal() {
                                        const fallback = this.fallbackAmount;

                                        try {
                                            const base = this.parseCents(this.baseAmount);
                                            const ttm = this.parseCents(this.ttm);

                                            if (base === null || ttm === null || !this.$refs.totalAmount) {
                                                if (this.$refs.totalAmount) {
                                                    this.$refs.totalAmount.textContent = fallback;
                                                }

                                                return;
                                            }

                                            this.$refs.totalAmount.textContent = this.formatMoney(base + ttm).replace("Rp. ", "");
                                        } catch (error) {
                                            if (this.$refs.totalAmount) {
                                                this.$refs.totalAmount.textContent = fallback;
                                            }
                                        }
                                    },
                                    initialize() {
                                        this.renderTotal();
                                        this.$watch("ttm", () => this.renderTotal());
                                    }
                                }'
                                x-init="initialize()"
                            >
                                <span class="mx-auto inline-flex items-baseline gap-1 whitespace-nowrap tabular-nums">
                                    <span class="shrink-0 text-left">Rp.</span>
                                    <span x-ref="totalAmount" class="min-w-0 flex-1 text-right">{{ str_replace('Rp ', '', $totalPreview) }}</span>
                                </span>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span class="{{ $transaction->status === \App\Enums\PayrollStatus::Draft ? 'bg-surface-container-high text-on-surface-variant' : 'bg-primary-fixed text-on-primary-fixed' }} inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full px-3 py-1 text-label-sm leading-none">{{ $transaction->status === \App\Enums\PayrollStatus::Draft ? 'Draft' : 'Final' }}</span>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span class="inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full px-3 py-1 text-label-sm leading-none {{ $transaction->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">{{ $transaction->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'Sudah Dibayar' : 'Belum Dibayar' }}</span>
                            </td>
                            <td class="px-4 py-4 text-center">
                                @if ($transaction->status !== \App\Enums\PayrollStatus::Draft && $transaction->published_at !== null)
                                    <span data-testid="thr-publication-status-{{ $transaction->id }}" class="inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full bg-emerald-50 px-3 py-1 text-label-sm leading-none text-emerald-800">Terbit</span>
                                @else
                                    <span data-testid="thr-publication-status-{{ $transaction->id }}" class="inline-flex min-h-7 items-center justify-center whitespace-nowrap rounded-full bg-surface-container-high px-3 py-1 text-label-sm leading-none text-on-surface-variant">Belum Terbit</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 text-center">
                                @if ($transaction->status === \App\Enums\PayrollStatus::Final)
                                    <button type="button" wire:click="openThrSlipPreview({{ $transaction->id }})" wire:loading.attr="disabled" wire:target="openThrSlipPreview" data-testid="thr-slip-action-{{ $transaction->id }}" title="Lihat Slip THR" aria-label="Lihat Slip THR" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant hover:bg-surface-container-high focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60">
                                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">receipt_long</span>
                                    </button>
                                @else
                                    <button type="button" disabled title="Slip THR hanya tersedia untuk Final" aria-label="Slip THR hanya tersedia untuk Final" class="inline-flex h-9 w-9 shrink-0 cursor-not-allowed items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant opacity-40">
                                        <span class="material-symbols-outlined text-[18px]" aria-hidden="true">receipt_long</span>
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="13" class="px-4 py-12 text-center text-body-md text-on-surface-variant">Belum ada transaksi THR pada filter ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex flex-col gap-3 border-t border-outline-variant px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
            <p class="text-body-sm text-on-surface-variant">{{ $transactions->firstItem() ?? 0 }}-{{ $transactions->lastItem() ?? 0 }} dari {{ $transactions->total() }} transaksi</p>
            <div>{{ $transactions->links() }}</div>
        </div>
    </section>

    @if ($isThrSlipPreviewOpen && $thrSlipPreview !== [] && $thrSlipPreviewId !== null)
        <div wire:key="thr-slip-preview-{{ $thrSlipPreviewId }}" class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="thr-slip-preview-title" x-data="{ downloadLoading: false, async downloadPdf(event) { if (this.downloadLoading) { return; } const downloadUrl = event.currentTarget.href; this.downloadLoading = true; try { const response = await fetch(downloadUrl, { credentials: 'same-origin' }); if (! response.ok) { throw new Error('PDF download failed'); } const blob = await response.blob(); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.download = new URL(downloadUrl, window.location.origin).pathname.split('/').pop() || 'slip-thr.pdf'; document.body.appendChild(link); link.click(); link.remove(); URL.revokeObjectURL(url); } catch (error) { /* Reset below when the request fails. */ } finally { this.downloadLoading = false; } } }" x-init="$nextTick(() => $refs.closeThrSlip.focus())" @keydown.escape.window="$wire.closeThrSlipPreview()">
            <div class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex shrink-0 items-center justify-between gap-4 border-b border-outline-variant px-5 py-4 sm:px-6">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="material-symbols-outlined rounded-lg bg-primary-fixed p-2 text-on-primary-fixed" aria-hidden="true">receipt_long</span>
                        <div class="min-w-0">
                            <h2 id="thr-slip-preview-title" class="truncate text-headline-sm font-headline-sm text-on-surface">Preview Slip THR</h2>
                            <p class="truncate text-body-sm text-on-surface-variant">{{ $thrSlipPreview['employee']['name'] }} — {{ $thrSlipPreview['period']['label'] }}</p>
                        </div>
                    </div>
                    <button type="button" wire:click="closeThrSlipPreview" aria-label="Tutup preview slip THR" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-surface-container-high">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto bg-surface-container-low p-3 sm:p-6">
                    <div class="mx-auto max-w-[210mm] bg-white p-5 shadow-sm sm:p-8" data-testid="thr-slip-preview-document">
                        @include('thr.partials.slip-document', [
                            'slip' => $thrSlipPreview,
                            'logoSource' => asset('images/annur_logo2.png'),
                        ])
                    </div>
                </div>
                <div class="shrink-0 border-t border-outline-variant bg-surface-container-lowest px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <button x-ref="closeThrSlip" type="button" wire:click="closeThrSlipPreview" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-outline-variant px-4 py-2 font-label-md text-on-surface-variant hover:bg-surface-container-high">Tutup</button>
                        <a href="{{ route('thr-management.slip-pdf', ['transaction' => $thrSlipPreviewId]) }}" @click.prevent="downloadPdf($event)" :class="downloadLoading && 'pointer-events-none opacity-60'" data-testid="download-thr-slip" class="inline-flex min-h-10 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-4 py-2 font-label-md text-on-primary hover:bg-primary/90">
                            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">download</span>
                            <span x-text="downloadLoading ? 'Menyiapkan...' : 'Unduh PDF'">Unduh PDF</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="flex justify-end">
        <button type="button" wire:click="saveTtm" wire:loading.attr="disabled" wire:target="saveTtm" data-testid="save-thr-ttm" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
            <span wire:loading.remove wire:target="saveTtm" class="material-symbols-outlined text-[20px]" aria-hidden="true">save</span>
            <span wire:loading wire:target="saveTtm" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
            <span wire:loading.remove wire:target="saveTtm">Simpan Perubahan</span>
            <span wire:loading wire:target="saveTtm">Menyimpan...</span>
        </button>
    </div>

    @if ($isGenerateConfirmationOpen)
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="generate-thr-title" x-data x-init="$nextTick(() => $refs.cancelGenerateThr.focus())" @keydown.escape.window="$wire.closeGenerateConfirmation()">
            <div class="w-full max-w-xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-4 sm:px-6">
                    <h2 id="generate-thr-title" class="text-headline-sm font-headline-sm text-on-surface">Generate THR</h2>
                    <p class="mt-1 text-body-sm text-on-surface-variant">Buat transaksi THR tahunan untuk pegawai aktif yang memiliki unit utama aktif.</p>
                </div>
                <form wire:submit="generateThr" class="space-y-5 p-5 sm:p-6">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="text-label-sm text-on-surface-variant">TAHUN THR
                            <select wire:model="generateYear" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                @foreach ($years as $yearOption)
                                    <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-label-sm text-on-surface-variant">UNIT PEGAWAI
                            <select wire:model="generateUnitId" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                <option value="">Semua Unit</option>
                                @foreach ($schoolUnits as $unit)
                                    <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="rounded-xl bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">
                        <p class="font-label-lg text-on-surface">Komponen transaksi</p>
                        <p class="mt-1">Gaji Pokok, Tunjangan Jabatan, dan Tunjangan Masa Kerja mengikuti konfigurasi payroll pegawai. TTM dibuat dengan nominal Rp 0.</p>
                        <p class="mt-1">Transaksi yang sudah ada pada tahun tersebut tidak ditimpa.</p>
                    </div>
                    @error('generate')
                        <p class="text-body-sm text-error">{{ $message }}</p>
                    @enderror
                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelGenerateThr" type="button" wire:click="closeGenerateConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="generateThr" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="generateThr">Generate THR</span>
                            <span wire:loading wire:target="generateThr">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($synchronizationConfirmation !== '')
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="thr-synchronization-title" x-data x-init="$nextTick(() => $refs.cancelThrSynchronization.focus())" @keydown.escape.window="$wire.cancelSynchronization()">
            <div class="w-full max-w-xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-4 sm:px-6">
                    <h2 id="thr-synchronization-title" class="text-headline-sm font-headline-sm text-on-surface">
                        {{ $synchronizationConfirmation === 'unit' ? 'Sinkronisasi Unit' : 'Sinkronisasi Konfigurasi' }}
                    </h2>
                    <p class="mt-1 text-body-sm text-on-surface-variant">Hanya transaksi Draft dan Unpaid dalam scope berikut yang akan diproses.</p>
                </div>
                <div class="space-y-3 p-5 sm:p-6">
                    <dl class="rounded-xl bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">
                        <div class="flex items-center justify-between gap-4">
                            <dt>Tahun THR</dt>
                            <dd class="font-label-lg text-on-surface">{{ $synchronizationYear }}</dd>
                        </div>
                        <div class="mt-2 flex items-center justify-between gap-4">
                            <dt>Unit</dt>
                            <dd class="text-right font-label-lg text-on-surface">{{ $synchronizationUnitLabel }}</dd>
                        </div>
                    </dl>
                    <p class="text-body-sm text-on-surface-variant">
                        {{ $synchronizationConfirmation === 'unit'
                            ? 'Snapshot unit transaksi akan diperbarui dari primary unit aktif terbaru. Komponen dan nominal THR tidak berubah.'
                            : 'Tiga komponen payroll akan mengikuti konfigurasi terbaru. TTM manual tetap dipertahankan dan total THR dihitung ulang.' }}
                    </p>
                    @error('synchronization')
                        <p class="text-body-sm text-error">{{ $message }}</p>
                    @enderror
                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelThrSynchronization" type="button" wire:click="cancelSynchronization" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        @if ($synchronizationConfirmation === 'unit')
                            <button type="button" wire:click="synchronizeUnits" wire:loading.attr="disabled" wire:target="synchronizeUnits" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                                <span wire:loading.remove wire:target="synchronizeUnits">Sinkronkan Unit</span>
                                <span wire:loading wire:target="synchronizeUnits">Menyinkronkan...</span>
                            </button>
                        @else
                            <button type="button" wire:click="synchronizeConfiguration" wire:loading.attr="disabled" wire:target="synchronizeConfiguration" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                                <span wire:loading.remove wire:target="synchronizeConfiguration">Sinkronkan Konfigurasi</span>
                                <span wire:loading wire:target="synchronizeConfiguration">Menyinkronkan...</span>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($lifecycleConfirmation !== '')
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="thr-lifecycle-title" x-data x-init="$nextTick(() => $refs.cancelThrLifecycle.focus())" @keydown.escape.window="$wire.closeLifecycleConfirmation()">
            <div class="w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-4 sm:px-6">
                    <h2 id="thr-lifecycle-title" class="text-headline-sm font-headline-sm text-on-surface">
                        {{ match ($lifecycleConfirmation) { 'finalize' => 'Finalisasi THR', 'return' => 'Buka Kembali THR', 'cancel' => 'Batalkan Pembayaran THR', default => 'Tandai THR Sudah Dibayar' } }}
                    </h2>
                    <p class="mt-1 text-body-sm text-on-surface-variant">Preview dibekukan saat dialog dibuka dan akan divalidasi ulang saat diproses.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Terpilih</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($lifecyclePreview['selected_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($lifecyclePreview['eligible_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($lifecyclePreview['ineligible_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total nominal</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($lifecyclePreview['total_amount'] ?? '0.00') }}</dd></div>
                    </dl>
                    @if ($lifecycleConfirmation === 'finalize')
                        <div class="grid grid-cols-2 gap-3">
                            <div class="rounded-lg bg-secondary-container p-3 text-on-secondary-container"><dt class="text-label-sm">Transfer Bank</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecyclePreview['transfer_count'] ?? 0, 0, ',', '.') }}</dd></div>
                            <div class="rounded-lg bg-surface-container-high p-3 text-on-surface"><dt class="text-label-sm">Tunai</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($lifecyclePreview['cash_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        </div>
                        <p class="text-body-sm text-on-surface-variant">Rekening aktif dan lengkap akan disimpan sebagai snapshot. Jika tidak tersedia, transaksi menggunakan metode Tunai.</p>
                    @elseif ($lifecycleConfirmation === 'return')
                        <p class="text-body-sm text-on-surface-variant">Status kembali menjadi Draft. Item, nominal, dan TTM dipertahankan; snapshot rekening serta metadata finalisasi dan publikasi dibersihkan.</p>
                    @elseif ($lifecycleConfirmation === 'cancel')
                        <p class="text-body-sm text-on-surface-variant">Pembatalan hanya mengubah status pencatatan pembayaran menjadi Belum Dibayar dan membersihkan metadata pembayaran. Status Final, metadata finalisasi, snapshot rekening, item, dan nominal tetap dipertahankan.</p>
                    @else
                        <p class="text-body-sm text-on-surface-variant">Pembayaran hanya berlaku untuk transaksi Final + Unpaid. Item, nominal, dan snapshot rekening tidak diubah.</p>
                    @endif
                    @if (($lifecyclePreview['ineligible_rows'] ?? []) !== [])
                        <div class="max-h-40 overflow-y-auto rounded-lg border border-outline-variant p-3 text-body-sm">
                            <p class="font-label-lg text-on-surface">Transaksi tidak eligible</p>
                            <ul class="mt-2 space-y-1 text-on-surface-variant">
                                @foreach ($lifecyclePreview['ineligible_rows'] as $row)
                                    <li>{{ $row['employee_name'] }} — {{ $row['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelThrLifecycle" type="button" wire:click="closeLifecycleConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        @if ($lifecycleConfirmation === 'finalize')
                            <button type="button" wire:click="finalizeThr" wire:loading.attr="disabled" wire:target="finalizeThr" @disabled(($lifecyclePreview['eligible_count'] ?? 0) === 0) class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60"><span wire:loading.remove wire:target="finalizeThr">Finalisasi</span><span wire:loading wire:target="finalizeThr">Memproses...</span></button>
                        @elseif ($lifecycleConfirmation === 'return')
                            <button type="button" wire:click="returnThrToDraft" wire:loading.attr="disabled" wire:target="returnThrToDraft" @disabled(($lifecyclePreview['eligible_count'] ?? 0) === 0) class="min-h-11 rounded-xl border border-amber-300 bg-amber-50 px-5 py-2.5 font-label-lg text-amber-900 disabled:cursor-not-allowed disabled:opacity-60"><span wire:loading.remove wire:target="returnThrToDraft">Buka Kembali</span><span wire:loading wire:target="returnThrToDraft">Memproses...</span></button>
                        @elseif ($lifecycleConfirmation === 'cancel')
                            <button type="button" wire:click="cancelThrPayment" wire:loading.attr="disabled" wire:target="cancelThrPayment" @disabled(($lifecyclePreview['eligible_count'] ?? 0) === 0) class="min-h-11 rounded-xl border border-error/40 bg-error-container px-5 py-2.5 font-label-lg text-on-error-container disabled:cursor-not-allowed disabled:opacity-60"><span wire:loading.remove wire:target="cancelThrPayment">Batalkan Pembayaran</span><span wire:loading wire:target="cancelThrPayment">Memproses...</span></button>
                        @else
                            <button type="button" wire:click="markThrAsPaid" wire:loading.attr="disabled" wire:target="markThrAsPaid" @disabled(($lifecyclePreview['eligible_count'] ?? 0) === 0) class="min-h-11 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white disabled:cursor-not-allowed disabled:opacity-60"><span wire:loading.remove wire:target="markThrAsPaid">Tandai Dibayar</span><span wire:loading wire:target="markThrAsPaid">Memproses...</span></button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isThrSlipPublicationConfirmationOpen && $thrSlipPublicationPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="thr-slip-publication-title" x-data x-init="$nextTick(() => $refs.cancelThrSlipPublication.focus())" @keydown.escape.window="$wire.closeThrSlipPublicationConfirmation()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="thr-slip-publication-title" class="text-headline-sm font-headline-sm text-on-surface">Terbitkan Slip THR</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Terbitkan slip THR untuk transaksi terpilih yang memenuhi syarat.</p>
                </div>
                <form wire:submit="publishThrSlips" class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Pegawai terpilih</dt><dd data-testid="thr-slip-publication-preview-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($thrSlipPublicationPreview['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Dapat diterbitkan</dt><dd data-testid="thr-slip-publication-preview-eligible" class="mt-1 font-numeric-data text-title-lg text-emerald-800">{{ number_format((int) ($thrSlipPublicationPreview['eligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dilewati</dt><dd data-testid="thr-slip-publication-preview-ineligible" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($thrSlipPublicationPreview['ineligible_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>
                    @if (($thrSlipPublicationPreview['ineligible_rows'] ?? []) !== [])
                        <div class="max-h-44 overflow-y-auto rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-900" data-testid="thr-slip-publication-preview-reasons">
                            <p class="font-label-md">Alasan transaksi dilewati:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach (collect($thrSlipPublicationPreview['ineligible_rows'])->groupBy('reason') as $reason => $rows)
                                    <li wire:key="thr-slip-publication-reason-{{ $loop->index }}">{{ number_format($rows->count(), 0, ',', '.') }} — {{ $reason }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <p class="rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant" data-testid="thr-slip-publication-readonly-note">Publikasi tidak mengubah nominal, status transaksi, item, atau status pembayaran.</p>
                    @error('selectedThrTransactions')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancelThrSlipPublication" type="button" wire:click="closeThrSlipPublicationConfirmation" wire:loading.attr="disabled" wire:target="publishThrSlips" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="publishThrSlips" data-testid="confirm-thr-slip-publication" @disabled((int) ($thrSlipPublicationPreview['eligible_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="publishThrSlips" class="inline-flex items-center gap-2"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">send</span><span>Terbitkan Slip</span></span>
                            <span wire:loading wire:target="publishThrSlips" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="publishThrSlips">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($thrSlipPublicationResult !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="thr-slip-publication-result-title" x-data x-init="$nextTick(() => $refs.closeThrSlipPublicationResult.focus())" @keydown.escape.window="$wire.dismissThrSlipPublicationResult()">
            <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                    <h2 id="thr-slip-publication-result-title" class="text-headline-sm font-headline-sm text-on-surface">Penerbitan Slip THR Selesai</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">Ringkasan hasil publikasi transaksi THR terpilih.</p>
                </div>
                <div class="space-y-4 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Dipilih</dt><dd data-testid="thr-slip-publication-result-selected" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($thrSlipPublicationResult['selected_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-emerald-50 p-3"><dt class="text-label-sm text-on-surface-variant">Berhasil diterbitkan</dt><dd data-testid="thr-slip-publication-result-published" class="mt-1 font-numeric-data text-title-lg text-emerald-800">{{ number_format((int) ($thrSlipPublicationResult['published_count'] ?? 0), 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-error-container/30 p-3"><dt class="text-label-sm text-on-surface-variant">Gagal/Dilewati</dt><dd data-testid="thr-slip-publication-result-failed" class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format((int) ($thrSlipPublicationResult['failed_count'] ?? 0), 0, ',', '.') }}</dd></div>
                    </dl>
                    @if (($thrSlipPublicationResult['failed_rows'] ?? []) !== [])
                        <div class="rounded-lg border border-error/20 bg-error-container/30 px-4 py-3 text-body-sm text-on-error-container" data-testid="thr-slip-publication-result-reasons">
                            <p class="font-label-md">Alasan transaksi gagal/dilewati:</p>
                            <ul class="mt-2 space-y-1">
                                @foreach (collect($thrSlipPublicationResult['failed_rows'])->groupBy('reason') as $reason => $rows)
                                    <li wire:key="thr-slip-publication-result-reason-{{ $loop->index }}">{{ number_format($rows->count(), 0, ',', '.') }} — {{ $reason }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <div class="flex justify-end">
                        <button x-ref="closeThrSlipPublicationResult" type="button" wire:click="dismissThrSlipPublicationResult" data-testid="dismiss-thr-slip-publication-result" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isThrBankTransferExportOpen && $thrBankTransferExportPreview !== [])
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="thr-bank-transfer-export-title" x-data x-init="$nextTick(() => $refs.cancelThrBankTransferExport.focus())" @keydown.escape.window="$wire.closeThrBankTransferExport()">
            <div class="w-full max-w-2xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="border-b border-outline-variant px-5 py-4 sm:px-6">
                    <h2 id="thr-bank-transfer-export-title" class="text-headline-sm font-headline-sm text-on-surface">Export Transfer THR</h2>
                    <p class="mt-1 text-body-sm text-on-surface-variant">Unduh daftar Transfer dan Tunai dari transaksi THR terpilih.</p>
                </div>
                <form wire:submit="downloadThrBankTransferExport" class="space-y-4 p-5 sm:p-6">
                    <label class="text-label-sm text-on-surface-variant">FILTER PEMBAYARAN
                        <select wire:change="setThrBankTransferPaymentFilter($event.target.value)" data-testid="thr-bank-transfer-payment-filter" class="mt-1 w-full rounded-lg border-outline-variant bg-surface-container-lowest focus:border-primary focus:ring-primary">
                            @foreach ([
                                \App\Services\ThrBankTransferExportService::FILTER_UNPAID => 'Belum Dibayar',
                                \App\Services\ThrBankTransferExportService::FILTER_PAID => 'Sudah Dibayar',
                                \App\Services\ThrBankTransferExportService::FILTER_ALL => 'Semua',
                            ] as $value => $label)
                                <option value="{{ $value }}" @selected($thrBankTransferPaymentFilter === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Terpilih</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($thrBankTransferExportPreview['selected_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Akan diexport</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($thrBankTransferExportPreview['export_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Tidak eligible</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ number_format($thrBankTransferExportPreview['ineligible_count'] ?? 0, 0, ',', '.') }}</dd></div>
                        <div class="rounded-lg bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">Total nominal</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $this->formatMoney($thrBankTransferExportPreview['total_amount'] ?? '0.00') }}</dd></div>
                    </dl>
                    <div class="grid grid-cols-2 gap-3">
                        <div class="rounded-lg bg-secondary-container p-3 text-on-secondary-container"><dt class="text-label-sm">Belum Dibayar</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($thrBankTransferExportPreview['unpaid_count'] ?? 0, 0, ',', '.') }} — {{ $this->formatMoney($thrBankTransferExportPreview['unpaid_total'] ?? '0.00') }}</dd></div>
                        <div class="rounded-lg bg-primary-fixed p-3 text-on-primary-fixed"><dt class="text-label-sm">Sudah Dibayar</dt><dd class="mt-1 font-numeric-data text-title-lg">{{ number_format($thrBankTransferExportPreview['paid_count'] ?? 0, 0, ',', '.') }} — {{ $this->formatMoney($thrBankTransferExportPreview['paid_total'] ?? '0.00') }}</dd></div>
                    </div>
                    @if (($thrBankTransferExportPreview['ineligible_reasons'] ?? []) !== [])
                        <div class="max-h-40 overflow-y-auto rounded-lg border border-outline-variant p-3 text-body-sm">
                            <p class="font-label-lg text-on-surface">Transaksi tidak eligible</p>
                            <ul class="mt-2 space-y-1 text-on-surface-variant">
                                @foreach ($thrBankTransferExportPreview['ineligible_reasons'] as $reason)
                                    <li>{{ number_format($reason['count'], 0, ',', '.') }} — {{ $reason['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @error('exportTransfer')
                        <p class="text-body-sm text-error">{{ $message }}</p>
                    @enderror
                    <p class="text-body-sm text-on-surface-variant">Transfer menggunakan snapshot rekening finalisasi. Data transaksi dan status pembayaran tidak diubah.</p>
                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelThrBankTransferExport" type="button" wire:click="closeThrBankTransferExport" wire:loading.attr="disabled" wire:target="downloadThrBankTransferExport" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="downloadThrBankTransferExport" data-testid="download-thr-bank-transfer-export" @disabled(($thrBankTransferExportPreview['export_count'] ?? 0) === 0) class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 font-label-lg text-white disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="downloadThrBankTransferExport">Unduh Excel</span>
                            <span wire:loading wire:target="downloadThrBankTransferExport">Menyiapkan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
