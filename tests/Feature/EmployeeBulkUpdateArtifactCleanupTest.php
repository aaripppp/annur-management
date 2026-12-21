<?php

use App\Services\EmployeeBulkUpdateArtifactService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Date::setTestNow('2026-11-25 08:00:00');
    Storage::fake('local');
});

afterEach(function () {
    Date::setTestNow();
});

function i61BulkSource(): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i61-bulk-');
    file_put_contents($path, 'synthetic bulk update workbook');

    return $path;
}

it('cleans only expired bulk artifacts after grace and is idempotent', function () {
    $source = i61BulkSource();
    $service = app(EmployeeBulkUpdateArtifactService::class);

    try {
        $token = $service->create($source, 10, 'cleanup-session');
        Date::setTestNow('2026-11-25 08:40:00');

        expect($service->cleanupExpired())->toBe(0)
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.xlsx"))->toBeTrue();

        Date::setTestNow('2026-11-25 08:41:00');

        expect($service->cleanupExpired())->toBe(3)
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.xlsx"))->toBeFalse()
            ->and($service->cleanupExpired())->toBe(0);
    } finally {
        @unlink($source);
    }
});

it('does not delete a claimed artifact or an artifact actively applying', function (bool $applying) {
    $source = i61BulkSource();
    $owner = app(EmployeeBulkUpdateArtifactService::class);
    $cleanup = new EmployeeBulkUpdateArtifactService;

    try {
        $token = $owner->create($source, 10, 'active-session');
        $claim = $owner->claim($token, 10, 'active-session');

        if ($applying) {
            $owner->markApplying($token, $claim['claim_id']);
        }

        Date::setTestNow('2026-11-25 08:41:00');

        expect($cleanup->cleanupExpired())->toBe(0)
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.xlsx"))->toBeTrue()
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.claim"))->toBeTrue();

        $owner->releaseClaim($token, $claim['claim_id']);
        expect($cleanup->cleanupExpired())->toBe(3);
    } finally {
        @unlink($source);
    }
})->with([
    'claimed' => [false],
    'applying' => [true],
]);

it('releases a stale unconsumed claim without deleting a fresh artifact', function () {
    $source = i61BulkSource();
    $service = new EmployeeBulkUpdateArtifactService;

    try {
        $token = $service->create($source, 10, 'stale-session');
        $service->claim($token, 10, 'stale-session');
        unset($service);
        gc_collect_cycles();

        Date::setTestNow('2026-11-25 08:16:00');
        $cleanup = new EmployeeBulkUpdateArtifactService;

        expect($cleanup->cleanupExpired())->toBe(1)
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.claim"))->toBeFalse()
            ->and(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.xlsx"))->toBeTrue();

        $replacementClaim = $cleanup->claim($token, 10, 'stale-session');
        expect($replacementClaim['claim_id'])->toHaveLength(64);
        $cleanup->releaseClaim($token, $replacementClaim['claim_id']);
    } finally {
        @unlink($source);
    }
});

it('keeps consumed result sidecars consistent until artifact cleanup', function () {
    $source = i61BulkSource();
    $service = app(EmployeeBulkUpdateArtifactService::class);
    $blockedRows = [['employee_number' => 'SYNTHETIC-001', 'errors' => ['blocked']]];

    try {
        $token = $service->create($source, 10, 'result-session');
        $claim = $service->claim($token, 10, 'result-session');
        $service->markApplying($token, $claim['claim_id']);
        $service->complete($token, $claim['claim_id'], $blockedRows);

        expect($service->resultErrors($token, 10, 'result-session'))->toBe($blockedRows);

        foreach (['claim', 'consumed', 'result.json', 'result.sha256'] as $suffix) {
            expect(Storage::disk('local')->exists("employee-bulk-update-artifacts/{$token}.{$suffix}"))->toBeTrue();
        }

        Date::setTestNow('2026-11-25 08:39:00');
        expect($service->cleanupExpired())->toBe(0);

        Date::setTestNow('2026-11-25 08:41:00');
        expect($service->cleanupExpired())->toBe(7)
            ->and(collect(Storage::disk('local')->files('employee-bulk-update-artifacts'))
                ->filter(fn (string $path): bool => str_contains($path, $token))
                ->all())->toBe([]);
    } finally {
        @unlink($source);
    }
});

it('never cleans import artifacts outside files or unknown sidecars', function () {
    $token = str_repeat('A', 64);
    $oldTimestamp = Date::now()->subMinutes(41)->getTimestamp();
    Storage::disk('local')->put("employee-bulk-update-artifacts/{$token}.xlsx", 'orphan');
    Storage::disk('local')->put("employee-bulk-update-artifacts/{$token}.unknown", 'keep unknown');
    Storage::disk('local')->put('employee-imports/import.xlsx', 'keep import');
    Storage::disk('local')->put('outside.xlsx', 'keep outside');
    touch(Storage::disk('local')->path("employee-bulk-update-artifacts/{$token}.xlsx"), $oldTimestamp);

    expect(app(EmployeeBulkUpdateArtifactService::class)->cleanupExpired())->toBe(2)
        ->and(Storage::disk('local')->get("employee-bulk-update-artifacts/{$token}.unknown"))->toBe('keep unknown')
        ->and(Storage::disk('local')->get('employee-imports/import.xlsx'))->toBe('keep import')
        ->and(Storage::disk('local')->get('outside.xlsx'))->toBe('keep outside');
});

it('registers hourly non-overlapping bulk cleanup with PII-free output', function () {
    expect(Artisan::all())->toHaveKey('employees:cleanup-bulk-update-artifacts');

    $event = collect(Schedule::events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'employees:cleanup-bulk-update-artifacts'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();

    Artisan::call('employees:cleanup-bulk-update-artifacts');

    expect(Artisan::output())->toContain('0 file dihapus.')
        ->not->toContain('NIP', 'session', 'token');
});
