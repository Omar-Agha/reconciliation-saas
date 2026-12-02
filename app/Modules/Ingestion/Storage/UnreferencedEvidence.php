<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use App\Modules\Ingestion\Models\ImportBatch;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use League\Flysystem\FilesystemException;

final readonly class UnreferencedEvidence
{
    public function __construct(private EvidenceStorage $storage) {}

    public function lock(string $disk, string $key): void
    {
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->lockKey($disk, $key)]);
    }

    public function discard(string $disk, string $key, ?int $olderThan = null): bool
    {
        if (preg_match('#\Aoriginals/[1-9][0-9]*/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#', $key) !== 1) {
            return false;
        }

        try {
            return DB::transaction(function () use ($disk, $key, $olderThan): bool {
                $lock = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', [$this->lockKey($disk, $key)]);

                if ($lock->acquired !== true || ImportBatch::query()->where('storage_disk', $disk)->where('object_key', $key)->exists()) {
                    return false;
                }

                $adapter = $this->storage->disk($disk);

                return $adapter->fileExists($key)
                    && ($olderThan === null || $adapter->lastModified($key) < $olderThan)
                    && $adapter->delete($key);
            });
        } catch (EvidenceException|QueryException|FilesystemException) {
            Log::warning('An unreferenced import object could not be checked or removed.');

            return false;
        }
    }

    private function lockKey(string $disk, string $key): string
    {
        return 'ingestion-object:'.$disk.':'.$key;
    }
}
