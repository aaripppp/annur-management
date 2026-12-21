<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ganti Password - Annur Management</title>
    <link rel="icon" type="image/png" href="{{ asset('images/annur_logo2.png') }}">
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-surface-container-low px-4 py-8 text-on-surface sm:flex sm:items-center sm:justify-center">
    <main class="mx-auto w-full max-w-md rounded-2xl border border-outline-variant bg-surface-container-lowest p-6 shadow-xl sm:p-8">
        <div class="text-center">
            <img src="{{ asset('images/annur_logo2.png') }}" alt="Annur" class="mx-auto h-14 w-auto max-w-20 object-contain">
            <h1 class="mt-4 text-headline-md font-headline-md">Ganti Password</h1>
            <p class="mt-2 text-body-md text-on-surface-variant">Password awal wajib diganti sebelum Anda dapat menggunakan layanan pegawai.</p>
        </div>

        @if (session('profile_notification'))
            <p class="mt-5 rounded-xl bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ session('profile_notification.message') }}</p>
        @endif

        <form method="POST" action="{{ route('employee.password.update') }}" class="mt-6 space-y-5">
            @csrf
            @method('PUT')

            <div>
                <label for="current_password" class="mb-1 block text-label-md">Password Saat Ini</label>
                <input id="current_password" name="current_password" type="password" required autocomplete="current-password" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                @error('current_password', 'updatePassword') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password" class="mb-1 block text-label-md">Password Baru</label>
                <input id="password" name="password" type="password" required autocomplete="new-password" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                @error('password', 'updatePassword') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password_confirmation" class="mb-1 block text-label-md">Konfirmasi Password Baru</label>
                <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                @error('password_confirmation', 'updatePassword') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
            </div>

            <button type="submit" class="w-full rounded-xl bg-primary px-5 py-3 font-label-lg text-on-primary">Simpan Password</button>
        </form>

        <form method="POST" action="{{ route('employee.logout') }}" class="mt-3">
            @csrf
            <button type="submit" class="w-full rounded-xl border border-outline-variant px-5 py-3 font-label-lg text-on-surface">Logout</button>
        </form>
    </main>
</body>
</html>
