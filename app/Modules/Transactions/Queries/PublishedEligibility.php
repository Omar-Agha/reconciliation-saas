<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\NormalizationStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** Shared published hold predicates for exact trusted identities and canonical links. */
final class PublishedEligibility
{
    public function conflicts(int $organizationId): Builder
    {
        return $this->issues($organizationId)->where('o.outcome', 'conflict');
    }

    public function rejections(int $organizationId): Builder
    {
        return $this->issues($organizationId)->where('o.outcome', 'rejected')->whereNotNull('o.rejected_external_id');
    }

    public function correlated(int $organizationId): Builder
    {
        return DB::query()->where('financial_transactions.amount_minor', '>', 0)
            ->whereNotNull('financial_transactions.stable_external_id')
            ->whereNotExists($this->canonicalConflicts($organizationId))
            ->whereNotExists($this->canonicalRejections($organizationId));
    }

    public function canonicalConflicts(int $organizationId): Builder
    {
        return $this->conflicts($organizationId)->whereColumn('o.data_source_id', 'financial_transactions.data_source_id')
            ->whereColumn('o.financial_transaction_id', 'financial_transactions.id');
    }

    public function canonicalRejections(int $organizationId): Builder
    {
        return $this->rejections($organizationId)->whereColumn('o.data_source_id', 'financial_transactions.data_source_id')
            ->whereColumn('o.rejected_external_id', 'financial_transactions.stable_external_id');
    }

    private function issues(int $organizationId): Builder
    {
        return DB::table('transaction_observations as o')->selectRaw('1')
            ->join('normalization_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', 'o.organization_id')->on('e.data_source_id', 'o.data_source_id')
                ->on('e.id', 'o.normalization_execution_id'))
            ->where('o.organization_id', $organizationId)->whereIn('e.status', NormalizationStatus::PUBLISHED);
    }
}
