<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;

final readonly class ImportReprocessingQuery
{
    public function __construct(private ImportBatchQuery $batches) {}

    /** @return array{request_id:string, status:string, base_revision:?int, target_version:?int, workflow_revision:int, work_revision:?int, failure_code:?string, delivery:?string}|null */
    public function find(User $actor, int $sourceId, int $batchId): ?array
    {
        $batch = $this->batches->forActor($actor)->where('data_source_id', $sourceId)->findOrFail($batchId);

        return $this->forScopedBatch($batch);
    }

    /** @return array{request_id:string, status:string, base_revision:?int, target_version:?int, workflow_revision:int, work_revision:?int, failure_code:?string, delivery:?string}|null */
    public function forScopedBatch(ImportBatch $batch): ?array
    {
        if ($batch->reprocess_request_id === null) {
            return null;
        }

        $delivery = $batch->status === ImportBatchStatus::Parsing ? match (true) {
            $batch->parse_lease_until?->isFuture() === true => 'active',
            $batch->parse_attempts > 0 && $batch->parse_lease_until === null && $batch->parse_due_at?->isFuture() === true => 'retry_pending',
            default => 'waiting',
        } : null;

        return [
            'request_id' => $batch->reprocess_request_id,
            'status' => $batch->status->value,
            'base_revision' => $batch->reprocess_base_revision,
            'target_version' => $batch->reprocess_parser_version,
            'workflow_revision' => $batch->processing_revision,
            'work_revision' => $batch->reprocess_revision,
            'delivery' => $delivery,
            'failure_code' => $batch->failure_code?->value,
        ];
    }
}
