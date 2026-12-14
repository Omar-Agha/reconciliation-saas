<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Enums\CustomerNormalizationState;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\NormalizationExecution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final readonly class NormalizationStatusQuery
{
    public function __construct(private CustomerTransactionAccess $access, private PublishedTransactions $published) {}

    public function find(User $actor, int $sourceId, int $executionId): NormalizationProgress
    {
        $member = $this->access->member($actor);

        return NormalizationProgress::fromExecution($this->scoped($member->organization_id)
            ->where('data_source_id', $sourceId)->findOrFail($executionId));
    }

    /** @return Builder<NormalizationExecution> */
    public function history(User $actor): Builder
    {
        return $this->historyFor($this->access->member($actor)->organization_id);
    }

    public function idForImport(User $actor, int $sourceId, int $batchId): ?int
    {
        $member = $this->access->member($actor);

        return $this->scoped($member->organization_id)->where('data_source_id', $sourceId)
            ->where('import_batch_id', $batchId)->value('id');
    }

    public function retrySource(User $actor, int $executionId): ?int
    {
        $member = $this->access->member($actor);
        if (! $member->role->allows(OrganizationPermission::ImportFinancialRecords)) {
            return null;
        }

        return $this->scoped($member->organization_id)
            ->whereKey($executionId)->where('status', NormalizationStatus::Failed->value)->value('data_source_id');
    }

    public function customerRun(User $actor, int $executionId): CustomerNormalizationRun
    {
        $member = $this->access->member($actor);
        $run = $this->historyFor($member->organization_id)
            ->join('transaction_source_contracts as c', fn (JoinClause $join) => $join
                ->on('c.organization_id', 'normalization_executions.organization_id')->on('c.data_source_id', 'normalization_executions.data_source_id'))
            ->join('import_validations as v', fn (JoinClause $join) => $join
                ->on('v.organization_id', 'normalization_executions.organization_id')->on('v.data_source_id', 'normalization_executions.data_source_id')
                ->on('v.import_batch_id', 'normalization_executions.import_batch_id')->on('v.id', 'normalization_executions.import_validation_id'))
            ->join('import_parse_publications as p', fn (JoinClause $join) => $join
                ->on('p.organization_id', 'normalization_executions.organization_id')->on('p.data_source_id', 'normalization_executions.data_source_id')
                ->on('p.import_batch_id', 'normalization_executions.import_batch_id')->on('p.parsing_revision', 'normalization_executions.parsing_revision'))
            ->addSelect('c.identity_mode', 'c.contract_version', 'p.parser_version', 'normalization_executions.parsing_revision',
                'v.validator_version', 'v.mapping_version_id', 'v.revision as validation_revision',
                'normalization_executions.normalizer_version', 'normalization_executions.catalog_version', 'normalization_executions.requested_by_user_id', 'normalization_executions.failure_code',
                'normalization_executions.mapping_attested_by_user_id', 'normalization_executions.mapping_attested_at')
            ->where('normalization_executions.id', $executionId)->firstOrFail();

        $state = CustomerNormalizationState::from($run->getAttribute('customer_state'));
        $mode = TransactionIdentityMode::from($run->getAttribute('identity_mode'));
        $published = $run->published_at !== null;
        $blocker = $run->getAttribute('blocking_id');
        $poll = match ($state) {
            CustomerNormalizationState::Waiting, CustomerNormalizationState::WaitingRetry, CustomerNormalizationState::Processing => true,
            CustomerNormalizationState::Blocked => ! $run->getAttribute('blocked_by_failure'),
            default => false,
        };
        $fallback = $published && $mode === TransactionIdentityMode::StableExternal
            ? $this->published->observationQuery($member->organization_id)
                ->where('transaction_observations.normalization_execution_id', $run->id)
                ->where('transaction_observations.outcome', 'materialized')
                ->whereExists($this->published->transactionQuery($member->organization_id)
                    ->select('financial_transactions.id')
                    ->whereColumn('financial_transactions.id', 'transaction_observations.financial_transaction_id')
                    ->whereColumn('financial_transactions.data_source_id', 'transaction_observations.data_source_id')
                    ->whereNull('financial_transactions.stable_external_id')->toBase())->count()
            : null;

        return new CustomerNormalizationRun(
            $run->id, $run->data_source_id, $run->getAttribute('source_name'), $run->import_batch_id,
            $run->getAttribute('import_name'), $run->import_validation_id, $run->getAttribute('validation_revision'),
            $run->source_sequence, $run->expected_row_count, (int) $run->getAttribute('processed_rows'), $state,
            $run->failure_code, $poll, $blocker === null ? null : (int) $blocker, $mode, $run->getAttribute('contract_version'),
            $run->getAttribute('parser_version'), $run->parsing_revision, $run->getAttribute('validator_version'),
            $run->getAttribute('mapping_version_id'), $run->normalizer_version, $run->catalog_version, $run->requested_by_user_id,
            $run->requested_at, $run->mapping_attested_by_user_id, $run->mapping_attested_at, $run->published_at,
            $published ? $run->outcomeCounts() : null, $fallback,
        );
    }

    /** @return Builder<NormalizationExecution> */
    private function scoped(int $organizationId): Builder
    {
        return NormalizationExecution::query()->where('organization_id', $organizationId);
    }

    /** @return Builder<NormalizationExecution> */
    private function historyFor(int $organizationId): Builder
    {
        $predecessor = DB::table('normalization_executions as predecessor')
            ->whereColumn('predecessor.organization_id', 'normalization_executions.organization_id')
            ->whereColumn('predecessor.data_source_id', 'normalization_executions.data_source_id')
            ->whereColumn('predecessor.source_sequence', '<', 'normalization_executions.source_sequence')
            ->whereRaw("predecessor.status IN ('pending', 'processing', 'failed')")
            ->orderBy('predecessor.source_sequence')->limit(1);
        $earlier = (clone $predecessor)->select('predecessor.id');

        return NormalizationExecution::query()
            ->join('data_sources as s', fn (JoinClause $join) => $join
                ->on('s.organization_id', 'normalization_executions.organization_id')->on('s.id', 'normalization_executions.data_source_id'))
            ->join('import_batches as i', fn (JoinClause $join) => $join
                ->on('i.organization_id', 'normalization_executions.organization_id')->on('i.data_source_id', 'normalization_executions.data_source_id')->on('i.id', 'normalization_executions.import_batch_id'))
            ->where('normalization_executions.organization_id', $organizationId)
            ->select('normalization_executions.id', 'normalization_executions.id as run_key', 'normalization_executions.organization_id', 'normalization_executions.data_source_id', 'normalization_executions.import_batch_id', 'normalization_executions.import_validation_id', 'normalization_executions.source_sequence',
                's.name as source_name', 'i.original_filename as import_name', 'normalization_executions.requested_at', 'normalization_executions.published_at', 'normalization_executions.status', 'normalization_executions.expected_row_count')
            ->selectRaw('normalization_executions.materialized_count + normalization_executions.observed_count + normalization_executions.conflict_count + normalization_executions.rejected_count AS processed_rows')
            ->selectRaw("CASE WHEN normalization_executions.status = 'pending' THEN (".$earlier->toSql().') END AS blocking_id', $earlier->getBindings())
            ->selectRaw("CASE WHEN normalization_executions.status = 'pending' THEN (".$predecessor->selectRaw("predecessor.status = 'failed'")->toSql().') END AS blocked_by_failure',
                $predecessor->getBindings())
            ->selectRaw(<<<SQL
                CASE
                    WHEN normalization_executions.status IN ('completed', 'completed_with_issues', 'failed') THEN normalization_executions.status
                    WHEN normalization_executions.status = 'pending' AND EXISTS ({$earlier->toSql()}) THEN 'blocked'
                    WHEN normalization_executions.status = 'processing' THEN
                        CASE WHEN normalization_executions.lease_until > statement_timestamp() THEN 'processing' ELSE 'waiting_retry' END
                    WHEN normalization_executions.status = 'pending' AND normalization_executions.available_at > statement_timestamp() THEN 'waiting_retry'
                    ELSE 'waiting'
                END AS customer_state
                SQL, $earlier->getBindings())
            ->selectRaw('CASE WHEN normalization_executions.published_at IS NOT NULL THEN normalization_executions.materialized_count END AS materialized_count')
            ->selectRaw('CASE WHEN normalization_executions.published_at IS NOT NULL THEN normalization_executions.observed_count END AS observed_count')
            ->selectRaw('CASE WHEN normalization_executions.published_at IS NOT NULL THEN normalization_executions.conflict_count END AS conflict_count')
            ->selectRaw('CASE WHEN normalization_executions.published_at IS NOT NULL THEN normalization_executions.rejected_count END AS rejected_count');
    }
}
