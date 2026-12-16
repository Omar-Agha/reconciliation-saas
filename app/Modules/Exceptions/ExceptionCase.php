<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $configuration_id
 * @property string $purpose_code
 * @property string $kind
 * @property ?int $left_transaction_id
 * @property ?int $right_transaction_id
 * @property ?int $match_id
 * @property CaseStatus $status
 * @property int $version
 * @property ?Classification $classification
 * @property ?int $assignee_membership_id
 * @property ?int $assignee_user_id
 * @property CarbonImmutable $activity_at
 */
final class ExceptionCase extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['status' => CaseStatus::class, 'classification' => Classification::class, 'activity_at' => 'immutable_datetime'];
    }
}
