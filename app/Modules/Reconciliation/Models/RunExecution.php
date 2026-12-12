<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Operational coordination only. Never return this model from member reads.
 *
 * @property int $organization_id
 * @property int $run_id
 * @property int $actor_user_id
 * @property int $membership_id
 * @property int $revision
 * @property ExecutionState $state
 * @property ExecutionFailure|null $failure
 * @property int $progress
 * @property int $deliveries
 * @property int $claims
 * @property int $no_progress_failures
 * @property int|null $claim_progress
 * @property string|null $claim_token
 * @property string|null $delivery_id
 * @property CarbonImmutable|null $available_at
 * @property CarbonImmutable $due_at
 */
final class RunExecution extends Model
{
    protected $table = 'reconciliation_run_executions';

    protected $primaryKey = 'run_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $hidden = ['claim_token', 'delivery_id'];

    protected function casts(): array
    {
        return [
            'state' => ExecutionState::class, 'failure' => ExecutionFailure::class,
            'available_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<self> */
    public static function forRun(int $organizationId, int $runId): Builder
    {
        return self::query()->where('organization_id', $organizationId)->where('run_id', $runId);
    }
}
