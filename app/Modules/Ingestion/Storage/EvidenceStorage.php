<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Models\ImportBatch;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

final class EvidenceStorage
{
    /** @param resource $stream */
    public function write(string $disk, string $key, $stream, EvidenceDigest $expected): void
    {
        $adapter = $this->disk($disk);

        try {
            if ($adapter->fileExists($key) || ! $adapter->writeStream($key, $stream, ['visibility' => 'private'])) {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }
        } catch (FilesystemException) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }

        $this->verifyObject($disk, $key, $expected->bytes, $expected->sha256);
    }

    public function verify(ImportBatch $batch): void
    {
        $this->verifyObject($batch->storage_disk, $batch->object_key, $batch->file_size, $batch->file_sha256);
    }

    /**
     * @param  (Closure(): void)|null  $checkpoint
     * @param  resource|null  $copy
     * @return resource
     */
    public function verifiedSnapshot(ImportBatch $batch, ?Closure $checkpoint = null, $copy = null)
    {
        $copy ??= tmpfile();

        if ($copy === false) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }

        try {
            $this->verifyObject($batch->storage_disk, $batch->object_key, $batch->file_size, $batch->file_sha256, $copy, $checkpoint);

            if (! rewind($copy)) {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }

            return $copy;
        } catch (\Throwable $exception) {
            fclose($copy);

            throw $exception;
        }
    }

    /**
     * @param  resource|null  $copy
     * @param  (Closure(): void)|null  $checkpoint
     */
    private function verifyObject(string $disk, string $key, int $size, string $sha256, $copy = null, ?Closure $checkpoint = null): void
    {
        $adapter = $this->disk($disk);

        try {
            if (! $adapter->fileExists($key)) {
                throw new EvidenceException(EvidenceFailure::Missing);
            }

            $stream = $adapter->readStream($key);
        } catch (FilesystemException) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }

        if (! is_resource($stream)) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }

        try {
            EvidenceDigest::read($stream, $size, $copy, $checkpoint)->assertMatches($size, $sha256);
        } finally {
            fclose($stream);
        }
    }

    public function disk(string $disk): FilesystemAdapter
    {
        $settings = config('filesystems.disks.'.$disk);

        if (! is_array($settings) || ($settings['visibility'] ?? null) !== Filesystem::VISIBILITY_PRIVATE
            || ($settings['serve'] ?? false) || ! in_array($settings['driver'] ?? null, ['local', 's3'], true)) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }

        if ($settings['driver'] === 'local') {
            $configuredRoot = $settings['root'] ?? null;

            if (! is_string($configuredRoot) || $configuredRoot === '') {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }

            $root = realpath($configuredRoot) ?: $configuredRoot;

            foreach ([public_path(), storage_path('app/public')] as $publicRoot) {
                $publicRoot = rtrim(realpath($publicRoot) ?: $publicRoot, '/');

                if ($root === $publicRoot || str_starts_with($root, $publicRoot.'/')) {
                    throw new EvidenceException(EvidenceFailure::Unreadable);
                }
            }
        }

        try {
            return Storage::disk($disk);
        } catch (FilesystemException|\InvalidArgumentException) {
            throw new EvidenceException(EvidenceFailure::Unreadable);
        }
    }
}
