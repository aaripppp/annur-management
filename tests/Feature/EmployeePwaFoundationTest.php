<?php

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    Date::setTestNow('2026-11-18 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function pwaEmployeeUser(array $userAttributes = [], array $employeeAttributes = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ], $userAttributes));

    Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'name' => 'Pegawai PWA',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeAttributes));

    return $user;
}

it('serves a valid public employee manifest with a constrained identity and scope', function () {
    $response = $this->get(route('employee.pwa.manifest'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/manifest+json; charset=UTF-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $manifest = $response->json();

    expect($manifest)
        ->toMatchArray([
            'id' => '/pegawai/',
            'name' => 'Absensi Pegawai ANNUR',
            'short_name' => 'Absensi ANNUR',
            'start_url' => '/pegawai/beranda?source=pwa',
            'scope' => '/pegawai/',
            'display' => 'standalone',
            'orientation' => 'portrait',
            'theme_color' => '#142e29',
            'background_color' => '#f4f6f3',
        ])
        ->and($manifest['start_url'])->toStartWith($manifest['scope'])
        ->and(json_encode($manifest))->not->toContain('http://')
        ->not->toContain('token')
        ->not->toContain('session');
});

it('provides every local manifest icon at its declared size', function (string $filename, int $width, int $height) {
    $path = public_path('pegawai/icons/'.$filename);
    $size = getimagesize($path);

    expect($path)->toBeFile()
        ->and($size)->not->toBeFalse()
        ->and($size[0])->toBe($width)
        ->and($size[1])->toBe($height);

    $this->get(route('employee.pwa.icon', ['filename' => $filename]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
})->with([
    '192 icon' => ['icon-192.png', 192, 192],
    '512 icon' => ['icon-512.png', 512, 512],
    'maskable icon' => ['icon-maskable-512.png', 512, 512],
    'Apple touch icon' => ['apple-touch-icon.png', 180, 180],
]);

it('serves a conservative versioned service worker that never runtime caches private requests', function () {
    $response = $this->get(route('employee.pwa.service-worker'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');

    $script = $response->getContent();

    expect($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($script)
        ->toContain("const CACHE_VERSION = 'annur-employee-shell-v1'")
        ->toContain("request.method !== 'GET'")
        ->toContain("url.pathname.startsWith('/livewire')")
        ->toContain("request.headers.has('X-Livewire')")
        ->toContain("request.mode === 'navigate'")
        ->toContain('fetch(request).catch(() => caches.match(OFFLINE_URL))')
        ->toContain('caches.delete(cacheName)')
        ->not->toContain('cache.put(')
        ->not->toContain('/dashboard')
        ->not->toContain('/profile')
        ->not->toContain('/pegawai/beranda');
});

it('keeps the offline fallback public generic and reloadable', function () {
    $this->get(route('employee.pwa.offline'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('Sedang tidak ada koneksi')
        ->assertSee('Halaman ini belum bisa dimuat. Periksa koneksi internet Anda, lalu coba buka lagi saat sudah tersambung.')
        ->assertSee('Coba lagi')
        ->assertSee('href="/pegawai/beranda"', false)
        ->assertDontSee('Nomor Pegawai')
        ->assertDontSee('Pembayaran')
        ->assertDontSee('session')
        ->assertDontSee('token');
});

it('installs PWA metadata and mobile employee navigation only on the employee portal', function () {
    $employee = pwaEmployeeUser();

    $this->actingAs($employee)
        ->get(route('employee.home'))
        ->assertOk()
        ->assertSee('name="employee-pwa"', false)
        ->assertSee('rel="manifest"', false)
        ->assertSee(route('employee.pwa.manifest', absolute: false), false)
        ->assertSee('rel="apple-touch-icon"', false)
        ->assertSee('Navigasi pegawai')
        ->assertSee('Beranda')
        ->assertSee('Slip Gaji')
        ->assertSee('Profil')
        ->assertSee(route('employee.home'), false)
        ->assertSee(route('employee.payslips.index'), false)
        ->assertSee(route('employee.profile.edit'), false)
        ->assertDontSee(route('employee.logout'), false)
        ->assertSee('id="pwa-install-button"', false)
        ->assertSee('id="pwa-ios-guide"', false)
        ->assertDontSee('Pembayaran');

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('name="employee-pwa"', false)
        ->assertDontSee('Navigasi pegawai');
});

it('keeps employee profile password and logout navigation inside the PWA scope', function () {
    $employee = pwaEmployeeUser();

    $this->actingAs($employee)
        ->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee(route('employee.profile.update'), false)
        ->assertSee(route('employee.password.update'), false)
        ->assertSee('Navigasi pegawai');

    $this->actingAs($employee)
        ->post(route('employee.logout'))
        ->assertRedirect(route('employee.login'));

    $this->assertGuest();
});

it('keeps employee authentication and persistent access enforcement intact', function () {
    $employee = pwaEmployeeUser(['email' => 'pwa.employee@example.com']);

    $this->get(route('employee.home'))->assertRedirect(route('employee.login'));

    $this->post(route('login'), [
        'email' => $employee->employee->employee_number,
        'password' => 'password',
    ])->assertRedirect(route('employee.home', absolute: false));

    $this->assertAuthenticatedAs($employee);
    $adminResponse = $this->get(route('dashboard'));
    expect($adminResponse->status())->toBe(302);
    $adminResponse->assertRedirect(route('employee.home'));

    $employee->employee->update(['is_active' => false]);
    $this->app['auth']->forgetGuards();
    $invalidSessionResponse = $this->get(route('employee.home'));
    expect($invalidSessionResponse->status())->toBe(302);
    $invalidSessionResponse->assertRedirect(route('employee.login'));
    $this->assertGuest();
});

it('rejects administrative roles from employee scoped profile routes', function (string $role, string $expected) {
    $user = User::factory()->create(['role' => $role]);

    $response = $this->actingAs($user)->get(route('employee.profile.edit'));

    $expected === 'forbidden'
        ? $response->assertForbidden()
        : $response->assertRedirect(route('tu.pending'));
})->with([
    'admin' => [User::ROLE_ADMIN, 'forbidden'],
    'super admin' => [User::ROLE_SUPER_ADMIN, 'forbidden'],
    'TU unit' => [User::ROLE_TU_UNIT, 'redirect'],
]);

it('registers only the employee scoped service worker in a secure context', function () {
    $script = file_get_contents(resource_path('js/app.js'));

    expect($script)
        ->toContain("document.querySelector('meta[name=\"employee-pwa\"]')")
        ->toContain('window.isSecureContext')
        ->toContain("navigator.serviceWorker.register(serviceWorkerUrl, { scope: '/pegawai/' })")
        ->toContain("window.addEventListener('beforeinstallprompt'")
        ->toContain("window.matchMedia('(display-mode: standalone)')")
        ->not->toContain("scope: '/'");
});

it('provides mobile safe areas without allowing employee content to overflow horizontally', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    expect($css)
        ->toContain('.employee-pwa-main')
        ->toContain('width: 100%')
        ->toContain('min-width: 0')
        ->toContain('env(safe-area-inset-bottom)')
        ->toContain('.employee-bottom-nav');
});

it('keeps icon controls and profile password toggles at accessible touch sizes with visible focus', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    expect($css)
        ->toMatch('/\.employee-toast__close\s*\{[^}]*width:\s*44px;[^}]*height:\s*44px;/s')
        ->toContain('.employee-toast__close:focus-visible')
        ->toMatch('/\.emp-capture-modal__close\s*\{[^}]*width:\s*44px;\s*height:\s*44px;/s')
        ->toContain('.emp-capture-modal__close:focus-visible')
        ->toMatch('/\.emp-sheet__close\s*\{[^}]*width:\s*44px;\s*height:\s*44px;/s')
        ->toContain('.emp-sheet__close:focus-visible')
        ->toMatch('/\.emp-password-input button\s*\{[^}]*min-height:\s*44px;/s')
        ->toContain('.emp-password-input button:focus-visible');
});
