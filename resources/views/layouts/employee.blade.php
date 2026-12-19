@php
    $employeeTopColor = request()->routeIs('employee.home') ? '#142e29' : '#f4f6f3';
    $employeeStatusBarStyle = request()->routeIs('employee.home') ? 'black-translucent' : 'default';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" style="background-color: {{ $employeeTopColor }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>{{ $title ?? 'Absensi ANNUR' }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/annur_logo2.png') }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('images/annur_logo2.png') }}">

    <meta name="employee-pwa" content="enabled">
    <meta name="employee-pwa-service-worker" content="{{ route('employee.pwa.service-worker', absolute: false) }}">
    <meta id="employee-theme-color" name="theme-color" content="{{ $employeeTopColor }}">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta id="employee-status-bar-style" name="apple-mobile-web-app-status-bar-style" content="{{ $employeeStatusBarStyle }}">
    <meta name="apple-mobile-web-app-title" content="Absensi ANNUR">
    <link rel="manifest" href="{{ route('employee.pwa.manifest', absolute: false) }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ route('employee.pwa.icon', ['filename' => 'apple-touch-icon.png'], absolute: false) }}">

    <script>
        (() => {
            if (window.__annurEmployeeAdaptiveChrome) {
                return;
            }

            window.__annurEmployeeAdaptiveChrome = true;

            const chromeForPath = (pathname) => pathname === '/pegawai/beranda'
                ? { color: '#142e29', statusBarStyle: 'black-translucent' }
                : { color: '#f4f6f3', statusBarStyle: 'default' };

            const applyChrome = (pathname = null) => {
                const pageChrome = document.querySelector('[data-employee-chrome]')?.dataset.employeeChrome;
                const resolvedPath = pathname ?? (pageChrome === 'forest' ? '/pegawai/beranda' : '/pegawai/profil');
                const chrome = chromeForPath(resolvedPath);
                const employeeShell = document.querySelector('[data-employee-shell]');

                document.querySelectorAll('meta[name="theme-color"]')
                    .forEach((meta) => meta.setAttribute('content', chrome.color));
                document.querySelectorAll('meta[name="apple-mobile-web-app-status-bar-style"]')
                    .forEach((meta) => meta.setAttribute('content', chrome.statusBarStyle));
                document.documentElement.style.backgroundColor = chrome.color;
                document.body.style.backgroundColor = chrome.color;

                if (employeeShell) {
                    employeeShell.dataset.employeeThemeColor = chrome.color;
                    employeeShell.dataset.employeeStatusBarStyle = chrome.statusBarStyle;
                    employeeShell.style.setProperty('--employee-top-color', chrome.color);
                }
            };

            document.addEventListener('DOMContentLoaded', () => applyChrome(), { once: true });
            document.addEventListener('livewire:navigate', (event) => {
                const destination = event.detail?.url;

                if (!destination) {
                    return;
                }

                try {
                    applyChrome(new URL(destination, window.location.origin).pathname);
                } catch (error) {
                    applyChrome();
                }
            });
            document.addEventListener('livewire:navigated', () => applyChrome());
            window.addEventListener('popstate', () => applyChrome(window.location.pathname));
        })();
    </script>

    <script>
        (() => {
            let splashEnabled = false;

            try {
                const isAndroid = /android/i.test(navigator.userAgent);
                const isStandalone = window.matchMedia('(display-mode: standalone)').matches
                    || window.navigator.standalone === true;
                const alreadyShown = sessionStorage.getItem('annur:employee:splash') === '1';

                if (isAndroid && isStandalone && ! alreadyShown) {
                    sessionStorage.setItem('annur:employee:splash', '1');
                    splashEnabled = true;
                }
            } catch (error) {
                splashEnabled = false;
            }

            if (! splashEnabled) {
                return;
            }

            document.documentElement.classList.add('employee-splash-enabled');

            const MIN_DURATION = 1500;
            const FAILSAFE_DURATION = 2500;

            let renderStart = null;
            let domReady = false;
            let hidden = false;

            const hideSplash = () => {
                if (hidden) {
                    return;
                }

                hidden = true;
                const splash = document.getElementById('employee-splash');

                if (splash) {
                    splash.classList.add('is-hiding');
                }

                window.setTimeout(() => {
                    splash?.remove();
                    document.documentElement.classList.remove('employee-splash-enabled');
                }, 160);
            };

            const attemptHide = () => {
                if (hidden || renderStart === null || ! domReady) {
                    return;
                }

                const remaining = MIN_DURATION - (performance.now() - renderStart);

                if (remaining <= 0) {
                    hideSplash();
                } else {
                    window.setTimeout(attemptHide, remaining);
                }
            };

            requestAnimationFrame(() => requestAnimationFrame(() => {
                renderStart = performance.now();
                attemptHide();
            }));

            const markDomReady = () => {
                domReady = true;
                attemptHide();
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', markDomReady, { once: true });
            } else {
                markDomReady();
            }

            window.setTimeout(hideSplash, FAILSAFE_DURATION);
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,0" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body
    class="employee-shell antialiased"
    data-employee-shell
    data-employee-theme-color="{{ $employeeTopColor }}"
    data-employee-status-bar-style="{{ $employeeStatusBarStyle }}"
    style="--employee-top-color: {{ $employeeTopColor }}; background-color: {{ $employeeTopColor }}"
>
    <div id="employee-splash" class="employee-splash" aria-hidden="true">
        <img class="employee-splash__logo" src="{{ asset('images/annur_logo2.png') }}" alt="" width="100" height="100">
        <p class="employee-splash__title">annur.</p>
        <p class="employee-splash__subtitle">EMPLOYEE SPACE</p>
    </div>

    @php
        $profileNotification = session('profile_notification');
        $flashType = is_array($profileNotification)
            ? ($profileNotification['type'] ?? null)
            : (session('success') ? 'success' : null);
        $flashMessage = is_array($profileNotification)
            ? ($profileNotification['message'] ?? null)
            : session('success');
        $isErrorFlash = $flashType === 'error';
    @endphp
    <div
        data-flash-toast
        data-flash-type="{{ $flashType }}"
        x-data="{
            show: @js((bool) $flashMessage),
            type: @js($flashType ?? 'success'),
            message: @js($flashMessage ?? ''),
            timer: null,
            notify(detail) {
                clearTimeout(this.timer);
                this.type = detail.type === 'error' ? 'error' : 'success';
                this.message = detail.message ?? '';
                this.show = this.message !== '';
                this.timer = setTimeout(() => this.show = false, this.type === 'error' ? 5000 : 3000);
            }
        }"
        x-on:annur-toast.window="notify($event.detail)"
        x-show="show"
        x-cloak
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0 -translate-y-2"
        x-transition:enter-end="opacity-100 translate-y-0"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 translate-y-0"
        x-transition:leave-end="opacity-0 -translate-y-2"
        @if($flashMessage) x-init="setTimeout(() => show = false, {{ $isErrorFlash ? 5000 : 3000 }})" @endif
        class="employee-toast"
        :class="type === 'error' ? 'employee-toast--error' : 'employee-toast--success'"
        x-bind:role="type === 'error' ? 'alert' : 'status'"
        x-bind:aria-live="type === 'error' ? 'assertive' : 'polite'"
    >
        <span class="employee-toast__icon" aria-hidden="true">
            <svg x-show="type !== 'error'" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
            <svg x-show="type === 'error'" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/></svg>
        </span>
        <span class="employee-toast__message" x-text="message">{{ $flashMessage }}</span>
        <button type="button" @click="show = false" class="employee-toast__close" aria-label="Tutup notifikasi">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>

    <div class="employee-shell__frame">
        <main class="employee-shell__main">
            {{ $slot ?? '' }}
            @yield('content')
        </main>

        @include('layouts.employee-bottom-nav')
    </div>

    @livewireScripts
</body>
</html>
