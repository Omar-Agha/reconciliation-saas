<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\NormalizationExecution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @internal Owns claims, scheduling state and system failure transitions. */
final readonly class NormalizationLifecycle
{
    private const FAILURE_LIMIT = 3;

    public function __construct(
        private NormalizationAuthority $authority,
        private TenantContext $tenant,
        private RecordAuditEvent $audit,
        private DispatchNormalization $dispatch,
    ) {}

    public function claim(int $organizationId, int $executionId, int $revision): ?NormalizationClaim
    {
        if ($this->tenant->organizationId() !== $organizationId) {
            return null;
        }

        return $this->authority->transaction(function () use ($organizationId, $executionId, $revision): ?NormalizationClaim {
            $execution = $this->authority->lock($organizationId, $executionId, $revision, skipLocked: true);
            if ($execution?->status !== NormalizationStatus::Pending) {
                return null;
            }

            $token = (string) Str::uuid();
            $claimed = $this->authority->delivery($organizationId, $executionId, $revision)->sourceHead()
                ->where('status', 'pending')->whereRaw('available_at <= clock_timestamp()')
                ->update([
                    'status' => NormalizationStatus::Processing->value,
                    'lease_token' => $token,
                    'lease_until' => DB::raw("clock_timestamp() + interval '120 seconds'"),
                    'next_dispatch_at' => DB::raw("clock_timestamp() + interval '120 seconds'"),
                    'claim_start_position' => $execution->last_source_position,
                ]);

            if ($claimed !== 1) {
                return null;
            }

            return new NormalizationClaim(new PreparedPin(
                $organizationId, $execution->data_source_id, $execution->import_batch_id, $execution->import_validation_id,
                $execution->parsing_revision, $this->authority->evaluatorVersion($execution),
            ), $executionId, $revision, $token, $execution->last_source_position);
        });
    }

    /** @param \Closure(Builder<NormalizationExecution>, NormalizationExecution): void $transition */
    private function withClaim(NormalizationClaim $claim, \Closure $transition): void
    {
        $this->authority->transaction(function () use ($claim, $transition): void {
            [$scope, $execution] = $this->authority->lockLive($claim);

            $transition($scope, $execution);
        });
    }

    public function yield(NormalizationClaim $claim): void
    {
        $this->withClaim($claim, function (Builder $scope, NormalizationExecution $execution): void {
            $this->release($scope, $execution->consecutive_failures, 0);
            $this->dispatch->reserve($execution);
        });
    }

    public function fail(NormalizationClaim $claim, ?NormalizationFailure $permanent): void
    {
        $this->withClaim($claim, function (Builder $scope, NormalizationExecution $execution) use ($permanent): void {
            $this->recordFailure($scope, $execution, $permanent, $this->tenant->organization(), 'job:normalize-prepared-import');
        });
    }

    /** @return Builder<NormalizationExecution> */
    public function due(): Builder
    {
        return NormalizationExecution::query()->sourceHead()
            ->whereRaw("status IN ('pending', 'processing')")
            ->whereRaw('next_dispatch_at <= statement_timestamp() AND available_at <= statement_timestamp()')
            ->whereRaw("(status = 'pending' OR lease_until <= statement_timestamp())");
    }

    public function recoverOrDispatch(int $organizationId, int $executionId, int $revision): bool
    {
        return $this->authority->transaction(function () use ($organizationId, $executionId, $revision): bool {
            $execution = $this->authority->lock($organizationId, $executionId, $revision, skipLocked: true);
            if ($execution === null) {
                return false;
            }
            if ($execution->status === NormalizationStatus::Pending) {
                return $this->dispatch->reserve($execution);
            }

            $expired = $this->authority->delivery($organizationId, $executionId, $revision)->sourceHead()
                ->where('status', 'processing')->whereRaw('lease_until <= clock_timestamp() AND next_dispatch_at <= clock_timestamp()');
            if ($execution->status !== NormalizationStatus::Processing || ! (clone $expired)->exists()) {
                return false;
            }

            if ($execution->claim_start_position !== null && $execution->last_source_position > $execution->claim_start_position) {
                $this->release($expired, 0, 0);
                $this->dispatch->reserve($execution);
            } else {
                $this->recordFailure($expired, $execution, null, Organization::query()->findOrFail($organizationId), 'scheduler:normalization-recovery');
            }

            return true;
        });
    }

    /** @param Builder<NormalizationExecution> $scope */
    private function recordFailure(
        Builder $scope,
        NormalizationExecution $execution,
        ?NormalizationFailure $permanent,
        Organization $organization,
        string $actorLabel,
    ): void {
        $failures = $execution->consecutive_failures + 1;
        if ($permanent === null && $failures < self::FAILURE_LIMIT) {
            $this->release($scope, $failures, 15 * $failures);

            return;
        }

        $code = $permanent ?? NormalizationFailure::RetryExhausted;
        $this->audit->execute(AuditAction::NormalizationFailed, $execution, organization: $organization, metadata: [
            'work_revision' => $execution->work_revision, 'failure_code' => $code->value,
        ], actorLabel: $actorLabel);

        $changed = $scope->update([
            'status' => NormalizationStatus::Failed->value, 'failure_code' => $code->value,
            'failed_at' => DB::raw('clock_timestamp()'), 'consecutive_failures' => $failures,
            'lease_token' => null, 'lease_until' => null, 'claim_start_position' => null,
            'available_at' => null, 'next_dispatch_at' => null,
        ]);
        if ($changed !== 1) {
            throw new NormalizationClaimLost;
        }
    }

    /** @param Builder<NormalizationExecution> $scope */
    private function release(Builder $scope, int $failures, int $backoffSeconds): void
    {
        $due = DB::raw("clock_timestamp() + INTERVAL '{$backoffSeconds} seconds'");
        $changed = $scope->update([
            'status' => NormalizationStatus::Pending->value, 'consecutive_failures' => $failures,
            'lease_token' => null, 'lease_until' => null, 'claim_start_position' => null,
            'available_at' => $due, 'next_dispatch_at' => $due,
        ]);
        if ($changed !== 1) {
            throw new NormalizationClaimLost;
        }
    }
}
