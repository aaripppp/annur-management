<div class="space-y-4">
    @error('bank')
        <div class="flex flex-col gap-3 rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container sm:flex-row sm:items-center sm:justify-between">
            <p>{{ $message }}</p>
            <button type="button" wire:click="reloadPayrollPanel" class="shrink-0 rounded-lg border border-error/40 px-3 py-1.5 text-label-md">Muat Ulang</button>
        </div>
    @enderror

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
            <label for="employee-bank-name" class="mb-1 block text-label-md text-on-surface">Nama Bank</label>
            <input id="employee-bank-name" type="text" wire:model="bankName" maxlength="100" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
            @error('bankName')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="employee-bank-account-number" class="mb-1 block text-label-md text-on-surface">Nomor Rekening</label>
            <input id="employee-bank-account-number" type="text" wire:model="bankAccountNumber" maxlength="100" autocomplete="off" inputmode="numeric" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-primary focus:ring-primary">
            @error('bankAccountNumber')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label for="employee-bank-holder-name" class="mb-1 block text-label-md text-on-surface">Nama Pemilik Rekening</label>
            <input id="employee-bank-holder-name" type="text" wire:model="bankAccountHolderName" maxlength="255" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
            @error('bankAccountHolderName')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="flex items-center justify-between gap-4 rounded-xl border border-outline-variant px-4 py-3">
        <div>
            <p id="employee-bank-active-label" class="text-body-md text-on-surface">Status Aktif</p>
            <p class="mt-0.5 text-body-sm text-on-surface-variant">{{ $bankAccountExists ? 'Rekening tersimpan untuk pegawai ini.' : 'Rekening belum tersimpan untuk pegawai ini.' }}</p>
        </div>
        <label for="employee-bank-active" class="inline-flex shrink-0 cursor-pointer items-center">
            <input id="employee-bank-active" type="checkbox" wire:model="bankIsActive" aria-labelledby="employee-bank-active-label" class="peer sr-only">
            <span class="relative h-7 w-12 rounded-full bg-surface-container-highest transition-colors after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-white after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-5 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-primary"></span>
            <span class="sr-only">Status aktif rekening</span>
        </label>
    </div>

    <p class="text-body-sm text-on-surface-variant">Opsional. Satu pegawai hanya memiliki satu rekening. Nomor rekening disimpan terenkripsi dan ditampilkan tersamar pada daftar.</p>
</div>
