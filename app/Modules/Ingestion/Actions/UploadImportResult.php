<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Ingestion\Models\ImportBatch;

final readonly class UploadImportResult
{
    public function __construct(public ImportBatch $batch, public bool $created) {}
}
