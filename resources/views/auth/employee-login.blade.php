<!DOCTYPE html>
<html lang="id" style="background-color: #142e29">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Portal Pegawai · Annur Management</title>

    <link rel="icon" type="image/png" href="{{ asset('images/annur_logo2.png') }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('images/annur_logo2.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ route('employee.pwa.icon', ['filename' => 'apple-touch-icon.png'], absolute: false) }}">
    <link rel="manifest" href="{{ route('employee.pwa.manifest', absolute: false) }}">

    <meta name="employee-pwa" content="enabled">
    <meta name="employee-pwa-service-worker" content="{{ route('employee.pwa.service-worker', absolute: false) }}">
    <meta name="theme-color" content="#142e29">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Absensi ANNUR">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

    @include('partials.employee-splash-script')

    @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/alpine.js'])
</head>
<body class="employee-login-page">
    @include('partials.employee-splash')

    @if (session('success'))
        <div
            data-flash-toast
            data-flash-type="success"
            x-data="{ show: true }"
            x-show="show"
            x-cloak
            x-init="setTimeout(() => show = false, 3000)"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="opacity-0 -translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0"
            x-transition:leave-end="opacity-0 -translate-y-2"
            class="employee-toast employee-toast--success"
            role="status"
            aria-live="polite"
        >
            <span class="employee-toast__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
            </span>
            <span class="employee-toast__message">{{ session('success') }}</span>
            <button type="button" @click="show = false" class="employee-toast__close" aria-label="Tutup notifikasi">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
    @endif

    <main class="employee-login">
        <section class="employee-login__hero" aria-labelledby="employee-login-welcome">
            <div class="employee-login__hero-content">
                <div class="employee-login__brand">
                    <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur">
                    <div>
                        <p class="employee-login__brand-name">annur<span>.</span></p>
                        <p class="employee-login__eyebrow">EMPLOYEE SPACE</p>
                    </div>
                </div>
                <div class="employee-login__welcome">
                    <h1 id="employee-login-welcome">Selamat datang.</h1>
                    <p>Masuk ke akun pegawai Anda.</p>
                </div>
            </div>
            <svg class="employee-login__curve" viewBox="0 0 430 120" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-12 95C86 29 180 124 281 65C341 30 390 31 445 51" stroke="currentColor" stroke-width="1.2"/><path d="M-15 116C78 57 187 139 289 84C356 48 401 49 447 65" stroke="currentColor" stroke-width=".8"/></svg>
        </section>

        <section class="employee-login__form-region" aria-labelledby="employee-login-title">
            <div class="employee-login__form-wrap">
                <header class="employee-login__form-header">
                    <h2 id="employee-login-title">Masuk</h2>
                    <p>Gunakan NIP dan kata sandi akun pegawai.</p>
                </header>

                <form
                    method="POST"
                    action="{{ route('employee.login.store') }}"
                    class="employee-login__form"
                    x-data="{ showPassword: false, submitting: false }"
                    @submit="if (submitting) { $event.preventDefault() } else { submitting = true }"
                >
                    @csrf

                    <div class="employee-login__field">
                        <label for="employee-number">NIP</label>
                        <div class="employee-login__input-wrap">
                            <span class="employee-login__input-icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 2v2"/><path d="M8 2v2"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M8 11h8"/><path d="M8 15h5"/></svg>
                            </span>
                            <input
                                id="employee-number"
                                name="employee_number"
                                type="text"
                                value="{{ old('employee_number') }}"
                                placeholder="Masukkan NIP"
                                required
                                autofocus
                                autocomplete="username"
                                autocapitalize="characters"
                                spellcheck="false"
                                class="{{ $errors->has('employee_number') ? 'is-invalid' : '' }}"
                                aria-describedby="employee-number-error"
                                aria-invalid="{{ $errors->has('employee_number') ? 'true' : 'false' }}"
                            >
                        </div>
                        @error('employee_number')
                            <p id="employee-number-error" class="employee-login__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="employee-login__field">
                        <label for="employee-password">Kata Sandi</label>
                        <div class="employee-login__input-wrap">
                            <span class="employee-login__input-icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            </span>
                            <input
                                id="employee-password"
                                name="password"
                                :type="showPassword ? 'text' : 'password'"
                                placeholder="Masukkan kata sandi"
                                required
                                autocomplete="current-password"
                                class="employee-login__password-input {{ $errors->has('password') ? 'is-invalid' : '' }}"
                                aria-describedby="employee-password-error"
                                aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                            >
                            <button type="button" class="employee-login__password-toggle" @click="showPassword = ! showPassword" :aria-label="showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'" :aria-pressed="showPassword.toString()">
                                <svg x-show="! showPassword" xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg x-show="showPassword" x-cloak xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m2 2 20 20"/><path d="M6.71 6.71C4.9 7.9 3.57 9.63 2.85 11.5a1.4 1.4 0 0 0 0 1c1.52 3.95 5.08 6.5 9.15 6.5 1.44 0 2.79-.32 4-.88"/><path d="M10.73 5.08A9.7 9.7 0 0 1 12 5c4.07 0 7.63 2.55 9.15 6.5a1.4 1.4 0 0 1 0 1 11 11 0 0 1-1.1 2.03"/><path d="M14.12 14.12A3 3 0 0 1 9.88 9.88"/></svg>
                            </button>
                        </div>
                        @error('password')
                            <p id="employee-password-error" class="employee-login__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <label class="employee-login__remember">
                        <input id="employee-remember" name="remember" type="checkbox" value="1" @checked(old('remember'))>
                        <span>Ingat saya</span>
                    </label>

                    <button type="submit" class="employee-login__submit" :disabled="submitting">
                        <span x-text="submitting ? 'Memproses…' : 'Masuk'">Masuk</span>
                        <svg x-show="! submitting" xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>
                        <svg x-show="submitting" x-cloak class="employee-login__spinner" xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-6.22-8.56"/></svg>
                    </button>
                </form>

                <footer class="employee-login__footer">Annur Management · Portal Pegawai</footer>
            </div>
        </section>
    </main>
</body>
</html>
