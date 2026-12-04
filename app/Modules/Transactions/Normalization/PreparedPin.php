<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

/** Exact immutable evidence identity shared by attestation and interpreted row input. */
final readonly class PreparedPin
{
    public function __construct(
        public int $organizationId,
        public int $sourceId,
        public int $batchId,
        public int $validationId,
        public int $parsingRevision,
        public int $evaluatorVersion,
    ) {}
}
