<div>
    @if ($isModal)
    <div class="fixed inset-0 z-[90] flex items-center justify-center overflow-hidden bg-inverse-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="payroll-fix-modal-title" data-testid="payroll-fix-modal" x-data @keydown.escape.window="$dispatch('payroll-fix-closed')">
        <div class="flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-[22px] border border-outline-variant bg-surface-container-lowest shadow-2xl">
            <header class="flex shrink-0 items-center justify-between gap-4 border-b border-outline-variant bg-surface-container-lowest px-5 py-4 sm:px-6">
                <h1 id="payroll-fix-modal-title" class="text-headline-sm font-bold text-on-surface">Fix Gaji</h1>
                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <span class="inline-flex rounded-full px-3 py-1 text-label-sm {{ $payroll->status === \App\Enums\PayrollStatus::Draft ? 'bg-surface-container-high text-on-surface-variant' : 'bg-primary-fixed text-on-primary-fixed' }}">
                            {{ $payroll->status === \App\Enums\PayrollStatus::Draft ? 'Draft' : 'Final' }}
                        </span>
                        <span class="inline-flex rounded-full px-3 py-1 text-label-sm {{ $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">
                            {{ $payroll->payment_status === \App\Enums\PayrollPaymentStatus::Paid ? 'Sudah Dibayar' : 'Belum Dibayar' }}
                        </span>
                    </div>
                    <button x-ref="close" type="button" wire:click="$dispatch('payroll-fix-closed')" x-init="$nextTick(() => $el.focus())" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-surface-container-high hover:text-on-surface" aria-label="Tutup modal Fix Gaji">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>
            </header>

            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4 sm:px-6">
                @include('livewire.payroll.partials.payroll-fix-body')
            </div>

            <footer class="shrink-0 border-t border-outline-variant bg-surface-container-lowest px-4 py-4 sm:px-6">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div class="flex flex-1 flex-col sm:flex-row sm:items-center">
                        <div class="py-1 sm:min-w-44 sm:pr-5">
                            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Pendapatan</p>
                            <p class="mt-0.5 font-numeric-data text-title-md font-bold text-on-surface" data-testid="payroll-fix-total-earnings">{{ $summaryLabels['earnings'] }}</p>
                        </div>
                        <div class="border-t border-outline-variant py-2 sm:min-w-44 sm:border-l sm:border-t-0 sm:px-5 sm:py-1">
                            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Potongan</p>
                            <p class="mt-0.5 font-numeric-data text-title-md font-bold text-on-surface" data-testid="payroll-fix-total-deductions">{{ $summaryLabels['deductions'] }}</p>
                        </div>
                        <div class="border-t border-outline-variant py-2 sm:min-w-44 sm:border-l sm:border-t-0 sm:px-5 sm:py-1">
                            <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Gaji Bersih</p>
                            <p class="mt-0.5 font-numeric-data text-title-md font-bold text-on-surface" data-testid="payroll-fix-net-amount">{{ $summaryLabels['net'] }}</p>
                        </div>
                    </div>
                    <div class="flex shrink-0 flex-col-reverse gap-2 sm:flex-row">
                        <button type="button" wire:click="$dispatch('payroll-fix-closed')" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low">Tutup</button>
                        @if ($isEditable)
                            <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-testid="save-payroll-fix" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                                <span wire:loading.remove wire:target="save" class="material-symbols-outlined text-[20px]" aria-hidden="true">save</span>
                                <span wire:loading wire:target="save" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                                <span wire:loading.remove wire:target="save">Simpan Perubahan</span>
                                <span wire:loading wire:target="save">Menyimpan...</span>
                            </button>
                        @endif
                    </div>
                </div>
            </footer>

        </div>

        @include('livewire.payroll.partials.payroll-fix-sync-confirmation')
    </div>
    @else
    <div class="space-y-6" data-testid="payroll-fix-page">
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
            <div>
                <h1 class="text-display-sm font-display-sm text-on-surface">Fix Gaji</h1>
                <p class="mt-1 text-body-md text-on-surface-variant">Koreksi komponen transaksi penggajian pada periode terpilih.</p>
            </div>
            <a href="{{ route('monthly-payroll.index') }}" data-testid="back-to-monthly-payroll" class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">arrow_back</span>
                <span>Kembali</span>
            </a>
        </div>

        @include('livewire.payroll.partials.payroll-fix-body')

        <section class="grid grid-cols-1 gap-4 sm:grid-cols-3" aria-label="Ringkasan fix gaji">
            <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Pendapatan</p>
                <p class="mt-2 font-numeric-data text-headline-sm text-on-surface" data-testid="payroll-fix-total-earnings">{{ $summaryLabels['earnings'] }}</p>
            </article>
            <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Total Potongan</p>
                <p class="mt-2 font-numeric-data text-headline-sm text-on-surface" data-testid="payroll-fix-total-deductions">{{ $summaryLabels['deductions'] }}</p>
            </article>
            <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Gaji Bersih</p>
                <p class="mt-2 font-numeric-data text-headline-sm font-semibold text-on-surface" data-testid="payroll-fix-net-amount">{{ $summaryLabels['net'] }}</p>
            </article>
        </section>

        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <a href="{{ route('monthly-payroll.index') }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low">Kembali</a>
            @if ($isEditable)
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-testid="save-payroll-fix" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                    <span wire:loading.remove wire:target="save" class="material-symbols-outlined text-[20px]" aria-hidden="true">save</span>
                    <span wire:loading wire:target="save" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                    <span wire:loading.remove wire:target="save">Simpan Perubahan</span>
                    <span wire:loading wire:target="save">Menyimpan...</span>
                </button>
            @endif
        </div>

        @include('livewire.payroll.partials.payroll-fix-sync-confirmation')
    </div>
    @endif
</div>
