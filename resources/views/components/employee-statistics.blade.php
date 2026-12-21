@props(['statistics'])

@php
    $cards = [
        ['key' => 'total', 'label' => 'Total Pegawai', 'icon' => 'groups', 'iconClass' => 'bg-surface-container-high text-on-surface-variant'],
        ['key' => 'male', 'label' => 'Laki-laki', 'icon' => 'male', 'iconClass' => 'bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300'],
        ['key' => 'female', 'label' => 'Perempuan', 'icon' => 'female', 'iconClass' => 'bg-pink-100 text-pink-700 dark:bg-pink-950 dark:text-pink-300'],
        ['key' => 'active', 'label' => 'Aktif', 'icon' => 'check_circle', 'iconClass' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300'],
        ['key' => 'inactive', 'label' => 'Nonaktif', 'icon' => 'person_off', 'iconClass' => 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300'],
    ];
@endphp

<section class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5" aria-label="Statistik pegawai" data-testid="employee-statistics">
    @foreach ($cards as $card)
        <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
            <span class="material-symbols-outlined inline-flex rounded-lg p-2 text-[20px] {{ $card['iconClass'] }}" aria-hidden="true">{{ $card['icon'] }}</span>
            <p class="mt-3 text-label-md text-on-surface-variant">{{ $card['label'] }}</p>
            <p class="mt-1 font-numeric-data text-headline-md font-semibold text-on-surface" data-testid="employee-statistic-{{ $card['key'] }}">{{ number_format($statistics[$card['key']], 0, ',', '.') }}</p>
        </article>
    @endforeach
</section>
