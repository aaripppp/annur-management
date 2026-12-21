<div class="max-w-7xl mx-auto">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-stack-lg">
        <div>
            <a href="{{ route('employees.index') }}" wire:navigate class="inline-flex items-center gap-1 text-label-md text-primary hover:underline mb-2">
                <span class="material-symbols-outlined text-[18px]">arrow_back</span>
                Master Data Pegawai
            </a>
            <h1 class="text-display-sm font-display-sm text-on-surface">Bulk Update Pegawai</h1>
            <p class="text-body-md text-on-surface-variant mt-1">Tinjau perubahan biodata pegawai existing melalui file Excel.</p>
        </div>
        <div class="flex items-center gap-2 text-label-md text-on-surface-variant">
            @foreach([1 => 'File', 2 => 'Preview', 3 => 'Selesai'] as $number => $label)
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-full {{ $step >= $number ? 'bg-primary text-on-primary' : 'bg-surface-container text-on-surface-variant' }}">{{ $number }}</span>
                <span class="hidden sm:inline {{ $step === $number ? 'text-on-surface font-semibold' : '' }}">{{ $label }}</span>
                @if(!$loop->last)<span class="w-5 h-px bg-outline-variant"></span>@endif
            @endforeach
        </div>
    </div>

    @if($step === 1)
        <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px] gap-6">
            <section class="bg-surface-container-lowest border border-outline-variant rounded-2xl overflow-hidden">
                <div class="px-6 py-4 border-b border-outline-variant">
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">Upload File Bulk Update</h2>
                    <p class="text-body-sm text-on-surface-variant mt-1">Gunakan file terbaru yang diunduh dari halaman ini.</p>
                </div>
                <div
                    class="p-6"
                    x-data="{ uploading: false, progress: 0 }"
                    x-on:livewire-upload-start="uploading = true; progress = 0"
                    x-on:livewire-upload-progress="progress = $event.detail.progress"
                    x-on:livewire-upload-finish="uploading = false; progress = 0"
                    x-on:livewire-upload-error="uploading = false; progress = 0"
                    x-on:livewire-upload-cancel="uploading = false; progress = 0"
                >
                    <label for="employee-bulk-update-file" class="block text-label-md font-label-md text-on-surface mb-1">File Excel <span class="text-error">*</span></label>
                    <input id="employee-bulk-update-file" type="file" wire:model="file" x-bind:disabled="uploading" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="block w-full text-body-sm text-on-surface-variant disabled:opacity-60 file:mr-4 file:py-2.5 file:px-4 file:rounded-lg file:border-0 file:bg-primary-fixed file:text-primary file:font-label-md hover:file:bg-primary-fixed/80">
                    <p class="text-body-sm text-on-surface-variant mt-2">Format .xlsx, maksimum 12 MB dan 2.000 data row.</p>
                    <div x-show="uploading" x-cloak class="mt-3" aria-live="polite">
                        <div class="flex items-center justify-between gap-3 text-body-sm text-on-surface-variant">
                            <span>Mengunggah file...</span>
                            <span x-text="`${progress}%`"></span>
                        </div>
                        <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-surface-container-high" role="progressbar" aria-label="Progres upload file" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="progress">
                            <div class="h-full rounded-full bg-primary transition-[width] duration-150" x-bind:style="`width: ${progress}%`"></div>
                        </div>
                    </div>
                    @error('file') <span class="text-error text-body-sm mt-2 block">{{ $message }}</span> @enderror
                </div>
                <div class="px-6 py-4 border-t border-outline-variant bg-surface flex justify-end">
                    <button type="button" wire:click="previewUpdate" wire:loading.attr="disabled" class="bg-primary hover:bg-primary/90 disabled:opacity-60 text-on-primary px-6 py-2.5 rounded-xl font-label-lg transition-colors shadow-sm">
                        <span wire:loading.remove wire:target="previewUpdate">Preview Perubahan</span>
                        <span wire:loading wire:target="previewUpdate">Memvalidasi...</span>
                    </button>
                </div>
            </section>

            <aside class="bg-surface-container-low border border-outline-variant rounded-2xl p-5 h-fit">
                <div class="w-10 h-10 rounded-xl bg-secondary-container text-on-secondary-container flex items-center justify-center mb-3">
                    <span class="material-symbols-outlined">download</span>
                </div>
                <h2 class="text-title-lg font-title-lg text-on-surface">File Data Pegawai</h2>
                <p class="text-body-sm text-on-surface-variant mt-2">File berisi pegawai existing beserta referensi unit dan kelompok aktif.</p>
                <button type="button" wire:click="downloadExport" wire:loading.attr="disabled" class="mt-4 w-full border border-primary text-primary hover:bg-primary-fixed px-4 py-2.5 rounded-xl font-label-lg transition-colors inline-flex items-center justify-center gap-2 disabled:opacity-60">
                    <span class="material-symbols-outlined text-[20px]">download</span>
                    <span wire:loading.remove wire:target="downloadExport">Download Data Pegawai</span>
                    <span wire:loading wire:target="downloadExport">Menyiapkan...</span>
                </button>
                <div class="mt-4 pt-4 border-t border-outline-variant text-body-sm text-on-surface-variant space-y-2">
                    <p class="flex items-start gap-2"><span class="material-symbols-outlined text-[18px] mt-0.5">edit</span> Boleh diedit: NIP, Nama, Jenis Kepegawaian, dan Jabatan.</p>
                    <p class="flex items-start gap-2"><span class="material-symbols-outlined text-[18px] mt-0.5">lock</span> ID, token, tanggal, status, unit, dan kelompok adalah readonly.</p>
                    <p class="flex items-start gap-2"><span class="material-symbols-outlined text-[18px] mt-0.5">edit_off</span> Sel kosong berarti mempertahankan data lama.</p>
                    <p class="flex items-start gap-2"><span class="material-symbols-outlined text-[18px] mt-0.5">groups</span> Unit dan kelompok absensi hanya untuk referensi.</p>
                </div>
            </aside>
        </div>
    @elseif($step === 2)
        <section class="bg-surface-container-lowest border border-outline-variant rounded-2xl overflow-hidden">
            <div class="px-6 py-4 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">Preview Bulk Update Pegawai</h2>
                    <p class="text-body-sm text-on-surface-variant mt-1">Status akan divalidasi ulang saat konfirmasi. Hanya row Ready terbaru yang diperbarui.</p>
                </div>
                <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-surface-container-high text-on-surface-variant text-label-md font-label-md">
                    <span class="material-symbols-outlined text-[18px]">visibility</span>
                    Menunggu Konfirmasi
                </span>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 px-6 py-4">
                @foreach([
                    ['value' => $preview['summary']['total'], 'label' => 'Total Rows', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $preview['summary']['ready'], 'label' => 'Ready', 'class' => 'bg-primary-fixed text-on-primary-fixed'],
                    ['value' => $preview['summary']['unchanged'], 'label' => 'Unchanged', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $preview['summary']['blocked'], 'label' => 'Blocked', 'class' => 'bg-error-container text-on-error-container'],
                ] as $card)
                    <div class="border border-outline-variant rounded-xl px-3.5 py-3 flex items-center gap-3">
                        <div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $card['class'] }}">
                            <span class="material-symbols-outlined text-[18px]">table_rows</span>
                        </div>
                        <div>
                            <p class="text-title-lg font-title-lg text-on-surface font-numeric-data leading-none">{{ $card['value'] }}</p>
                            <p class="text-body-sm text-on-surface-variant mt-1">{{ $card['label'] }}</p>
                        </div>
                    </div>
                @endforeach
            </div>

            @if($preview['summary']['blocked'] > 0)
                <div class="mx-6 mb-4 border border-error/30 rounded-xl overflow-hidden">
                    <div class="px-4 py-3 bg-error-container/40 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div>
                            <h3 class="text-title-md font-title-md text-on-surface">Daftar Kesalahan Excel</h3>
                            <p class="text-body-sm text-on-surface-variant mt-0.5">Menampilkan {{ $preview['shown_error_rows'] }} dari {{ $preview['summary']['blocked'] }} baris bermasalah.</p>
                        </div>
                        <button type="button" wire:click="downloadErrorReport" wire:loading.attr="disabled" class="w-full sm:w-auto border border-error text-error hover:bg-error-container px-4 py-2 rounded-lg font-label-md transition-colors disabled:opacity-60">
                            <span wire:loading.remove wire:target="downloadErrorReport">Unduh Semua Kesalahan</span>
                            <span wire:loading wire:target="downloadErrorReport">Menyiapkan...</span>
                        </button>
                    </div>
                    <div class="overflow-auto max-h-72">
                        <table class="w-full min-w-[850px] text-left">
                            <thead class="sticky top-0 bg-surface-container-low text-label-sm uppercase text-on-surface-variant">
                                <tr><th class="px-4 py-2.5">Baris</th><th class="px-4 py-2.5">ID Sistem</th><th class="px-4 py-2.5">NIP</th><th class="px-4 py-2.5">Nama</th><th class="px-4 py-2.5">Alasan</th></tr>
                            </thead>
                            <tbody class="divide-y divide-outline-variant">
                                @foreach($preview['error_rows'] as $errorRow)
                                    <tr>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['row_number'] }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['id_sistem'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['employee_number'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['name'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm text-error">{{ implode(' • ', $errorRow['errors']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if($preview['are_error_rows_truncated'])
                        <p class="px-4 py-2.5 bg-surface-container-low text-body-sm text-on-surface-variant">Unduh laporan untuk melihat seluruh kesalahan.</p>
                    @endif
                </div>
            @endif

            @if($preview['is_truncated'])
                <div class="mx-6 mb-4 rounded-xl bg-surface-container-high px-4 py-3 text-body-sm text-on-surface-variant">
                    Menampilkan {{ $preview['shown_rows'] }} dari {{ $preview['summary']['total'] }} row. Ringkasan menghitung seluruh file.
                </div>
            @endif

            @error('report') <div class="mx-6 mb-4 rounded-xl bg-error-container text-on-error-container px-4 py-3 text-body-sm">{{ $message }}</div> @enderror
            @error('update') <div class="mx-6 mb-4 rounded-xl bg-error-container text-on-error-container px-4 py-3 text-body-sm">{{ $message }}</div> @enderror

            <div class="mx-6 mb-6 border border-outline-variant rounded-xl overflow-auto max-h-[58vh]">
                <table class="w-full min-w-[1250px] text-left border-collapse">
                    <thead class="sticky top-0 z-10 bg-surface-container-low">
                        <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                            <th class="px-4 py-3">Baris</th>
                            <th class="px-4 py-3">ID Sistem</th>
                            <th class="px-4 py-3">NIP</th>
                            <th class="px-4 py-3">Nama</th>
                            <th class="px-4 py-3 min-w-[380px]">Perubahan</th>
                            <th class="px-4 py-3 min-w-[260px]">Status / Alasan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant">
                        @foreach($preview['rows'] as $row)
                            <tr class="{{ $row['status'] === 'blocked' ? 'bg-error-container/10' : '' }}">
                                <td class="px-4 py-3 text-body-sm text-on-surface-variant">{{ $row['row_number'] }}</td>
                                <td class="px-4 py-3 text-body-md font-label-md text-on-surface">{{ $row['id_sistem'] ?: '—' }}</td>
                                <td class="px-4 py-3 text-body-md text-on-surface">{{ $row['employee_number'] ?: '—' }}</td>
                                <td class="px-4 py-3 text-body-md text-on-surface">{{ $row['name'] ?: '—' }}</td>
                                <td class="px-4 py-3">
                                    @if($row['changes'] === [])
                                        <span class="text-body-sm text-on-surface-variant">—</span>
                                    @else
                                        <ul class="space-y-1.5">
                                            @foreach($row['changes'] as $change)
                                                <li class="text-body-sm">
                                                    <span class="text-on-surface-variant">{{ $change['label'] }}:</span>
                                                    <span class="line-through text-on-surface-variant/70">{{ $change['old_display'] }}</span>
                                                    <span class="material-symbols-outlined text-[14px] align-middle">arrow_forward</span>
                                                    <span class="font-label-md text-on-surface">{{ $change['new_display'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                        @if($row['account_sync_planned'])
                                            <p class="mt-2 text-body-sm text-on-surface-variant">Akun terhubung akan memerlukan sinkronisasi identitas pada tahap apply I.5.</p>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-4 py-3 align-top">
                                    <span class="inline-flex px-2 py-0.5 rounded-full text-label-sm {{ match($row['status']) {
                                        'ready' => 'bg-primary-container text-on-primary-container',
                                        'unchanged' => 'bg-surface-container-high text-on-surface-variant',
                                        default => 'bg-error-container text-on-error-container',
                                    } }}">{{ $row['status_label'] }}</span>
                                    @if($row['errors'] !== [])
                                        <ul class="mt-1 text-body-sm text-error list-disc list-inside">
                                            @foreach($row['errors'] as $error)<li>{{ $error }}</li>@endforeach
                                        </ul>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="px-6 py-4 border-t border-outline-variant bg-surface flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="text-body-sm text-on-surface-variant">
                    <p class="font-label-md text-on-surface">Data pegawai belum diperbarui.</p>
                    <p>Blocked dan Unchanged akan dilewati. Seluruh Ready diproses dalam satu transaksi.</p>
                </div>
                <div class="flex flex-col-reverse sm:flex-row gap-2 w-full sm:w-auto">
                    <button type="button" wire:click="backToUpload" wire:loading.attr="disabled" class="w-full sm:w-auto px-5 py-2.5 border border-primary text-primary font-label-lg hover:bg-primary-fixed rounded-xl disabled:opacity-50">Ganti File</button>
                    <button type="button" wire:click="confirmUpdate" wire:loading.attr="disabled" @disabled($preview['summary']['ready'] === 0) class="w-full sm:w-auto px-6 py-2.5 bg-primary text-on-primary font-label-lg hover:bg-primary/90 rounded-xl shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">
                        <span wire:loading.remove wire:target="confirmUpdate">Konfirmasi Update {{ $preview['summary']['ready'] }} Pegawai</span>
                        <span wire:loading wire:target="confirmUpdate">Memproses...</span>
                    </button>
                </div>
            </div>
        </section>
    @else
        <section class="bg-surface-container-lowest border border-outline-variant rounded-2xl overflow-hidden max-w-5xl mx-auto">
            <div class="px-6 py-6 text-center border-b border-outline-variant">
                <div class="w-16 h-16 rounded-full bg-secondary-container text-on-secondary-container flex items-center justify-center mx-auto">
                    <span class="material-symbols-outlined text-[34px]">check_circle</span>
                </div>
                <h2 class="text-headline-md font-headline-md text-on-surface mt-4">Bulk Update Selesai</h2>
                <p class="text-body-md text-on-surface-variant mt-2">
                    {{ $result['updated'] }} pegawai diperbarui, {{ $result['unchanged'] }} tanpa perubahan, dan {{ $result['blocked'] }} diblokir.
                </p>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 p-6">
                @foreach([
                    ['value' => $result['total'], 'label' => 'Total Rows', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $result['updated'], 'label' => 'Updated', 'class' => 'bg-primary-fixed text-on-primary-fixed'],
                    ['value' => $result['unchanged'], 'label' => 'Unchanged', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $result['blocked'], 'label' => 'Blocked', 'class' => 'bg-error-container text-on-error-container'],
                ] as $card)
                    <div class="border border-outline-variant rounded-xl px-3.5 py-3 flex items-center gap-3">
                        <div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $card['class'] }}">
                            <span class="material-symbols-outlined text-[18px]">table_rows</span>
                        </div>
                        <div>
                            <p class="text-title-lg font-title-lg text-on-surface font-numeric-data leading-none">{{ $card['value'] }}</p>
                            <p class="text-body-sm text-on-surface-variant mt-1">{{ $card['label'] }}</p>
                        </div>
                    </div>
                @endforeach
            </div>

            @if($result['blocked'] > 0)
                <div class="mx-6 mb-6 border border-error/30 rounded-xl overflow-hidden">
                    <div class="px-4 py-3 bg-error-container/40 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div>
                            <h3 class="text-title-md font-title-md text-on-surface">Row yang Diblokir</h3>
                            <p class="text-body-sm text-on-surface-variant mt-0.5">Menampilkan {{ $result['shown_blocked_rows'] }} dari {{ $result['blocked'] }} row.</p>
                        </div>
                        @if($result['report_available'])
                            <button type="button" wire:click="downloadErrorReport" wire:loading.attr="disabled" class="border border-error text-error hover:bg-error-container px-4 py-2 rounded-lg font-label-md disabled:opacity-60">
                                Unduh Semua Kesalahan
                            </button>
                        @endif
                    </div>
                    <div class="overflow-auto max-h-72">
                        <table class="w-full min-w-[850px] text-left">
                            <thead class="sticky top-0 bg-surface-container-low text-label-sm uppercase text-on-surface-variant">
                                <tr><th class="px-4 py-2.5">Baris</th><th class="px-4 py-2.5">ID Sistem</th><th class="px-4 py-2.5">NIP</th><th class="px-4 py-2.5">Nama</th><th class="px-4 py-2.5">Alasan</th></tr>
                            </thead>
                            <tbody class="divide-y divide-outline-variant">
                                @foreach($result['blocked_rows'] as $errorRow)
                                    <tr>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['row_number'] }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['id_sistem'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['employee_number'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm">{{ $errorRow['name'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm text-error">{{ implode(' • ', $errorRow['errors']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if(!$result['report_available'])
                        <p class="px-4 py-2.5 bg-surface-container-low text-body-sm text-on-surface-variant">Laporan lengkap tidak tersedia, tetapi hasil update database sudah selesai.</p>
                    @endif
                </div>
            @endif

            @error('report') <div class="mx-6 mb-4 rounded-xl bg-error-container text-on-error-container px-4 py-3 text-body-sm">{{ $message }}</div> @enderror
            @error('update') <div class="mx-6 mb-4 rounded-xl bg-error-container text-on-error-container px-4 py-3 text-body-sm">{{ $message }}</div> @enderror

            <div class="px-6 py-4 border-t border-outline-variant bg-surface flex flex-col-reverse sm:flex-row sm:justify-center gap-3">
                <button type="button" wire:click="backToUpload" class="px-5 py-2.5 border border-primary text-primary font-label-lg hover:bg-primary-fixed rounded-xl">Bulk Update Lagi</button>
                <a href="{{ route('employees.index') }}" wire:navigate class="inline-flex items-center justify-center px-6 py-2.5 bg-primary text-on-primary font-label-lg hover:bg-primary/90 rounded-xl">Kembali ke Master Pegawai</a>
            </div>
        </section>
    @endif
</div>
