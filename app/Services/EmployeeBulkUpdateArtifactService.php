<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class EmployeeBulkUpdateArtifactService
{
    public const TTL_MINUTES = 30;

    public const CLEANUP_GRACE_MINUTES = 10;

    public const CLAIM_LEASE_MINUTES = 15;

    private const DIRECTORY = 'employee-bulk-update-artifacts';

    private const DIRECTORY_LOCK = self::DIRECTORY.'/.directory.lock';

    /** @var array<string, array{claim_id: string, handle: resource}> */
    private array $activeClaims = [];

    public function create(string $sourcePath, int $userId, string $sessionId): string
    {
        $this->cleanupExpired();
        $token = Str::random(64);
        $xlsxPath = $this->xlsxPath($token);
        $stream = fopen($sourcePath, 'rb');

        if ($stream === false || ! Storage::disk('local')->put($xlsxPath, $stream)) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw new RuntimeException('Gagal menyimpan file preview Bulk Update secara aman.');
        }

        if (is_resource($stream)) {
            fclose($stream);
        }

        $metadata = [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'expires_at' => CarbonImmutable::now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
            'sha256' => hash_file('sha256', Storage::disk('local')->path($xlsxPath)),
        ];

        try {
            $stored = Storage::disk('local')->put(
                $this->metadataPath($token),
                json_encode($metadata, JSON_THROW_ON_ERROR),
            );
        } catch (JsonException) {
            $stored = false;
        }

        if (! $stored || ! Storage::disk('local')->put($this->lockPath($token), '')) {
            $this->delete($token);

            throw new RuntimeException('Gagal mengikat file Bulk Update ke sesi pengguna.');
        }

        return $token;
    }

    public function resolve(string $token, int $userId, string $sessionId): string
    {
        $this->ensureValidToken($token);
        $lock = $this->openLock($token);

        if (! flock($lock, LOCK_SH)) {
            fclose($lock);

            throw new RuntimeException('File preview Bulk Update sedang diproses. Silakan coba kembali.');
        }

        try {
            return $this->resolveWhileLocked($token, $userId, $sessionId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{path: string, claim_id: string} */
    public function claim(string $token, int $userId, string $sessionId): array
    {
        $this->ensureValidToken($token);

        if (isset($this->activeClaims[$token])) {
            throw new RuntimeException('File Bulk Update sedang atau sudah diproses. Unggah ulang untuk menjalankan update baru.');
        }

        $lock = $this->openLock($token);

        if (! flock($lock, LOCK_EX)) {
            fclose($lock);

            throw new RuntimeException('Gagal mengunci file Bulk Update untuk diproses.');
        }

        try {
            $path = $this->resolveWhileLocked($token, $userId, $sessionId);
            $this->prepareClaimSlot($token);
            $claimId = Str::random(64);
            $claim = [
                'claim_id' => $claimId,
                'claimed_at' => CarbonImmutable::now()->getTimestamp(),
                'state' => 'claimed',
            ];

            if (! $this->writeClaim($token, $claim)) {
                throw new RuntimeException('Gagal mengunci file Bulk Update untuk diproses.');
            }

            $this->activeClaims[$token] = ['claim_id' => $claimId, 'handle' => $lock];

            return ['path' => $path, 'claim_id' => $claimId];
        } catch (RuntimeException $exception) {
            flock($lock, LOCK_UN);
            fclose($lock);

            throw $exception;
        }
    }

    public function markApplying(string $token, string $claimId): void
    {
        $this->withOwnedClaimLock($token, $claimId, function () use ($token, $claimId): void {
            if (! $this->writeClaim($token, [
                'claim_id' => $claimId,
                'claimed_at' => CarbonImmutable::now()->getTimestamp(),
                'state' => 'applying',
            ])) {
                throw new RuntimeException('Gagal memperbarui lease file Bulk Update.');
            }
        }, releaseLock: false);
    }

    /** @param list<array<string, mixed>> $blockedRows */
    public function complete(string $token, string $claimId, array $blockedRows): void
    {
        $this->withOwnedClaimLock($token, $claimId, function () use ($token, $claimId, $blockedRows): void {
            try {
                $encoded = json_encode($blockedRows, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Gagal menyimpan hasil Bulk Update secara aman.', previous: $exception);
            }

            $disk = Storage::disk('local');
            $resultPath = $this->resultPath($token);

            if (! $disk->put($resultPath, $encoded)) {
                throw new RuntimeException('Gagal menyimpan laporan hasil Bulk Update.');
            }

            $resultHash = hash_file('sha256', $disk->path($resultPath));
            if (! is_string($resultHash)
                || ! $disk->put($this->resultHashPath($token), $resultHash)
                || ! $disk->put($this->consumedPath($token), $claimId)) {
                throw new RuntimeException('Gagal menyelesaikan konsumsi file Bulk Update.');
            }
        });
    }

    public function releaseClaim(string $token, string $claimId): void
    {
        if (! $this->isValidToken($token)) {
            return;
        }

        $this->withOwnedClaimLock($token, $claimId, function () use ($token): void {
            $disk = Storage::disk('local');

            if (! $disk->exists($this->consumedPath($token))) {
                $disk->delete($this->claimPath($token));
            }
        }, ignoreInvalidClaim: true);
    }

    /** @return list<array<string, mixed>> */
    public function resultErrors(string $token, int $userId, string $sessionId): array
    {
        $this->ensureValidToken($token);
        $lock = $this->openLock($token);

        if (! flock($lock, LOCK_SH)) {
            fclose($lock);

            throw new RuntimeException('Laporan hasil Bulk Update sedang diproses. Silakan coba kembali.');
        }

        $disk = Storage::disk('local');
        try {
            $this->resolveWhileLocked($token, $userId, $sessionId);
            $claim = $this->readClaim($token);
            $consumedPath = $this->consumedPath($token);
            $resultPath = $this->resultPath($token);
            $resultHashPath = $this->resultHashPath($token);

            if ($claim === null
                || ! $disk->exists($consumedPath)
                || ! hash_equals($claim['claim_id'], $disk->get($consumedPath))
                || ! $disk->exists($resultPath)
                || ! $disk->exists($resultHashPath)) {
                throw new RuntimeException('Laporan hasil Bulk Update tidak tersedia.');
            }

            $actualHash = hash_file('sha256', $disk->path($resultPath));
            $expectedHash = $disk->get($resultHashPath);
            if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
                throw new RuntimeException('Integritas laporan hasil Bulk Update tidak valid.');
            }

            try {
                $rows = json_decode($disk->get($resultPath), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Laporan hasil Bulk Update tidak valid.', previous: $exception);
            }

            if (! is_array($rows)) {
                throw new RuntimeException('Laporan hasil Bulk Update tidak valid.');
            }

            return array_values(array_filter($rows, 'is_array'));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function delete(string $token): void
    {
        if (! $this->isValidToken($token)) {
            return;
        }

        Storage::disk('local')->delete($this->artifactPaths($token, includeLock: true));
    }

    public function cleanupExpired(): int
    {
        $disk = Storage::disk('local');
        $now = CarbonImmutable::now()->getTimestamp();
        $tokens = collect($disk->files(self::DIRECTORY))
            ->map(function (string $path): ?string {
                preg_match('/^([A-Za-z0-9]{64})\.(?:xlsx|json|lock|claim|consumed|result\.json|result\.sha256)$/', basename($path), $matches);

                return $matches[1] ?? null;
            })
            ->filter()
            ->unique();
        $deletedFiles = 0;

        foreach ($tokens as $token) {
            if (isset($this->activeClaims[$token])) {
                continue;
            }

            $lock = $this->openLock($token);

            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);

                continue;
            }

            $shouldDelete = false;

            try {
                $claim = $this->readClaim($token);
                $isConsumed = $disk->exists($this->consumedPath($token));

                if ($claim !== null
                    && $claim['state'] === 'claimed'
                    && ! $isConsumed
                    && ! $this->claimIsStale($token, $claim, $now)) {
                    continue;
                }

                if ($claim !== null
                    && $claim['state'] === 'claimed'
                    && ! $isConsumed
                    && $this->claimIsStale($token, $claim, $now)) {
                    if ($disk->delete($this->claimPath($token))) {
                        $deletedFiles++;
                    }
                }

                $expiresAt = $this->expiresAtForCleanup($token);
                $shouldDelete = $expiresAt !== null
                    && $now > $expiresAt + (self::CLEANUP_GRACE_MINUTES * 60);

                if ($shouldDelete) {
                    $paths = array_values(array_filter(
                        $this->artifactPaths($token),
                        fn (string $path): bool => $disk->exists($path),
                    ));
                    $disk->delete($paths);
                    $deletedFiles += count($paths);
                }
            } finally {
                if ($shouldDelete) {
                    $directoryLock = $this->openDirectoryLock();
                    flock($directoryLock, LOCK_EX);

                    if ($disk->exists($this->lockPath($token)) && $disk->delete($this->lockPath($token))) {
                        $deletedFiles++;
                    }

                    flock($lock, LOCK_UN);
                    fclose($lock);
                    flock($directoryLock, LOCK_UN);
                    fclose($directoryLock);
                } else {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }

        return $deletedFiles;
    }

    private function resolveWhileLocked(string $token, int $userId, string $sessionId): string
    {
        $disk = Storage::disk('local');
        $metadataPath = $this->metadataPath($token);
        $xlsxPath = $this->xlsxPath($token);

        if (! $disk->exists($metadataPath) || ! $disk->exists($xlsxPath)) {
            throw new RuntimeException('File preview Bulk Update tidak tersedia. Silakan unggah ulang.');
        }

        try {
            $metadata = json_decode($disk->get($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Metadata file preview Bulk Update tidak valid. Silakan unggah ulang.');
        }

        if (! is_array($metadata)
            || ! is_int($metadata['user_id'] ?? null)
            || ! is_string($metadata['session_id'] ?? null)
            || ! is_int($metadata['expires_at'] ?? null)
            || ! is_string($metadata['sha256'] ?? null)) {
            throw new RuntimeException('Metadata file preview Bulk Update tidak lengkap. Silakan unggah ulang.');
        }

        if ($metadata['expires_at'] < CarbonImmutable::now()->getTimestamp()) {
            throw new RuntimeException('File preview Bulk Update sudah kedaluwarsa. Silakan unggah ulang.');
        }

        if ($metadata['user_id'] !== $userId) {
            throw new RuntimeException('File preview Bulk Update bukan milik pengguna ini.');
        }

        if (! hash_equals($metadata['session_id'], $sessionId)) {
            throw new RuntimeException('File preview Bulk Update berasal dari sesi berbeda. Silakan unggah ulang.');
        }

        $actualHash = hash_file('sha256', $disk->path($xlsxPath));
        if (! is_string($actualHash) || ! hash_equals($metadata['sha256'], $actualHash)) {
            throw new RuntimeException('Integritas file preview Bulk Update tidak valid. Silakan unggah ulang.');
        }

        return $disk->path($xlsxPath);
    }

    private function prepareClaimSlot(string $token): void
    {
        $disk = Storage::disk('local');
        $claim = $this->readClaim($token);

        if ($claim === null) {
            $claimPath = $this->claimPath($token);

            if ($disk->exists($claimPath)) {
                $isStale = CarbonImmutable::now()->getTimestamp()
                    > $disk->lastModified($claimPath) + (self::CLAIM_LEASE_MINUTES * 60);

                if (! $isStale) {
                    throw new RuntimeException('File Bulk Update sedang atau sudah diproses. Unggah ulang untuk menjalankan update baru.');
                }

                $disk->delete($claimPath);
            }

            return;
        }

        if ($disk->exists($this->consumedPath($token))
            || $claim['state'] === 'applying'
            || ! $this->claimIsStale($token, $claim, CarbonImmutable::now()->getTimestamp())) {
            throw new RuntimeException('File Bulk Update sedang atau sudah diproses. Unggah ulang untuk menjalankan update baru.');
        }

        $disk->delete($this->claimPath($token));
    }

    /**
     * @param  array{claim_id: string, claimed_at: int, state: string}  $claim
     */
    private function writeClaim(string $token, array $claim): bool
    {
        try {
            return Storage::disk('local')->put(
                $this->claimPath($token),
                json_encode($claim, JSON_THROW_ON_ERROR),
            );
        } catch (JsonException) {
            return false;
        }
    }

    /** @return array{claim_id: string, claimed_at: int, state: string}|null */
    private function readClaim(string $token): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->claimPath($token);

        if (! $disk->exists($path)) {
            return null;
        }

        $contents = $disk->get($path);

        try {
            $claim = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $claim = null;
        }

        if (is_array($claim)
            && is_string($claim['claim_id'] ?? null)
            && preg_match('/^[A-Za-z0-9]{64}$/', $claim['claim_id']) === 1
            && is_int($claim['claimed_at'] ?? null)
            && in_array($claim['state'] ?? null, ['claimed', 'applying'], true)) {
            return $claim;
        }

        if (preg_match('/^[A-Za-z0-9]{64}$/', $contents) === 1) {
            return [
                'claim_id' => $contents,
                'claimed_at' => $disk->lastModified($path),
                'state' => 'claimed',
            ];
        }

        return null;
    }

    /**
     * @param  array{claim_id: string, claimed_at: int, state: string}  $claim
     */
    private function claimIsStale(string $token, array $claim, int $now): bool
    {
        return $now > $claim['claimed_at'] + (self::CLAIM_LEASE_MINUTES * 60);
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withOwnedClaimLock(
        string $token,
        string $claimId,
        callable $callback,
        bool $releaseLock = true,
        bool $ignoreInvalidClaim = false,
    ): void {
        $this->ensureValidToken($token);
        $activeClaim = $this->activeClaims[$token] ?? null;

        if ($activeClaim !== null && ! hash_equals($activeClaim['claim_id'], $claimId)) {
            if ($ignoreInvalidClaim) {
                return;
            }

            throw new RuntimeException('Claim file Bulk Update tidak valid atau sudah dikonsumsi.');
        }

        $lock = $activeClaim['handle'] ?? $this->openLock($token);
        $ownsActiveLock = $activeClaim !== null && hash_equals($activeClaim['claim_id'], $claimId);

        if (! $ownsActiveLock && ! flock($lock, LOCK_EX)) {
            fclose($lock);

            throw new RuntimeException('Gagal mengunci claim file Bulk Update.');
        }

        try {
            $claim = $this->readClaim($token);

            if ($claim === null || ! hash_equals($claimId, $claim['claim_id'])) {
                if ($ignoreInvalidClaim) {
                    return;
                }

                throw new RuntimeException('Claim file Bulk Update tidak valid atau sudah dikonsumsi.');
            }

            $callback();
        } finally {
            if ($releaseLock) {
                flock($lock, LOCK_UN);
                fclose($lock);
                unset($this->activeClaims[$token]);
            } elseif (! $ownsActiveLock) {
                $this->activeClaims[$token] = ['claim_id' => $claimId, 'handle' => $lock];
            }
        }
    }

    private function expiresAtForCleanup(string $token): ?int
    {
        $disk = Storage::disk('local');
        $metadataPath = $this->metadataPath($token);

        if ($disk->exists($metadataPath)) {
            try {
                $metadata = json_decode($disk->get($metadataPath), true, flags: JSON_THROW_ON_ERROR);

                if (is_array($metadata) && is_int($metadata['expires_at'] ?? null)) {
                    return $metadata['expires_at'];
                }
            } catch (JsonException) {
            }
        }

        $modifiedAt = collect($this->artifactPaths($token))
            ->filter(fn (string $path): bool => $disk->exists($path))
            ->map(fn (string $path): int => $disk->lastModified($path));

        if ($modifiedAt->isNotEmpty()) {
            return $modifiedAt->max() + (self::TTL_MINUTES * 60);
        }

        return $disk->exists($this->lockPath($token))
            ? $disk->lastModified($this->lockPath($token)) + (self::TTL_MINUTES * 60)
            : null;
    }

    /** @return resource */
    private function openLock(string $token)
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        $directoryLock = $this->openDirectoryLock();

        if (! flock($directoryLock, LOCK_EX)) {
            fclose($directoryLock);

            throw new RuntimeException('Gagal mengunci direktori artifact Bulk Update pegawai.');
        }

        $lock = fopen($disk->path($this->lockPath($token)), 'c+');
        flock($directoryLock, LOCK_UN);
        fclose($directoryLock);

        if ($lock === false) {
            throw new RuntimeException('Gagal membuka lease artifact Bulk Update pegawai.');
        }

        return $lock;
    }

    /** @return resource */
    private function openDirectoryLock()
    {
        $lock = fopen(Storage::disk('local')->path(self::DIRECTORY_LOCK), 'c+');

        if ($lock === false) {
            throw new RuntimeException('Gagal membuka lock direktori artifact Bulk Update pegawai.');
        }

        return $lock;
    }

    private function ensureValidToken(string $token): void
    {
        if (! $this->isValidToken($token)) {
            throw new RuntimeException('File preview Bulk Update tidak valid. Silakan unggah ulang.');
        }
    }

    private function isValidToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1;
    }

    /** @return list<string> */
    private function artifactPaths(string $token, bool $includeLock = false): array
    {
        $paths = [
            $this->xlsxPath($token),
            $this->metadataPath($token),
            $this->claimPath($token),
            $this->consumedPath($token),
            $this->resultPath($token),
            $this->resultHashPath($token),
        ];

        if ($includeLock) {
            $paths[] = $this->lockPath($token);
        }

        return $paths;
    }

    private function xlsxPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.xlsx';
    }

    private function metadataPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.json';
    }

    private function lockPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.lock';
    }

    private function claimPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.claim';
    }

    private function resultPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.result.json';
    }

    private function consumedPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.consumed';
    }

    private function resultHashPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.result.sha256';
    }
}
