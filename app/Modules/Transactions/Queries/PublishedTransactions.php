<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Models\TransactionObservation;
use App\Modules\Transactions\PreparedCivilDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;

/** Scoped persistence reads. Callers must authorize access before invoking this query. */
final class PublishedTransactions
{
    public function find(int $organizationId, int $transactionId): ?FinancialTransaction
    {
        return $this->transactionQuery($organizationId)->whereKey($transactionId)->first();
    }

    /**
     * @param  array{date: string, id: int}|null  $after
     * @return Collection<int, FinancialTransaction>
     */
    public function page(int $organizationId, ?int $sourceId = null, ?array $after = null, int $limit = 64): Collection
    {
        $this->validatePageLimit($limit);
        $query = $this->transactionQuery($organizationId);
        if ($sourceId !== null) {
            $query->where('financial_transactions.data_source_id', $sourceId);
        }
        if ($after !== null) {
            PreparedCivilDate::validate($after['date']);
            $query->whereRowValues(['financial_transactions.transaction_date', 'financial_transactions.id'], '>', [$after['date'], $after['id']]);
        }

        return $query->orderBy('financial_transactions.transaction_date')->orderBy('financial_transactions.id')->limit($limit)->get();
    }

    /** @return Collection<int, TransactionObservation> */
    public function lineage(int $organizationId, int $transactionId, int $afterId = 0, int $limit = 64): Collection
    {
        $this->validatePageLimit($limit);

        return $this->observationQuery($organizationId)->where('transaction_observations.id', '>', $afterId)
            ->orderBy('transaction_observations.id')->limit($limit)
            ->where('transaction_observations.financial_transaction_id', $transactionId)->get();
    }

    /** @return Collection<int, TransactionObservation> */
    public function executionOutcomes(int $organizationId, int $executionId, int $afterId = 0, int $limit = 64): Collection
    {
        $this->validatePageLimit($limit);

        return $this->observationQuery($organizationId)->where('transaction_observations.id', '>', $afterId)
            ->orderBy('transaction_observations.id')->limit($limit)
            ->where('transaction_observations.normalization_execution_id', $executionId)->get();
    }

    /** @return Builder<FinancialTransaction> */
    public function transactionQuery(int $organizationId): Builder
    {
        return FinancialTransaction::query()
            ->select('financial_transactions.*', 'creation.catalog_version as creation_catalog_version')
            ->join('normalization_executions as creation', fn (JoinClause $join) => $join
                ->on('creation.organization_id', '=', 'financial_transactions.organization_id')
                ->on('creation.data_source_id', '=', 'financial_transactions.data_source_id')
                ->on('creation.id', '=', 'financial_transactions.created_in_execution_id'))
            ->where('financial_transactions.organization_id', $organizationId)
            ->whereIn('creation.status', NormalizationStatus::PUBLISHED);
    }

    /** @return Builder<TransactionObservation> */
    public function observationQuery(int $organizationId): Builder
    {
        return TransactionObservation::query()
            ->select('transaction_observations.*')
            ->selectRaw('to_json(transaction_observations.issue_codes) as issue_codes_json')
            ->join('normalization_executions as observation_execution', fn (JoinClause $join) => $join
                ->on('observation_execution.organization_id', '=', 'transaction_observations.organization_id')
                ->on('observation_execution.data_source_id', '=', 'transaction_observations.data_source_id')
                ->on('observation_execution.id', '=', 'transaction_observations.normalization_execution_id'))
            ->where('transaction_observations.organization_id', $organizationId)
            ->whereIn('observation_execution.status', NormalizationStatus::PUBLISHED)
            ->where(fn (Builder $query) => $query
                ->whereNull('transaction_observations.financial_transaction_id')
                ->orWhereExists($this->transactionQuery($organizationId)->select('financial_transactions.id')
                    ->whereColumn('financial_transactions.id', 'transaction_observations.financial_transaction_id')
                    ->whereColumn('financial_transactions.data_source_id', 'transaction_observations.data_source_id')->toBase()));
    }

    private function validatePageLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 128) {
            throw new InvalidArgumentException('Invalid published transaction page size.');
        }
    }
}
