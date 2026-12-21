<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class EmployeeImportArtifactService
{
    public const TTL_MINUTES = 30;

    public const CLEANUP_GRACE_MINUTES = 10;

    private const DIRECTORY = 'employee-imports';

    public function create(string $sourcePath, int $userId, string $sessionId, ?string $contextHash = null): string
    {
        $token = Str::random(64);
        $artifactPath = $this->artifactPath($token);
        $contents = file_get_contents($sourcePath);

        if (! is_string($contents)
            || ! Storage::disk('local')->put($artifactPath, Crypt::encryptString($contents))) {
            throw new EmployeeImportArtifactException('Gagal menyimpan file preview secara aman. Silakan unggah ulang.');
        }

        $expiresAt = CarbonImmutable::now()->addMinutes(self::TTL_MINUTES);
        $metadata = [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'expires_at' => $expiresAt->getTimestamp(),
            'sha256' => hash_file('sha256', Storage::disk('local')->path($artifactPath)),
            'context_hash' => $contextHash,
        ];

        try {
            $stored = Storage::disk('local')->put(
                $this->metadataPath($token),
                json_encode($metadata, JSON_THROW_ON_ERROR),
            );
        } catch (JsonException) {
            $stored = false;
        }

        if (! $stored) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('Gagal mengikat file preview ke sesi pengguna. Silakan unggah ulang.');
        }

        if (! Storage::disk('local')->put($this->lockPath($token), '')) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('Gagal menyiapkan lease file preview. Silakan unggah ulang.');
        }

        return $token;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(string, ?string): TReturn  $callback
     * @return TReturn
     */
    public function withArtifact(
        string $token,
        int $userId,
        string $sessionId,
        Closure $callback,
        bool $consume = false,
    ): mixed {
        $this->ensureValidToken($token);
        $lock = $this->openLock($token);

        if (! flock($lock, LOCK_EX)) {
            fclose($lock);

            throw new EmployeeImportArtifactException('File preview sedang diproses. Silakan coba kembali.');
        }

        try {
            $encryptedPath = $this->resolve($token, $userId, $sessionId);

            if ($consume) {
                $this->markConsumed($token);
            }

            $encryptedContents = file_get_contents($encryptedPath);

            if (! is_string($encryptedContents)) {
                throw new EmployeeImportArtifactException('File preview tidak dapat dibaca. Silakan unggah ulang.');
            }

            try {
                $contents = Crypt::decryptString($encryptedContents);
            } catch (\Throwable) {
                $this->delete($token);

                throw new EmployeeImportArtifactException('Enkripsi file preview tidak valid. Silakan unggah ulang.');
            }

            $temporaryPath = tempnam(sys_get_temp_dir(), 'annur-employee-import-decrypted-');
            if ($temporaryPath === false || file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
                throw new EmployeeImportArtifactException('File preview tidak dapat disiapkan. Silakan unggah ulang.');
            }
            chmod($temporaryPath, 0600);

            try {
                return $callback($temporaryPath, $this->contextHash($token));
            } finally {
                @unlink($temporaryPath);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function resolve(string $token, int $userId, string $sessionId): string
    {
        $this->ensureValidToken($token);

        $disk = Storage::disk('local');
        $metadataPath = $this->metadataPath($token);
        $artifactPath = $this->artifactPath($token);

        if (! $disk->exists($metadataPath) || ! $disk->exists($artifactPath)) {
            throw new EmployeeImportArtifactException('File preview sudah digunakan atau tidak tersedia. Silakan unggah ulang.');
        }

        try {
            $metadata = json_decode($disk->get($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('Metadata file preview tidak valid. Silakan unggah ulang.');
        }

        if (! is_array($metadata) || ! is_int($metadata['expires_at'] ?? null)) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('Metadata file preview tidak lengkap. Silakan unggah ulang.');
        }

        if (is_int($metadata['consumed_at'] ?? null)) {
            throw new EmployeeImportArtifactException('File preview sudah digunakan. Silakan unggah ulang.');
        }

        if ($metadata['expires_at'] < CarbonImmutable::now()->getTimestamp()) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('File preview sudah kedaluwarsa. Silakan unggah ulang.');
        }

        if (($metadata['user_id'] ?? null) !== $userId) {
            throw new EmployeeImportArtifactException('File preview bukan milik pengguna ini.');
        }

        if (! is_string($metadata['session_id'] ?? null) || ! hash_equals($metadata['session_id'], $sessionId)) {
            throw new EmployeeImportArtifactException('File preview berasal dari sesi yang berbeda. Silakan unggah ulang.');
        }

        $actualHash = hash_file('sha256', $disk->path($artifactPath));

        if (! is_string($metadata['sha256'] ?? null) || ! is_string($actualHash) || ! hash_equals($metadata['sha256'], $actualHash)) {
            $this->delete($token);

            throw new EmployeeImportArtifactException('Integritas file preview tidak valid. Silakan unggah ulang.');
        }

        return $disk->path($artifactPath);
    }

    public function delete(string $token): void
    {
        if (preg_match('/^[A-Za-z0-9]{64}$/', $token) !== 1) {
            return;
        }

        Storage::disk('local')->delete([
            $this->artifactPath($token),
            $this->metadataPath($token),
        ]);
    }

    public function cleanupExpired(): int
    {
        $disk = Storage::disk('local');
        $now = CarbonImmutable::now()->getTimestamp();
        $tokens = collect($disk->files(self::DIRECTORY))
            ->map(fn (string $path): string => pathinfo($path, PATHINFO_FILENAME))
            ->filter(fn (string $token): bool => preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1)
            ->unique();
        $deletedFiles = 0;

        foreach ($tokens as $token) {
            $lock = $this->openLock($token);

            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);

                continue;
            }

            $shouldDelete = false;

            try {
                $metadata = $this->metadataForCleanup($token);

                if ($this->hasValidCleanupMetadata($metadata)) {
                    $shouldDelete = $now > $metadata['expires_at'] + (self::CLEANUP_GRACE_MINUTES * 60);
                } else {
                    $latestModifiedAt = $this->latestModifiedAt($token);
                    $shouldDelete = $latestModifiedAt !== null
                        && $latestModifiedAt + ((self::TTL_MINUTES + self::CLEANUP_GRACE_MINUTES) * 60) < $now;
                }

                if ($shouldDelete) {
                    $paths = array_values(array_filter([
                        $this->artifactPath($token),
                        $this->metadataPath($token),
                    ], fn (string $path): bool => $disk->exists($path)));
                    $disk->delete($paths);
                    $deletedFiles += count($paths);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }

            if ($shouldDelete) {
                if ($disk->exists($this->lockPath($token))) {
                    $disk->delete($this->lockPath($token));
                    $deletedFiles++;
                }
            }
        }

        return $deletedFiles;
    }

    private function ensureValidToken(string $token): void
    {
        if (preg_match('/^[A-Za-z0-9]{64}$/', $token) !== 1) {
            throw new EmployeeImportArtifactException('File preview tidak valid. Silakan unggah ulang.');
        }
    }

    /** @return resource */
    private function openLock(string $token)
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        $lock = fopen($disk->path($this->lockPath($token)), 'c+');

        if ($lock === false) {
            throw new RuntimeException('Gagal membuka lease artifact import pegawai.');
        }

        return $lock;
    }

    /** @return array<string, mixed>|null */
    private function metadataForCleanup(string $token): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->metadataPath($token);

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            $metadata = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($metadata) ? $metadata : null;
    }

    private function latestModifiedAt(string $token): ?int
    {
        $disk = Storage::disk('local');
        $artifactPaths = [$this->artifactPath($token), $this->metadataPath($token)];
        $modifiedAt = collect($artifactPaths)
            ->filter(fn (string $path): bool => $disk->exists($path))
            ->map(fn (string $path): int => $disk->lastModified($path));

        if ($modifiedAt->isNotEmpty()) {
            return $modifiedAt->max();
        }

        return $disk->exists($this->lockPath($token))
            ? $disk->lastModified($this->lockPath($token))
            : null;
    }

    /** @param array<string, mixed>|null $metadata */
    private function hasValidCleanupMetadata(?array $metadata): bool
    {
        return is_array($metadata)
            && is_int($metadata['user_id'] ?? null)
            && is_string($metadata['session_id'] ?? null)
            && is_int($metadata['expires_at'] ?? null)
            && is_string($metadata['sha256'] ?? null);
    }

    private function artifactPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.bin';
    }

    private function contextHash(string $token): ?string
    {
        $metadata = $this->metadataForCleanup($token);
        $contextHash = $metadata['context_hash'] ?? null;

        return is_string($contextHash) && $contextHash !== '' ? $contextHash : null;
    }

    private function markConsumed(string $token): void
    {
        $disk = Storage::disk('local');
        $metadataPath = $this->metadataPath($token);
        $metadata = $this->metadataForCleanup($token);

        if (! is_array($metadata) || is_int($metadata['consumed_at'] ?? null)) {
            throw new EmployeeImportArtifactException('File preview sudah digunakan. Silakan unggah ulang.');
        }

        $metadata['consumed_at'] = CarbonImmutable::now()->getTimestamp();

        try {
            $stored = $disk->put($metadataPath, json_encode($metadata, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            $stored = false;
        }

        if (! $stored) {
            throw new EmployeeImportArtifactException('Status file preview tidak dapat disimpan. Silakan unggah ulang.');
        }
    }

    private function metadataPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.json';
    }

    private function lockPath(string $token): string
    {
        return self::DIRECTORY.'/'.$token.'.lock';
    }
}
