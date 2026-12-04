<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\NormalizationExecution;
use Carbon\CarbonImmutable;

/** Safe status for an authorized member or the member who requested a mutation. */
final readonly class NormalizationProgress
{
    /** @param array{materialized_count:int, observed_count:int, conflict_count:int, rejected_count:int} $counts */
    private function __construct(
        public int $id,
        public int $sourceId,
        public int $batchId,
        public int $validationId,
        public int $sequence,
        public int $workRevision,
        public NormalizationStatus $status,
        public int $expectedRows,
        public array $counts,
        public ?NormalizationFailure $failure,
        public ?CarbonImmutable $publishedAt,
    ) {}

    /** @internal Pass only an already authorized execution. */
    public static function fromExecution(NormalizationExecution $execution): self
    {
        return new self(
            $execution->id, $execution->data_source_id, $execution->import_batch_id, $execution->import_validation_id,
            $execution->source_sequence, $execution->work_revision, $execution->status, $execution->expected_row_count,
            $execution->outcomeCounts(), $execution->failure_code, $execution->published_at,
        );
    }
}
