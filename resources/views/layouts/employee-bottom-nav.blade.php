@php
    $navItems = [
        [
            'label' => 'Beranda',
            'href' => route('employee.home'),
            'active' => request()->routeIs('employee.home'),
            'icon' => 'home',
        ],
        [
            'label' => 'Penghasilan',
            'href' => route('employee.payslips.index'),
            'active' => request()->routeIs('employee.payslips.*') || request()->routeIs('employee.thr-slips.*'),
            'icon' => 'wallet',
        ],
        [
            'label' => 'Profil',
            'href' => route('employee.profile.edit'),
            'active' => request()->routeIs('employee.profile.*') || request()->routeIs('employee.password.*'),
            'icon' => 'user-round',
        ],
    ];
@endphp

<nav
    data-testid="employee-bottom-nav"
    aria-label="Navigasi pegawai"
    class="employee-bottom-nav"
>
    <div class="employee-bottom-nav__inner">
        @foreach ($navItems as $item)
            <a
                href="{{ $item['href'] }}"
                @if($item['active']) aria-current="page" @endif
                class="employee-bottom-nav__item {{ $item['active'] ? 'is-active' : '' }}"
            >
                <span class="employee-bottom-nav__indicator" aria-hidden="true">
                    @if ($item['icon'] === 'home')
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
                    @elseif ($item['icon'] === 'wallet')
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
                    @elseif ($item['icon'] === 'user-round')
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/></svg>
                    @endif
                </span>
                <span class="employee-bottom-nav__label">{{ $item['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>
