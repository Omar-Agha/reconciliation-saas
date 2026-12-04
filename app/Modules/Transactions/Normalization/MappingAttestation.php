<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use Carbon\CarbonImmutable;

/** In-memory operator assurance for the exact immutable validation. */
final readonly class MappingAttestation
{
    public function __construct(
        public PreparedPin $pin,
        public int $sourceContractId,
        public int $sourceContractVersion,
        public ?int $mappingVersionId,
        public int $externalIdentifierColumn,
        public int $actorId,
        public CarbonImmutable $attestedAt,
    ) {}
}
