<?php

use App\Services\EmployeeBulkUpdateArtifactService;
use App\Services\EmployeeImportArtifactService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('employees:cleanup-import-artifacts', function () {
    $deletedFiles = app(EmployeeImportArtifactService::class)->cleanupExpired();

    $this->info("Cleanup artifact import pegawai selesai: {$deletedFiles} file dihapus.");
})->purpose('Remove expired and orphaned employee import artifacts');

Artisan::command('employees:cleanup-bulk-update-artifacts', function () {
    $deletedFiles = app(EmployeeBulkUpdateArtifactService::class)->cleanupExpired();

    $this->info("Cleanup artifact Bulk Update pegawai selesai: {$deletedFiles} file dihapus.");
})->purpose('Remove expired and orphaned employee bulk update artifacts');

Schedule::command('employees:cleanup-import-artifacts')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('employees:cleanup-bulk-update-artifacts')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('attendance:cleanup-expired-selfies')
    ->dailyAt('02:00')
    ->timezone((string) config('app.timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();
