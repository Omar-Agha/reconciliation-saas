<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Models;

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @internal Access from authorized Transactions actions only.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $import_batch_id
 * @property int $parsing_revision
 * @property int $import_validation_id
 * @property int $source_sequence
 * @property int $normalizer_version
 * @property int $catalog_version
 * @property int $requested_by_user_id
 * @property CarbonImmutable $requested_at
 * @property int|null $mapping_attested_by_user_id
 * @property CarbonImmutable|null $mapping_attested_at
 * @property int $expected_row_count
 * @property NormalizationStatus $status
 * @property int $work_revision
 * @property CarbonImmutable|null $available_at
 * @property CarbonImmutable|null $next_dispatch_at
 * @property string|null $lease_token
 * @property CarbonImmutable|null $lease_until
 * @property int|null $claim_start_position
 * @property int $consecutive_failures
 * @property int $last_source_position
 * @property bool $input_exhausted
 * @property int $materialized_count
 * @property int $observed_count
 * @property int $conflict_count
 * @property int $rejected_count
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $failed_at
 * @property NormalizationFailure|null $failure_code
 */
final class NormalizationExecution extends Model
{
    public $timestamps = false;

    protected $visible = ['id', 'status', 'published_at'];

    /** @param Builder<self> $query */
    public function scopeSourceHead(Builder $query): void
    {
        $query->whereNotExists(function (QueryBuilder $previous): void {
            $previous->selectRaw('1')->from('normalization_executions as predecessor')
                ->whereColumn('predecessor.organization_id', 'normalization_executions.organization_id')
                ->whereColumn('predecessor.data_source_id', 'normalization_executions.data_source_id')
                ->whereColumn('predecessor.source_sequence', '<', 'normalization_executions.source_sequence')
                ->whereRaw("predecessor.status IN ('pending', 'processing', 'failed')");
        });
    }

    /** @return array{materialized_count:int, observed_count:int, conflict_count:int, rejected_count:int} */
    public function outcomeCounts(): array
    {
        return [
            'materialized_count' => $this->materialized_count,
            'observed_count' => $this->observed_count,
            'conflict_count' => $this->conflict_count,
            'rejected_count' => $this->rejected_count,
        ];
    }

    protected function casts(): array
    {
        return [
            'status' => NormalizationStatus::class,
            'requested_at' => 'immutable_datetime',
            'mapping_attested_at' => 'immutable_datetime',
            'available_at' => 'immutable_datetime',
            'next_dispatch_at' => 'immutable_datetime',
            'lease_until' => 'immutable_datetime',
            'input_exhausted' => 'boolean',
            'published_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'failure_code' => NormalizationFailure::class,
        ];
    }
}
