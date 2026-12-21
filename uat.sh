#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${ROOT_DIR}/.env.uat"
UAT_CONFIG_CACHE="${ROOT_DIR}/bootstrap/cache/config-uat.php"
UAT_STORAGE_PATH="${ROOT_DIR}/storage/uat"
MODE="${1:-guard}"

if [[ "${MODE}" != "guard" && "${MODE}" != "migrate" && "${MODE}" != "seed" && "${MODE}" != "serve" ]]; then
    echo "Usage: ./uat.sh [guard|migrate|seed|serve]" >&2
    exit 64
fi

if [[ ! -f "${ENV_FILE}" ]]; then
    echo "UAT guard gagal: .env.uat tidak ditemukan." >&2
    exit 1
fi

if [[ -f "${UAT_CONFIG_CACHE}" ]]; then
    echo "UAT guard gagal: cache konfigurasi UAT terdeteksi. Hapus secara manual setelah memastikan file tersebut hanya milik UAT." >&2
    exit 1
fi

mkdir -p \
    "${UAT_STORAGE_PATH}/app/private" \
    "${UAT_STORAGE_PATH}/app/public" \
    "${UAT_STORAGE_PATH}/framework/cache/data" \
    "${UAT_STORAGE_PATH}/framework/sessions" \
    "${UAT_STORAGE_PATH}/framework/testing" \
    "${UAT_STORAGE_PATH}/framework/views" \
    "${UAT_STORAGE_PATH}/logs"

export APP_ENV=uat
export APP_CONFIG_CACHE="${UAT_CONFIG_CACHE}"
export LARAVEL_STORAGE_PATH="${UAT_STORAGE_PATH}"
export REQUIRE_UAT_SCHEMA="$([[ "${MODE}" == "serve" || "${MODE}" == "seed" ]] && echo 1 || echo 0)"
export REQUIRE_UAT_MIGRATIONS="$([[ "${MODE}" == "serve" || "${MODE}" == "seed" ]] && echo 1 || echo 0)"

cd "${ROOT_DIR}"

run_guard() {
    php <<'PHP'
<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = [
    'app.env' => 'uat',
    'app.url' => 'http://127.0.0.1:8002',
    'database.default' => 'mysql',
    'database.connections.mysql.database' => 'annur_absensi_uat_disposable',
    'session.driver' => 'database',
    'session.connection' => null,
    'session.table' => 'sessions',
    'session.cookie' => 'annur_absensi_uat_session',
    'cache.default' => 'database',
    'queue.default' => 'sync',
];

$errors = [];

foreach ($expected as $key => $value) {
    if (config($key) !== $value) {
        $errors[] = "Konfigurasi {$key} tidak sesuai profil UAT.";
    }
}

if (config('database.connections.mysql.url') !== null) {
    $errors[] = 'DB_URL UAT harus null agar tidak dapat menimpa database target.';
}

if (config('database.connections.mysql.database') === 'annur_management_absensi') {
    $errors[] = 'Database UAT menunjuk database development.';
}

if (! is_string(config('app.key')) || config('app.key') === '') {
    $errors[] = 'APP_KEY UAT belum tersedia.';
}

if ($app->configurationIsCached()) {
    $errors[] = 'Konfigurasi UAT tidak boleh memakai config cache.';
}

if ($app->storagePath() !== (string) getenv('LARAVEL_STORAGE_PATH')) {
    $errors[] = 'Storage path UAT tidak terisolasi.';
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, "UAT guard gagal: {$error}\n");
    }

    exit(1);
}

$database = DB::connection()->selectOne('SELECT DATABASE() AS database_name');

if (($database->database_name ?? null) !== 'annur_absensi_uat_disposable') {
    fwrite(STDERR, "UAT guard gagal: koneksi aktual tidak menunjuk database UAT yang disetujui.\n");
    exit(1);
}

if (getenv('REQUIRE_UAT_SCHEMA') === '1') {
    $requiredTables = [
        'migrations',
        'sessions',
        'users',
        'employees',
        'employee_units',
        'school_units',
        'work_shifts',
        'employee_work_schedules',
        'schedule_exceptions',
        'employee_attendance_group_assignments',
    ];

    foreach ($requiredTables as $table) {
        if (! Schema::hasTable($table)) {
            fwrite(STDERR, "UAT guard gagal: schema UAT belum siap; tabel wajib belum tersedia.\n");
            exit(1);
        }
    }

    if (! Schema::hasColumn('users', 'must_change_password')) {
        fwrite(STDERR, "UAT guard gagal: kolom keamanan user belum tersedia.\n");
        exit(1);
    }
}

if (getenv('REQUIRE_UAT_MIGRATIONS') === '1') {
    $sourceMigrations = collect(glob(database_path('migrations/*.php')))
        ->map(fn (string $path): string => pathinfo($path, PATHINFO_FILENAME))
        ->sort()
        ->values();
    $ranMigrations = DB::table('migrations')
        ->pluck('migration')
        ->sort()
        ->values();

    if ($sourceMigrations->diff($ranMigrations)->isNotEmpty()
        || $ranMigrations->diff($sourceMigrations)->isNotEmpty()) {
        fwrite(STDERR, "UAT guard gagal: status migration UAT tidak sama dengan source migration.\n");
        exit(1);
    }
}

fwrite(STDOUT, "UAT isolation guard: PASS\n");
PHP
}

run_guard

if [[ "${MODE}" == "guard" ]]; then
    exit 0
fi

if [[ "${MODE}" == "migrate" ]]; then
    php artisan --env=uat migrate --force

    export REQUIRE_UAT_SCHEMA=1
    export REQUIRE_UAT_MIGRATIONS=1
    run_guard

    php artisan --env=uat migrate:status
    exit 0
fi

if [[ "${MODE}" == "seed" ]]; then
    php artisan --env=uat db:seed --class='Database\Seeders\UatEmployeeDeletionSeeder' --force
    run_guard

    php <<'PHP'
<?php

use Database\Seeders\UatEmployeeDeletionSeeder;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$summary = (new UatEmployeeDeletionSeeder)->summary();
$expected = [
    'users' => 4,
    'employees' => 6,
    'school_units' => 6,
    'attendance_groups' => 6,
    'work_shifts' => 4,
    'unit_assignments' => 2,
    'attendance_group_assignments' => 1,
    'work_schedules' => 7,
    'schedule_exceptions' => 2,
];

if ($summary !== $expected) {
    fwrite(STDERR, "UAT seed verification gagal: ringkasan fixture tidak sesuai.\n");
    exit(1);
}

fwrite(STDOUT, 'UAT fixture summary: '.json_encode($summary, JSON_THROW_ON_ERROR).PHP_EOL);
PHP

    exit 0
fi

exec php artisan --env=uat serve --host=127.0.0.1 --port=8002
