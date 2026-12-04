<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Models;

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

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
