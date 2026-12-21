<div class="max-w-7xl mx-auto">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-stack-lg">
        <div>
            <a href="{{ route('employees.index') }}" wire:navigate class="inline-flex items-center gap-1 text-label-md text-primary hover:underline mb-2">
                <span class="material-symbols-outlined text-[18px]">arrow_back</span>
                Master Data Pegawai
            </a>
            <h1 class="text-display-sm font-display-sm text-on-surface">Import &amp; Update Pegawai</h1>
            <p class="text-body-md text-on-surface-variant mt-1">Validasi pegawai baru dan existing, tinjau perubahan, lalu simpan seluruh data sekaligus.</p>
        </div>
        <div class="flex items-center gap-2 text-label-md text-on-surface-variant">
            @foreach([1 => 'Upload', 2 => 'Preview', 3 => 'Selesai'] as $number => $label)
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
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">Upload File Excel</h2>
                    <p class="text-body-sm text-on-surface-variant mt-1">Gunakan template terpadu 29 kolom. Format lama 9 kolom tetap didukung.</p>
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
                    <label for="employee-import-file" class="block text-label-md font-label-md text-on-surface mb-1">File Excel <span class="text-error">*</span></label>
                    <input id="employee-import-file" type="file" wire:model="file" x-bind:disabled="uploading" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="block w-full text-body-sm text-on-surface-variant disabled:opacity-60 file:mr-4 file:py-2.5 file:px-4 file:rounded-lg file:border-0 file:bg-primary-fixed file:text-primary file:font-label-md hover:file:bg-primary-fixed/80">
                    <p class="text-body-sm text-on-surface-variant mt-2">Format .xlsx, maksimum 12 MB dan 2.000 data row. Baris kosong diabaikan.</p>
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
                    <button type="button" wire:click="previewImport" wire:loading.attr="disabled" class="bg-primary hover:bg-primary/90 disabled:opacity-60 text-on-primary px-6 py-2.5 rounded-xl font-label-lg transition-colors shadow-sm">
                        <span wire:loading.remove wire:target="previewImport">Validasi &amp; Preview</span>
                        <span wire:loading wire:target="previewImport">Memvalidasi...</span>
                    </button>
                </div>
            </section>

            <aside class="bg-surface-container-low border border-outline-variant rounded-2xl p-5 h-fit">
                <div class="w-10 h-10 rounded-xl bg-secondary-container text-on-secondary-container flex items-center justify-center mb-3">
                    <span class="material-symbols-outlined">description</span>
                </div>
                <h2 class="text-title-lg font-title-lg text-on-surface">Template Excel</h2>
                <p class="text-body-sm text-on-surface-variant mt-2">Pilih template terpadu sesuai kebutuhan. Keduanya memiliki struktur 29 kolom yang sama.</p>

                <div class="mt-4 space-y-3">
                    <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-3.5">
                        <p class="text-label-lg font-label-lg text-on-surface">Template Kosong</p>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Untuk menambahkan pegawai baru.</p>
                        <button type="button" wire:click="downloadEmptyTemplate" wire:loading.attr="disabled" class="mt-3 w-full whitespace-nowrap rounded-lg border border-primary px-3 py-2 text-label-md font-label-md text-primary transition-colors hover:bg-primary-fixed disabled:opacity-60 inline-flex items-center justify-center gap-2">
                            <span class="material-symbols-outlined text-[19px]">download</span>
                            <span wire:loading.remove wire:target="downloadEmptyTemplate">Unduh Template Kosong</span>
                            <span wire:loading wire:target="downloadEmptyTemplate">Menyiapkan...</span>
                        </button>
                    </div>

                    <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-3.5">
                        <p class="text-label-lg font-label-lg text-on-surface">Template Isi Data</p>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Untuk melengkapi data pegawai existing.</p>
                        <label for="template-unit-filter" class="mt-3 block text-label-sm text-on-surface-variant">FILTER UNIT UTAMA</label>
                        <select id="template-unit-filter" wire:model="templateUnitFilter" class="mt-1 w-full rounded-lg border-outline-variant text-body-sm focus:border-primary focus:ring-primary">
                            <option value="">Semua Unit</option>
                            @foreach ($templateSchoolUnits as $unit)
                                <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}{{ $unit->is_active ? '' : ' (Nonaktif)' }}</option>
                            @endforeach
                        </select>
                        @error('templateUnitFilter') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        <button type="button" wire:click="downloadFilledTemplate" wire:loading.attr="disabled" class="mt-3 w-full whitespace-nowrap rounded-lg bg-primary px-3 py-2 text-label-md font-label-md text-on-primary transition-colors hover:bg-primary/90 disabled:opacity-60 inline-flex items-center justify-center gap-2">
                            <span class="material-symbols-outlined text-[19px]">table_view</span>
                            <span wire:loading.remove wire:target="downloadFilledTemplate">Unduh Template Isi Data</span>
                            <span wire:loading wire:target="downloadFilledTemplate">Menyiapkan...</span>
                        </button>
                    </div>
                </div>

                <div class="mt-4 pt-4 border-t border-outline-variant text-body-sm text-on-surface-variant space-y-1">
                    <p>NIP, NIK, nomor telepon, dan nomor rekening disimpan sebagai teks.</p>
                    <p>Tanggal ditampilkan dalam format DD/MM/YYYY.</p>
                    <p>Tidak ada password atau email login internal dalam template.</p>
                </div>
            </aside>
        </div>
    @elseif($step === 2)
        <section class="bg-surface-container-lowest border border-outline-variant rounded-2xl overflow-hidden">
            <div class="px-6 py-4 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">Preview Import Pegawai</h2>
                    <p class="text-body-sm text-on-surface-variant mt-1">Data belum disimpan. File akan divalidasi ulang saat konfirmasi.</p>
                </div>
                @if($preview['has_errors'])
                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-error-container text-on-error-container text-label-md font-label-md">
                        <span class="material-symbols-outlined text-[18px]">error</span>
                        Seluruh file belum layak di-import
                    </span>
                @else
                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-secondary-container text-on-secondary-container text-label-md font-label-md">
                        <span class="material-symbols-outlined text-[18px]">check_circle</span>
                        Semua data siap
                    </span>
                @endif
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 px-6 py-4">
                @foreach([
                    ['value' => $preview['summary']['total'], 'label' => 'Total Data', 'icon' => 'table_rows', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $preview['summary']['create'], 'label' => 'Pegawai Baru', 'icon' => 'person_add', 'class' => 'bg-secondary-container text-on-secondary-container'],
                    ['value' => $preview['summary']['update'], 'label' => 'Update Data', 'icon' => 'edit', 'class' => 'bg-primary-fixed text-on-primary-fixed'],
                    ['value' => $preview['summary']['unchanged'], 'label' => 'Tidak Berubah', 'icon' => 'check', 'class' => 'bg-surface-container-high text-on-surface-variant'],
                    ['value' => $preview['summary']['error'], 'label' => 'Error', 'icon' => 'error', 'class' => 'bg-error-container text-on-error-container'],
                ] as $card)
                    <div class="bg-surface-container-lowest border border-outline-variant rounded-xl px-3.5 py-3 flex items-center gap-3">
                        <div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $card['class'] }}">
                            <span class="material-symbols-outlined text-[18px]">{{ $card['icon'] }}</span>
                        </div>
                        <div>
                            <p class="text-title-lg font-title-lg text-on-surface font-numeric-data leading-none">{{ $card['value'] }}</p>
                            <p class="text-body-sm text-on-surface-variant mt-1">{{ $card['label'] }}</p>
                        </div>
                    </div>
                @endforeach
            </div>

            @if($preview['has_errors'])
                <div class="mx-6 mb-4 border border-error/30 rounded-xl overflow-hidden">
                    <div class="px-4 py-3 bg-error-container/40 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div>
                            <h3 class="text-title-md font-title-md text-on-surface">Daftar Kesalahan Excel</h3>
                            <p class="text-body-sm text-on-surface-variant mt-0.5">
                                Menampilkan {{ $preview['shown_error_rows'] }} dari {{ $preview['summary']['error'] }} baris bermasalah.
                            </p>
                        </div>
                        <button type="button" wire:click="downloadErrorReport" wire:loading.attr="disabled" class="w-full sm:w-auto border border-error text-error hover:bg-error-container px-4 py-2 rounded-lg font-label-md transition-colors disabled:opacity-60 inline-flex items-center justify-center gap-2">
                            <span class="material-symbols-outlined text-[18px]">download</span>
                            <span wire:loading.remove wire:target="downloadErrorReport">Unduh Semua Kesalahan</span>
                            <span wire:loading wire:target="downloadErrorReport">Menyiapkan...</span>
                        </button>
                    </div>
                    <div class="overflow-auto max-h-72">
                        <table class="w-full min-w-[760px] text-left border-collapse">
                            <thead class="sticky top-0 bg-surface-container-low">
                                <tr class="text-label-sm text-on-surface-variant uppercase tracking-wider">
                                    <th class="px-4 py-2.5">Baris Excel</th>
                                    <th class="px-4 py-2.5">NIP</th>
                                    <th class="px-4 py-2.5">Nama</th>
                                    <th class="px-4 py-2.5">Alasan Error</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-outline-variant">
                                @foreach($preview['error_rows'] as $errorRow)
                                    <tr>
                                        <td class="px-4 py-2.5 text-body-sm text-on-surface-variant">{{ $errorRow['row_number'] }}</td>
                                        <td class="px-4 py-2.5 text-body-sm font-label-md text-on-surface">{{ $errorRow['employee_number'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm text-on-surface">{{ $errorRow['name'] ?: '—' }}</td>
                                        <td class="px-4 py-2.5 text-body-sm text-error">{{ implode(' • ', $errorRow['errors']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if($preview['are_error_rows_truncated'])
                        <p class="px-4 py-2.5 bg-surface-container-low text-body-sm text-on-surface-variant">
                            Unduh laporan untuk melihat seluruh {{ $preview['summary']['error'] }} kesalahan.
                        </p>
                    @endif
                </div>
            @endif

            @if($preview['is_truncated'])
                <div class="mx-6 mb-4 rounded-xl bg-surface-container-high px-4 py-3 text-body-sm text-on-surface-variant">
                    Menampilkan {{ $preview['shown_rows'] }} dari {{ $preview['summary']['total'] }} baris untuk menjaga payload preview tetap aman. Ringkasan menghitung seluruh baris.
                </div>
            @endif

            <div class="mx-6 mb-6 border border-outline-variant rounded-xl overflow-auto max-h-[58vh]">
                <table class="w-full min-w-[1100px] text-left border-collapse">
                    <thead class="sticky top-0 z-10 bg-surface-container-low">
                        <tr class="text-label-sm font-label-sm text-on-surface-variant uppercase tracking-wider">
                            <th class="px-4 py-3">No.</th>
                            <th class="px-4 py-3">Baris Excel</th>
                            <th class="px-4 py-3">NIP</th>
                            <th class="px-4 py-3">Nama Pegawai</th>
                            <th class="px-4 py-3">Unit Utama</th>
                            <th class="px-4 py-3">Kelompok Absensi</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3 min-w-[320px]">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant">
                        @foreach($preview['rows'] as $row)
                            <tr class="{{ $row['status'] === 'error' ? 'bg-error-container/10' : '' }}">
                                <td class="px-4 py-3 text-body-sm text-on-surface-variant">{{ $loop->iteration }}</td>
                                <td class="px-4 py-3 text-body-sm text-on-surface-variant">{{ $row['row_number'] }}</td>
                                <td class="px-4 py-3 text-body-md font-label-md text-on-surface whitespace-nowrap">{{ $row['employee_number'] ?: '-' }}</td>
                                <td class="px-4 py-3 text-body-md text-on-surface">{{ $row['name'] ?: '-' }}</td>
                                <td class="px-4 py-3 text-body-md text-on-surface">{{ $row['primary_unit_label'] ?: '—' }}</td>
                                <td class="px-4 py-3 text-body-md text-on-surface">{{ $row['attendance_group_label'] ?: '—' }}</td>
                                <td class="px-4 py-3 align-top">
                                    <span @class([
                                        'inline-flex whitespace-nowrap px-2 py-0.5 rounded-full text-label-sm font-label-sm',
                                        'bg-secondary-container text-on-secondary-container' => $row['status'] === 'new',
                                        'bg-primary-fixed text-on-primary-fixed' => $row['status'] === 'update',
                                        'bg-surface-container-high text-on-surface-variant' => $row['status'] === 'unchanged',
                                        'bg-error-container text-on-error-container' => $row['status'] === 'error',
                                    ])>
                                        {{ $row['status_label'] }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 align-top text-body-sm">
                                    @if($row['status'] === 'update')
                                        <span class="text-on-surface">{{ implode(', ', $row['change_labels']) }}</span>
                                    @elseif($row['status'] === 'error')
                                        <ul class="space-y-0.5 text-error list-disc list-inside">
                                            @foreach($row['errors'] as $error)
                                                <li>{{ $error }}</li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <span class="text-on-surface-variant">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @error('import')
                <div class="mx-6 mb-4 rounded-xl bg-error-container text-on-error-container px-4 py-3 text-body-sm">{{ $message }}</div>
            @enderror

            <div class="px-6 py-4 border-t border-outline-variant bg-surface flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="text-body-sm text-on-surface-variant">
                    <p>Semua data disimpan sekaligus. Jika ada yang gagal, tidak ada data yang tersimpan.</p>
                    <p>Akun login otomatis dibuat tanpa menampilkan password.</p>
                </div>
                <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-3 shrink-0 w-full sm:w-auto">
                    <button type="button" wire:click="backToUpload" wire:loading.attr="disabled" class="w-full sm:w-auto px-5 py-2.5 text-primary border border-primary font-label-lg hover:bg-primary-fixed rounded-xl transition-colors">Ganti File</button>
                    <button type="button" wire:click="openConfirmation" wire:loading.attr="disabled" @disabled($preview['has_errors'] || $preview['summary']['total'] === 0) class="w-full sm:w-auto bg-primary hover:bg-primary/90 disabled:opacity-50 disabled:cursor-not-allowed text-on-primary px-6 py-2.5 rounded-xl font-label-lg transition-colors shadow-sm">
                        Konfirmasi Import
                    </button>
                </div>
            </div>
        </section>
    @else
        <section class="bg-surface-container-lowest border border-outline-variant rounded-2xl p-8 text-center max-w-3xl mx-auto">
            <div class="w-16 h-16 rounded-full bg-secondary-container text-on-secondary-container flex items-center justify-center mx-auto">
                <span class="material-symbols-outlined text-[34px]">check_circle</span>
            </div>
            <h2 class="text-headline-md font-headline-md text-on-surface mt-4">Import Pegawai Berhasil</h2>
            <p class="text-body-md text-on-surface-variant mt-2">Seluruh data telah disimpan dalam satu transaksi.</p>

            <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mt-6 text-left">
                @foreach([
                    ['value' => $result['created'], 'label' => 'Pegawai baru'],
                    ['value' => $result['updated'], 'label' => 'Data diperbarui'],
                    ['value' => $result['unchanged'], 'label' => 'Tidak berubah'],
                    ['value' => $result['accounts'], 'label' => 'Akun dibuat'],
                    ['value' => $result['bank_accounts'], 'label' => 'Rekening disimpan'],
                ] as $item)
                    <div class="bg-primary-container rounded-xl p-4">
                        <p class="text-headline-sm font-headline-sm text-on-primary-container">{{ $item['value'] }}</p>
                        <p class="text-body-sm text-on-primary-container">{{ $item['label'] }}</p>
                    </div>
                @endforeach
            </div>

            <a href="{{ route('employees.index') }}" wire:navigate class="mt-6 inline-flex items-center justify-center bg-primary hover:bg-primary/90 text-on-primary px-6 py-2.5 rounded-xl font-label-lg transition-colors">
                Kembali ke Master Pegawai
            </a>
        </section>
    @endif

    @if($step === 2 && $isConfirmationOpen)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4" wire:click.self="closeConfirmation">
            <section role="dialog" aria-modal="true" aria-labelledby="employee-import-confirmation-title" class="w-full max-w-lg rounded-2xl border border-outline-variant bg-surface-container-lowest p-6 shadow-xl">
                <h2 id="employee-import-confirmation-title" class="text-headline-sm font-headline-sm text-on-surface">Konfirmasi Import Pegawai</h2>
                <p class="mt-2 text-body-md text-on-surface-variant">Seluruh perubahan akan disimpan dalam satu transaksi. Pastikan ringkasan berikut sudah benar.</p>
                <dl class="mt-4 grid grid-cols-3 gap-3">
                    <div class="rounded-xl bg-secondary-container p-3"><dt class="text-body-sm text-on-secondary-container">Baru</dt><dd class="mt-1 text-title-lg font-title-lg text-on-secondary-container">{{ $preview['summary']['create'] }}</dd></div>
                    <div class="rounded-xl bg-primary-fixed p-3"><dt class="text-body-sm text-on-primary-fixed">Update</dt><dd class="mt-1 text-title-lg font-title-lg text-on-primary-fixed">{{ $preview['summary']['update'] }}</dd></div>
                    <div class="rounded-xl bg-surface-container-high p-3"><dt class="text-body-sm text-on-surface-variant">Tetap</dt><dd class="mt-1 text-title-lg font-title-lg text-on-surface">{{ $preview['summary']['unchanged'] }}</dd></div>
                </dl>
                <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <button type="button" wire:click="closeConfirmation" wire:loading.attr="disabled" class="rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed">Batal</button>
                    <button type="button" wire:click="confirmImport" wire:loading.attr="disabled" class="rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:opacity-60">
                        <span wire:loading.remove wire:target="confirmImport">Ya, Simpan Semua</span>
                        <span wire:loading wire:target="confirmImport">Menyimpan...</span>
                    </button>
                </div>
            </section>
        </div>
    @endif
</div>
