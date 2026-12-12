<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Execution\ExecutionPage;
use App\Modules\Reconciliation\Financial\AppliedPage;
use App\Modules\Reconciliation\Financial\ApplyDecision;
use App\Modules\Reconciliation\Financial\CommitDecisions;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Financial\ProposalPage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\ClaimHistory;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Queries\CurrentMatchEvidence;
use LogicException;

/** Apply one page to the exact persisted run and its initiating member. */
final readonly class ApplyReconciliation
{
    public function __construct(
        private RunAuthority $authority,
        private ProposalPage $proposals,
        private CurrentMatchEvidence $evidence,
        private ClaimHistory $claims,
        private CommitDecisions $persistence,
        private RecordAuditEvent $audit,
    ) {}

    public function execute(User $actor, int $runId, ?ExecutionPage $page = null): AppliedPage
    {
        return $this->authority->forApply($actor, $runId, function (
            ReconciliationRun $run,
            User $member,
            Organization $organization,
            OrganizationMembership $membership,
            int $revision,
        ): AppliedPage {
            if ($run->matching_stage !== MatchingStage::Evaluated || $run->financial_stage === FinancialStage::Cancelled) {
                throw new LogicException('Apply requires a sealed evaluated run.');
            }
            if ($run->financial_stage === FinancialStage::AwaitingApply) {
                $run->forceFill(['financial_stage' => FinancialStage::Applying])->save();
                $this->audit->execute(AuditAction::ReconciliationApplyStarted, $run, $member, $organization, [
                    'purpose_code' => $run->purpose_code->value, 'membership_id' => $membership->id, 'role' => $membership->role->value,
                ]);

                return new AppliedPage(RunDetails::fromRun($run));
            }
            if ($run->financial_stage !== FinancialStage::Applying) {
                return new AppliedPage(RunDetails::fromRun($run));
            }

            $through = min($run->applied_left + ProposalPage::SIZE, $run->left_count);
            $proposals = $this->proposals->read($run, $through);
            $participants = [];
            foreach ($proposals as $proposal) {
                $participants[] = ['source' => $run->left_source_id, 'transaction' => $proposal->left, 'reference' => $proposal->reference];
                $participants[] = ['source' => $run->right_source_id, 'transaction' => $proposal->right, 'reference' => $proposal->reference];
            }

            $results = [];
            if ($participants !== []) {
                $live = $this->evidence->check($member, $run->left_source_id, $run->right_source_id, $participants);
                $matches = $this->claims->activeMatches($run->organization_id, $run->purpose_code, array_column($participants, 'transaction'));
                $decisions = [];
                foreach ($proposals as $proposal) {
                    $decisions[] = new ApplyDecision($proposal, $live['participants'][$proposal->left], $live['participants'][$proposal->right],
                        $matches[$proposal->left] ?? null, $matches[$proposal->right] ?? null);
                }
                $accepted = $this->persistence->write($run, $member, $organization, $membership, $revision, $live['boundary'], $decisions);
                foreach ($decisions as $decision) {
                    $results[] = [
                        'left' => $decision->proposal->left, 'right' => $decision->proposal->right,
                        'disposition' => $decision->disposition, 'matchId' => $accepted[$decision->proposal->left] ?? null,
                    ];
                }
            }
            $run->forceFill([
                'applied_left' => $through,
                'financial_stage' => $through === $run->left_count ? FinancialStage::Applied : FinancialStage::Applying,
            ])->save();

            return new AppliedPage(RunDetails::fromRun($run->refresh()), $results);
        }, $page);
    }
}
