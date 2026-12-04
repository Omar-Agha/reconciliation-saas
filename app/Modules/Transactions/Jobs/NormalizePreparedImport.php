<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Jobs;

use App\Modules\Tenancy\Jobs\EstablishTenantContext;
use App\Modules\Transactions\Actions\RunNormalization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class NormalizePreparedImport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 2;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $executionId,
        public readonly int $workRevision,
    ) {
        $this->afterCommit();
    }

    /** @return list<EstablishTenantContext> */
    public function middleware(): array
    {
        return [new EstablishTenantContext($this->organizationId)];
    }

    public function handle(RunNormalization $worker): void
    {
        $worker->execute($this->organizationId, $this->executionId, $this->workRevision);
    }
}
