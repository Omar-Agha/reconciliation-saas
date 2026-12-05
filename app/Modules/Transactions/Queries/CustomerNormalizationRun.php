<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\CustomerNormalizationState;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use Carbon\CarbonImmutable;

final readonly class CustomerNormalizationRun
{
    /** @param array{materialized_count:int,observed_count:int,conflict_count:int,rejected_count:int}|null $publishedCounts */
    public function __construct(
        public int $id,
        public int $sourceId,
        public string $sourceName,
        public int $batchId,
        public string $importName,
        public int $validationId,
        public int $validationRevision,
        public int $sourceSequence,
        public int $expectedRows,
        public int $processedRows,
        public CustomerNormalizationState $state,
        public ?NormalizationFailure $failure,
        public bool $poll,
        public ?int $blockingId,
        public TransactionIdentityMode $mode,
        public int $contractVersion,
        public int $parserVersion,
        public int $parseRevision,
        public int $evaluatorVersion,
        public ?int $mappingVersion,
        public int $normalizerVersion,
        public int $catalogVersion,
        public int $requestedBy,
        public CarbonImmutable $requestedAt,
        public ?int $attestedBy,
        public ?CarbonImmutable $attestedAt,
        public ?CarbonImmutable $publishedAt,
        public ?array $publishedCounts,
        public ?int $fallbackCount,
    ) {}

    public function percentage(): int
    {
        return intdiv($this->processedRows * 100, $this->expectedRows);
    }
}
