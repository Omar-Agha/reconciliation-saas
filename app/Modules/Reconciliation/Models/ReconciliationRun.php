<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunFailure;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Transactions\Queries\PublishedInputBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Use the scoped admission, loading and read contracts.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $configuration_id
 * @property int $configuration_version_id
 * @property ReconciliationPurpose $purpose_code
 * @property int $left_source_id
 * @property int $right_source_id
 * @property SourceRole $left_role
 * @property SourceRole $right_role
 * @property int $left_cutoff
 * @property int $right_cutoff
 * @property int $allocation_revision
 * @property string $left_from
 * @property string $left_through
 * @property string $right_from
 * @property string $right_through
 * @property string|null $currency_code
 * @property int $strategy_version
 * @property int $engine_version
 * @property int $projection_edition
 * @property int $limit_version
 * @property int $initiated_by_user_id
 * @property int $initiated_membership_id
 * @property OrganizationRole $initiated_role
 * @property CarbonImmutable $admitted_at
 * @property string $request_fingerprint
 * @property RunStage $stage
 * @property RunFailure|null $failure_code
 * @property int $left_count
 * @property int $right_count
 * @property string|null $left_cursor_date
 * @property string|null $right_cursor_date
 * @property int|null $left_cursor_id
 * @property int|null $right_cursor_id
 * @property bool $left_done
 * @property bool $right_done
 * @property MatchingStage $matching_stage
 * @property int $searched_left
 * @property int $searched_right
 * @property int $evaluated_left
 * @property int $evaluated_right
 * @property FinancialStage $financial_stage
 * @property int $applied_left
 * @property int $accepted_count
 * @property int $withheld_count
 * @property int $reported_left
 * @property int $reported_right
 * @property array<string, array{records:int,primary_minor:string,discrepancies:int,signed_delta_minor:string,absolute_delta_minor:string}> $report_buckets
 * @property CarbonImmutable|null $completed_at
 */
final class ReconciliationRun extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'purpose_code' => ReconciliationPurpose::class,
            'left_role' => SourceRole::class,
            'right_role' => SourceRole::class,
            'initiated_role' => OrganizationRole::class,
            'admitted_at' => 'immutable_datetime',
            'stage' => RunStage::class,
            'failure_code' => RunFailure::class,
            'matching_stage' => MatchingStage::class,
            'financial_stage' => FinancialStage::class,
            'report_buckets' => 'array',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function publishedBoundary(): PublishedInputBoundary
    {
        return new PublishedInputBoundary($this->organization_id, [
            $this->left_source_id => $this->left_cutoff,
            $this->right_source_id => $this->right_cutoff,
        ]);
    }

    /** @return array{sourceId:int,role:SourceRole,cutoff:int,from:string,through:string,count:int,done:bool} */
    public function side(RunSide $side): array
    {
        return match ($side) {
            RunSide::Left => [
                'sourceId' => $this->left_source_id, 'role' => $this->left_role, 'cutoff' => $this->left_cutoff,
                'from' => $this->left_from, 'through' => $this->left_through, 'count' => $this->left_count, 'done' => $this->left_done,
            ],
            RunSide::Right => [
                'sourceId' => $this->right_source_id, 'role' => $this->right_role, 'cutoff' => $this->right_cutoff,
                'from' => $this->right_from, 'through' => $this->right_through, 'count' => $this->right_count, 'done' => $this->right_done,
            ],
        };
    }

    /** @return array{date:string,id:int}|null */
    public function cursor(RunSide $side): ?array
    {
        [$date, $id] = $side === RunSide::Left
            ? [$this->left_cursor_date, $this->left_cursor_id]
            : [$this->right_cursor_date, $this->right_cursor_id];

        return $date === null || $id === null ? null : ['date' => $date, 'id' => $id];
    }
}
