<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Console;

use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Ingestion\Storage\UnreferencedEvidence;
use Illuminate\Console\Command;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;

final class PruneUnreferencedImportObjects extends Command
{
    protected $signature = 'ingestion:prune-orphans {--disk= : A configured private ingestion disk}';

    protected $description = 'Remove old, unregistered candidates from private ingestion storage';

    public function handle(EvidenceStorage $storage, UnreferencedEvidence $orphans): int
    {
        $disk = (string) ($this->option('disk') ?: config('ingestion.disk'));
        $cutoff = now()->timestamp - max(60, (int) config('ingestion.orphan_grace_seconds'));
        $removed = 0;

        try {
            foreach ($storage->disk($disk)->getDriver()->listContents('originals', true) as $entry) {
                if ($entry instanceof FileAttributes && $entry->lastModified() < $cutoff
                    && $orphans->discard($disk, $entry->path(), $cutoff)) {
                    $removed++;

                    if ($removed >= 100) {
                        break;
                    }
                }
            }
        } catch (EvidenceException|FilesystemException) {
            $this->error('Unable to inspect the private ingestion disk.');

            return self::FAILURE;
        }

        $this->info("Removed {$removed} unreferenced upload objects.");

        return self::SUCCESS;
    }
}
