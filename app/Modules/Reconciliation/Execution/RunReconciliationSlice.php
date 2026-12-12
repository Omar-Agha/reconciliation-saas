<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use App\Models\User;
use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\FinalizeReconciliation;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

final readonly class RunReconciliationSlice
{
    public function __construct(
        private ExecutionLifecycle $lifecycle,
        private DispatchReconciliation $dispatch,
        private TenantContext $tenant,
        private LoadRunInputs $load,
        private AdvanceMatching $match,
        private ApplyReconciliation $apply,
        private FinalizeReconciliation $report,
    ) {}

    public function execute(int $organizationId, int $runId, int $revision, string $deliveryId): void
    {
        if (min($organizationId, $runId, $revision) < 1 || ! Str::isUuid($deliveryId)) {
            return;
        }

        $started = hrtime(true);
        $scope = ['organization_id' => $organizationId, 'run_id' => $runId, 'revision' => $revision];
        $claim = null;
        try {
            $delivery = $this->lifecycle->delivery($organizationId, $runId, $revision, $deliveryId)->first(['actor_user_id']);
            if ($delivery === null) {
                return;
            }
            $actor = User::query()->find($delivery->actor_user_id);
            if ($actor === null) {
                throw new AuthorizationException;
            }

            // The queue's organization ID selects the persisted executor. Only member context can run a page.
            $this->tenant->runForMember($actor, $organizationId, function () use (
                $actor, $organizationId, $runId, $revision, $deliveryId, $scope, &$claim,
            ): void {
                $claim = $this->lifecycle->claim($actor, $organizationId, $runId, $revision, $deliveryId);
                if ($claim !== null) {
                    Log::info('reconciliation.claim_acquired', $scope);
                    $this->advance($actor, $claim, $scope);
                }
            });
        } catch (AuthorizationException) {
            try {
                $this->lifecycle->blockIfUnauthorized($organizationId, $runId, $revision, $claim->token ?? $deliveryId, $claim !== null);
            } catch (Throwable) {
                Log::warning('reconciliation.authority_transition_unavailable', $scope);
            }
            Log::notice('reconciliation.execution_authority_lost', $scope);
        } catch (Throwable $failure) {
            $state = self::sqlState($failure);
            if ($failure instanceof ExecutionClaimLost || $state === 'P4501') {
                Log::debug('reconciliation.claim_lost', $scope);

                return;
            }
            $reason = match (true) {
                in_array($state, ['55P03', '40P01', '40001'], true) => ExecutionFailure::LockContention,
                str_starts_with($state, '08') || in_array($state, ['57014', '57P01', '57P02', '57P03', '53300', '25P04'], true) => ExecutionFailure::Infrastructure,
                str_starts_with($state, '23') => ExecutionFailure::FinancialInvariant,
                default => ExecutionFailure::InvalidContract,
            };

            try {
                if ($claim !== null) {
                    $this->lifecycle->finish($claim, $reason);
                }
            } catch (Throwable) {
                Log::warning('reconciliation.failure_transition_unavailable', $scope);
            }
            Log::notice('reconciliation.execution_interrupted', $scope + ['reason' => $reason->value]);
        } finally {
            if ($claim !== null) {
                Log::debug('reconciliation.slice_finished', $scope + [
                    'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                    'peak_php_bytes' => memory_get_peak_usage(true),
                ]);
            }
        }
    }

    /** @param array{organization_id:int,run_id:int,revision:int} $scope */
    private function advance(User $actor, ExecutionClaim $claim, array $scope): void
    {
        $deadline = hrtime(true) + ExecutionTiming::SLICE_SECONDS * 1_000_000_000;
        while ($deadline - hrtime(true) >= ExecutionTiming::PAGE_MARGIN_SECONDS * 1_000_000_000) {
            $page = $this->lifecycle->page($claim);
            if ($page === null) {
                return;
            }

            $started = hrtime(true);
            $result = match ($page->stage) {
                ProcessingStage::Load => $this->load->execute($actor, $claim->runId, $page),
                ProcessingStage::Search, ProcessingStage::Evaluate => $this->match->execute($actor, $claim->runId, $page),
                ProcessingStage::Apply => $this->apply->execute($actor, $claim->runId, $page)->run,
                ProcessingStage::Report => $this->report->execute($actor, $claim->runId, $page),
            };
            Log::debug('reconciliation.page_committed', $scope + [
                'stage' => $page->stage->value, 'checkpoint' => $page->progress + 1,
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ]);
            if ($result->financialStage === FinancialStage::Completed || $result->stage === RunStage::Failed) {
                Log::info('reconciliation.execution_terminal', $scope + [
                    'state' => $result->stage === RunStage::Failed ? 'failed' : 'completed',
                ]);

                return;
            }
        }

        if ($this->lifecycle->finish($claim)) {
            $this->dispatch->dispatch($claim->organizationId, $claim->runId, $claim->revision);
        }
    }

    private static function sqlState(Throwable $failure): string
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof NormalizationStorageException) {
                return $cause->sqlState;
            }
            if ($cause instanceof PDOException) {
                $state = $cause->errorInfo[0] ?? (string) $cause->getCode();
                if (preg_match('/\A[0-9A-Z]{5}\z/', $state) && $state !== '00000') {
                    return $state;
                }
            }
        }

        return '';
    }
}
