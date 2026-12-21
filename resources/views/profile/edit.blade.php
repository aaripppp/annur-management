<x-app-layout>
    <div class="py-4 lg:py-6">
        <div class="mx-auto max-w-3xl space-y-6">
            <div>
                <h1 class="text-display-sm font-display-sm text-on-surface">Profil Saya</h1>
                <p class="mt-1 text-body-md text-on-surface-variant">Kelola informasi pribadi dan keamanan akun Anda.</p>
            </div>

            <div class="bg-surface-container-lowest shadow-sm sm:rounded-xl border border-outline-variant p-6">
                @include('profile.partials.update-profile-information-form')
            </div>

            <div class="bg-surface-container-lowest shadow-sm sm:rounded-xl border border-outline-variant p-6">
                @include('profile.partials.update-password-form')
            </div>

            <div class="bg-surface-container-lowest shadow-sm sm:rounded-xl border border-outline-variant p-6">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-headline-sm font-headline-sm text-on-surface">Keluar Akun</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Akhiri sesi Anda di perangkat ini dengan aman.</p>
                    </div>
                    <form method="POST" action="{{ route($user->isEmployee() ? 'employee.logout' : 'logout') }}">
                        @csrf
                        <button type="submit" class="inline-flex items-center justify-center gap-2 rounded-xl border border-outline-variant bg-surface-container-lowest px-4 py-2.5 text-body-sm font-label-md text-on-surface transition-colors hover:bg-surface-container-low focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                            <span aria-hidden="true">Keluar</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
