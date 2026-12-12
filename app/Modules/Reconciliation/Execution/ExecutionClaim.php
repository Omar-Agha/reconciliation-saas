<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

/** @internal Transaction authorization resolved from PostgreSQL, never serialized onto the queue. */
final readonly class ExecutionClaim
{
    public function __construct(
        public int $organizationId,
        public int $runId,
        public int $revision,
        public string $token,
    ) {}
}
