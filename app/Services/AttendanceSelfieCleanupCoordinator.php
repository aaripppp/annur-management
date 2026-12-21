<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Coordinates real attendance selfie cleanup runs across the Livewire page,
 * the Artisan command, and the scheduled command using one shared cache lock.
 */
class AttendanceSelfieCleanupCoordinator
{
    public const LOCK_KEY = 'attendance-selfie-cleanup';

    /**
     * The lock lifetime is deliberately generous so a realistically sized
     * cleanup cannot silently outlive its own lock. Expired locks from crashed
     * processes are recoverable after this window.
     */
    public function ttlSeconds(): int
    {
        return max(60, (int) config('attendance.selfie.cleanup_lock_seconds', 6 * 60 * 60));
    }

    public function lock(): Lock
    {
        return Cache::lock(self::LOCK_KEY, $this->ttlSeconds());
    }

    /**
     * @param  callable():array<string,int>  $callback
     * @return array{acquired:bool,result:array<string,int>|null}
     */
    public function run(callable $callback): array
    {
        $lock = $this->lock();

        if (! $lock->get()) {
            return ['acquired' => false, 'result' => null];
        }

        try {
            return ['acquired' => true, 'result' => $callback()];
        } finally {
            // Cache locks only release when the owner matches, so a lock that
            // expired and was re-acquired elsewhere is left untouched.
            $lock->release();
        }
    }
}
