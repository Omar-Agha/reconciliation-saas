<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use LogicException;

final readonly class CancelReconciliation
{
    public function __construct(private RunAuthority $authority, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $runId): RunDetails
    {
        return $this->authority->forRun($actor, $runId, function (
            ReconciliationRun $run,
            User $member,
            Organization $organization,
            OrganizationMembership $membership,
        ): RunDetails {
            if ($run->financial_stage === FinancialStage::Cancelled) {
                return RunDetails::fromRun($run);
            }
            if ($run->financial_stage !== FinancialStage::AwaitingApply || $run->stage === RunStage::Failed) {
                throw new LogicException('Only a pending reconciliation run can be cancelled.');
            }

            $run->forceFill(['financial_stage' => FinancialStage::Cancelled])->save();
            $this->audit->execute(AuditAction::ReconciliationRunCancelled, $run, $member, $organization, [
                'purpose_code' => $run->purpose_code->value, 'membership_id' => $membership->id, 'role' => $membership->role->value,
            ]);

            return RunDetails::fromRun($run);
        }, cancelling: true);
    }
}
