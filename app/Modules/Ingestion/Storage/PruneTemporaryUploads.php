<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use Illuminate\Support\Facades\Storage;

final class PruneTemporaryUploads
{
    public function __invoke(): void
    {
        $disk = Storage::disk('ingestion-temporary');
        $cutoff = now()->subDay()->getTimestamp();
        $removed = 0;
        foreach ($disk->getDriver()->listContents('uploads', true) as $entry) {
            if ($entry->isFile() && ($entry->lastModified() ?? PHP_INT_MAX) < $cutoff && $disk->delete($entry->path())) {
                if (++$removed >= 1000) {
                    break;
                }
            }
        }
    }
}
