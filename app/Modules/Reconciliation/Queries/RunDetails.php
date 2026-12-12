<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunFailure;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use Carbon\CarbonImmutable;

/** @phpstan-type Side array{sourceId:int,role:SourceRole,cutoff:int,from:string,through:string,count:int,done:bool} */
final readonly class RunDetails
{
    /**
     * @param  Side  $left
     * @param  Side  $right
     */
    public function __construct(
        public int $id,
        public int $organizationId,
        public int $configurationId,
        public int $configurationVersionId,
        public ReconciliationPurpose $purpose,
        public int $allocationRevision,
        public array $left,
        public array $right,
        public ?string $currencyCode,
        public int $strategyVersion,
        public int $engineVersion,
        public int $projectionEdition,
        public int $limitVersion,
        public int $initiatedBy,
        public int $initiatedMembershipId,
        public OrganizationRole $initiatedRole,
        public CarbonImmutable $admittedAt,
        public RunStage $stage,
        public ?RunFailure $failure,
        public MatchingStage $matchingStage,
        public int $searchedLeft,
        public int $searchedRight,
        public int $evaluatedLeft,
        public int $evaluatedRight,
        public FinancialStage $financialStage,
        public int $appliedLeft,
        public int $acceptedCount,
        public int $withheldCount,
        public int $reportedLeft,
        public int $reportedRight,
        public ?CarbonImmutable $completedAt,
    ) {}

    /** @internal Pass only a scoped run. */
    public static function fromRun(ReconciliationRun $run): self
    {
        return new self(
            $run->id, $run->organization_id, $run->configuration_id, $run->configuration_version_id,
            $run->purpose_code, $run->allocation_revision, $run->side(RunSide::Left), $run->side(RunSide::Right),
            $run->currency_code, $run->strategy_version, $run->engine_version, $run->projection_edition,
            $run->limit_version, $run->initiated_by_user_id, $run->initiated_membership_id,
            $run->initiated_role, $run->admitted_at, $run->stage, $run->failure_code,
            $run->matching_stage, $run->searched_left, $run->searched_right, $run->evaluated_left, $run->evaluated_right,
            $run->financial_stage ?? FinancialStage::AwaitingApply,
            $run->applied_left ?? 0, $run->accepted_count ?? 0, $run->withheld_count ?? 0,
            $run->reported_left ?? 0, $run->reported_right ?? 0, $run->completed_at,
        );
    }
}
