<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use App\Models\User;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ExecutionLifecycle
{
    public function __construct(private RunAuthority $authority, private ExecutionTransaction $transactions) {}

    /** @return Builder<RunExecution> */
    public function delivery(int $organizationId, int $runId, int $revision, string $deliveryId): Builder
    {
        return RunExecution::forRun($organizationId, $runId)
            ->where('revision', $revision)->where('delivery_id', $deliveryId)->where('state', ExecutionState::Pending->value)
            ->whereRaw('available_at <= clock_timestamp() AND due_at > clock_timestamp()');
    }

    public function claim(User $actor, int $organizationId, int $runId, int $revision, string $deliveryId): ?ExecutionClaim
    {
        return $this->authority->mutate($actor, function (
            Organization $organization, User $member, OrganizationMembership $membership,
        ) use ($organizationId, $runId, $revision, $deliveryId): ?ExecutionClaim {
            if ($organization->id !== $organizationId) {
                throw new AuthorizationException;
            }
            $run = ReconciliationRun::query()->where('organization_id', $organizationId)
                ->lock('for no key update')->find($runId);
            if ($run === null || ProcessingStage::forRun($run) === null) {
                return null;
            }

            $pending = $this->delivery($organizationId, $runId, $revision, $deliveryId)->lock('for no key update')->first();
            if ($pending === null) {
                return null;
            }
            if ($pending->actor_user_id !== $member->id || $pending->membership_id !== $membership->id) {
                throw new AuthorizationException;
            }
            $failure = ExecutionVersions::policyFailure($run);
            if ($failure !== null) {
                $this->release($pending, $failure);

                return null;
            }

            $token = (string) Str::uuid();
            $claimed = DB::update(<<<'SQL'
                WITH moment AS MATERIALIZED (SELECT clock_timestamp() AS now)
                UPDATE reconciliation_run_executions e
                SET state = 'processing', delivery_id = NULL, claim_token = ?::uuid,
                    claim_progress = progress, claims = claims + 1, claimed_at = moment.now,
                    lease_until = moment.now + make_interval(secs => ?), due_at = moment.now + make_interval(secs => ?)
                FROM moment
                WHERE (e.organization_id,e.run_id,e.revision,e.delivery_id) = (?,?,?,?::uuid)
                    AND e.state = 'pending' AND e.due_at > moment.now AND e.available_at <= moment.now
                SQL, [$token, ExecutionTiming::LEASE_SECONDS, ExecutionTiming::LEASE_SECONDS, $organizationId, $runId, $revision, $deliveryId]);

            return $claimed === 1 ? new ExecutionClaim($organizationId, $runId, $revision, $token) : null;
        });
    }

    public function page(ExecutionClaim $claim): ?ExecutionPage
    {
        $run = ReconciliationRun::query()->join('reconciliation_run_executions as e', fn ($join) => $join
            ->on('e.organization_id', 'reconciliation_runs.organization_id')->on('e.run_id', 'reconciliation_runs.id'))
            ->where('e.organization_id', $claim->organizationId)->where('e.run_id', $claim->runId)
            ->where('e.revision', $claim->revision)->where('e.claim_token', $claim->token)
            ->where('e.state', ExecutionState::Processing->value)->whereRaw('e.lease_until > clock_timestamp()')
            ->first(['reconciliation_runs.stage', 'reconciliation_runs.matching_stage', 'reconciliation_runs.financial_stage', 'e.progress']);
        if ($run === null) {
            return null;
        }
        $stage = ProcessingStage::forRun($run);

        return $stage === null ? null : new ExecutionPage($claim, $stage, (int) $run->getAttribute('progress'));
    }

    /** @return Builder<RunExecution> */
    public function live(ExecutionClaim $claim): Builder
    {
        return RunExecution::forRun($claim->organizationId, $claim->runId)
            ->where('revision', $claim->revision)->where('claim_token', $claim->token)
            ->where('state', ExecutionState::Processing->value)->whereRaw('lease_until > clock_timestamp()');
    }

    public function finish(ExecutionClaim $claim, ?ExecutionFailure $failure = null): bool
    {
        return $this->transactions->run(function () use ($claim, $failure): bool {
            $execution = $this->live($claim)->lock('for no key update')->first();
            if ($execution === null || ! $this->live($claim)->exists()) {
                return false;
            }

            return $this->release($execution, $failure);
        });
    }

    /**
     * Release a row locked by the lifecycle or the due dispatcher. Only this narrow state change
     * is available to recovery without the current member.
     */
    public function release(RunExecution $execution, ?ExecutionFailure $failure): bool
    {
        $didProgress = $execution->claim_progress !== null && $execution->progress > $execution->claim_progress;
        $failures = $didProgress ? 0 : $execution->no_progress_failures;
        if ($failure?->automaticRetry() && ! $didProgress) {
            $failures++;
        }
        $state = match (true) {
            $failure === ExecutionFailure::AuthorityLost => ExecutionState::Blocked,
            $failure !== null && ! $failure->automaticRetry(), $failures >= ExecutionTiming::MAX_NO_PROGRESS_FAILURES => ExecutionState::Failed,
            default => ExecutionState::Pending,
        };
        $backoff = $failure?->automaticRetry() && $state === ExecutionState::Pending
            ? (ExecutionTiming::BACKOFF_SECONDS[$failures] ?? 0) : 0;
        $reason = $failures >= ExecutionTiming::MAX_NO_PROGRESS_FAILURES ? ExecutionFailure::RetryExhausted : $failure;
        DB::update(<<<'SQL'
            WITH moment AS MATERIALIZED (SELECT clock_timestamp() + make_interval(secs => ?) AS due)
            UPDATE reconciliation_run_executions e SET state = ?, failure = ?, no_progress_failures = ?,
                available_at = moment.due, due_at = moment.due, delivery_id = NULL, claim_token = NULL,
                claimed_at = NULL, lease_until = NULL, claim_progress = NULL
            FROM moment WHERE (organization_id,run_id) = (?,?)
            SQL, [$backoff, $state->value, $reason?->value, $failures, $execution->organization_id, $execution->run_id]);

        return $state === ExecutionState::Pending && $backoff === 0;
    }

    /** Mark only the still-current delivery or claim and only when its authority is actually absent. */
    public function blockIfUnauthorized(int $organizationId, int $runId, int $revision, string $token, bool $claimed): void
    {
        if (! Str::isUuid($token)) {
            throw new InvalidArgumentException('Invalid reconciliation execution token.');
        }
        $this->transactions->run(function () use ($organizationId, $runId, $revision, $token, $claimed): void {
            $scope = $claimed
                ? $this->live(new ExecutionClaim($organizationId, $runId, $revision, $token))
                : $this->delivery($organizationId, $runId, $revision, $token);
            $scope->whereRaw(<<<'SQL'
                NOT EXISTS (
                    SELECT 1 FROM organization_memberships m JOIN users u ON u.id = m.user_id
                    WHERE (m.organization_id,m.user_id,m.id) = (reconciliation_run_executions.organization_id,
                        reconciliation_run_executions.actor_user_id,reconciliation_run_executions.membership_id)
                      AND m.role IN ('owner','admin','analyst') AND u.email_verified_at IS NOT NULL
                )
                SQL)->update([
                'state' => ExecutionState::Blocked->value, 'failure' => ExecutionFailure::AuthorityLost->value,
                'delivery_id' => null, 'claim_token' => null, 'claimed_at' => null, 'lease_until' => null, 'claim_progress' => null,
            ]);
        });
    }
}
