<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Execution\ExecutionPage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use LogicException;

/** Advance one report page, publishing its immutable summary only at the final checkpoint. */
final readonly class FinalizeReconciliation
{
    private const int PAGE = 64;

    public function __construct(private RunAuthority $authority, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $runId, ?ExecutionPage $page = null): RunDetails
    {
        return $this->authority->forRun($actor, $runId, function (
            ReconciliationRun $run,
            User $member,
            Organization $organization,
            OrganizationMembership $membership,
        ): RunDetails {
            if ($run->financial_stage === FinancialStage::Completed) {
                return RunDetails::fromRun($run);
            }
            if ($run->financial_stage === FinancialStage::Applied) {
                $run->forceFill(['financial_stage' => FinancialStage::Reporting])->save();

                return RunDetails::fromRun($run);
            }
            if ($run->financial_stage !== FinancialStage::Reporting) {
                throw new LogicException('Report finalization requires a completed Apply prefix.');
            }

            $left = $run->reported_left;
            $right = $run->reported_right;
            if ($left < $run->left_count) {
                $left = min($left + self::PAGE, $run->left_count);
            } else {
                $right = min($right + self::PAGE, $run->right_count);
            }

            $sealed = $left === $run->left_count && $right === $run->right_count;
            if ($sealed) {
                $this->audit->execute(AuditAction::ReconciliationRunCompleted, $run, $member, $organization, [
                    'purpose_code' => $run->purpose_code->value,
                    'left_count' => $run->left_count, 'right_count' => $run->right_count,
                    'accepted_count' => $run->accepted_count, 'withheld_count' => $run->withheld_count,
                    'membership_id' => $membership->id, 'role' => $membership->role->value,
                ]);
            }
            $run->forceFill([
                'reported_left' => $left,
                'reported_right' => $right,
                'financial_stage' => $sealed ? FinancialStage::Completed : FinancialStage::Reporting,
            ])->save();

            return RunDetails::fromRun($run->refresh());
        }, $page);
    }
}
