<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Jobs;

use App\Modules\Ingestion\Actions\RunImportParse;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Tenancy\Jobs\EstablishTenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ParseImportBatch implements ShouldQueue
{
    use Queueable;

    public int $timeout = ParseLimits::JOB_TIMEOUT_SECONDS;

    public int $tries = 1;

    public function __construct(public readonly int $organizationId, public readonly int $batchId, public readonly int $revision)
    {
        $this->afterCommit();
    }

    /** @return list<EstablishTenantContext> */
    public function middleware(): array
    {
        return [new EstablishTenantContext($this->organizationId)];
    }

    public function handle(RunImportParse $parse): void
    {
        $parse->execute($this->batchId, $this->revision);
    }
}
