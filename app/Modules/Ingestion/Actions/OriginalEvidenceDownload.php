<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

final readonly class OriginalEvidenceDownload
{
    /** @param resource $stream */
    public function __construct(public mixed $stream, public string $filename, public int $bytes) {}
}
