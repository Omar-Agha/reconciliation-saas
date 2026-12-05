<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Models\NormalizationExecution;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** @internal Callers establish scope, visibility and, for comparison, execution authority. */
final class AcceptedObservationHistory
{
    public function preceding(FinancialTransaction $transaction, NormalizationExecution $execution, int $position): Builder
    {
        return $this->accepted($transaction)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $prior) => $prior
                    ->where('e.source_sequence', '<', $execution->source_sequence)
                    ->whereIn('e.status', NormalizationStatus::PUBLISHED))
                ->orWhere(fn (Builder $current) => $current
                    ->where('o.normalization_execution_id', $execution->id)
                    ->where('r.source_position', '<', $position)));
    }

    public function published(FinancialTransaction $transaction): Builder
    {
        return $this->accepted($transaction)->whereIn('e.status', NormalizationStatus::PUBLISHED);
    }

    public function publishedForCatalog(int $organizationId): Builder
    {
        return $this->acceptedInOrganization($organizationId)
            ->whereColumn('o.data_source_id', 'financial_transactions.data_source_id')
            ->whereColumn('o.financial_transaction_id', 'financial_transactions.id')
            ->whereIn('e.status', NormalizationStatus::PUBLISHED);
    }

    private function accepted(FinancialTransaction $transaction): Builder
    {
        return $this->acceptedInOrganization($transaction->organization_id)
            ->join('import_rows as r', fn (JoinClause $join) => $join
                ->on('r.organization_id', '=', 'o.organization_id')->on('r.import_batch_id', '=', 'o.import_batch_id')
                ->on('r.processing_revision', '=', 'o.parsing_revision')->on('r.id', '=', 'o.import_row_id'))
            ->where('o.data_source_id', $transaction->data_source_id)
            ->where('o.financial_transaction_id', $transaction->id)
            ->orderBy('e.source_sequence')->orderBy('r.source_position');
    }

    private function acceptedInOrganization(int $organizationId): Builder
    {
        return DB::table('transaction_observations as o')
            ->join('normalization_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', '=', 'o.organization_id')->on('e.data_source_id', '=', 'o.data_source_id')
                ->on('e.id', '=', 'o.normalization_execution_id'))
            ->where('o.organization_id', $organizationId)
            ->whereIn('o.outcome', ['materialized', 'observed']);
    }
}
