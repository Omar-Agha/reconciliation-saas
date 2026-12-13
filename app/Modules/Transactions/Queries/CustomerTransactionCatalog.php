<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Transactions\Models\FinancialTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

final readonly class CustomerTransactionCatalog
{
    public function __construct(
        private CustomerTransactionAccess $access,
        private PublishedTransactions $published,
        private AcceptedObservationHistory $history,
        private PublishedEligibility $eligibility,
    ) {}

    /** @return Builder<FinancialTransaction> */
    public function forActor(User $actor): Builder
    {
        $member = $this->access->member($actor);
        $organizationId = $member->organization_id;
        $reference = $this->history->publishedForCatalog($organizationId)->whereNotNull('o.reference')
            ->select('o.reference')->distinct()->orderBy('o.reference')->limit(2);
        $eligible = $this->eligibility->correlated($organizationId)->selectRaw('1');

        return $this->published->transactionQuery($organizationId)
            ->join('data_sources as s', fn (JoinClause $join) => $join
                ->on('s.organization_id', 'financial_transactions.organization_id')->on('s.id', 'financial_transactions.data_source_id'))
            ->select('financial_transactions.id', 'financial_transactions.id as transaction_key', 'financial_transactions.organization_id',
                'financial_transactions.data_source_id', 'financial_transactions.transaction_date', 'financial_transactions.amount_minor',
                'financial_transactions.currency_code', 'financial_transactions.currency_scale', 'financial_transactions.direction', 's.name as source_name',
                ...(CustomerTransactionAccess::administersIdentity($member->role) ? ['financial_transactions.stable_external_id'] : []))
            ->selectRaw('to_json(ARRAY('.$reference->toSql().')) AS reference_values', $reference->getBindings())
            ->selectRaw('financial_transactions.stable_external_id IS NOT NULL AS uses_stable_identity')
            ->selectRaw('EXISTS('.$eligible->toSql().') AS automatically_eligible', $eligible->getBindings());
    }

    /** @param list<int> $ids @return array<int,string> */
    public function externalIdentifiers(User $actor, array $ids): array
    {
        $member = $this->access->member($actor);
        if (! CustomerTransactionAccess::administersIdentity($member->role) || $ids === []) {
            return [];
        }
        if (count($ids) > 12) {
            throw new \InvalidArgumentException('External identifiers are limited to a bounded evidence selection.');
        }

        return $this->published->transactionQuery($member->organization_id)
            ->whereIntegerInRaw('financial_transactions.id', $ids)->whereNotNull('financial_transactions.stable_external_id')
            ->pluck('financial_transactions.stable_external_id', 'financial_transactions.id')->all();
    }

    /** @param Builder<FinancialTransaction> $query */
    public function filterImport(User $actor, Builder $query, int $batchId): void
    {
        $member = $this->access->member($actor);
        $query->whereExists($this->history->publishedForCatalog($member->organization_id)
            ->where('o.import_batch_id', $batchId)->selectRaw('1'));
    }

    /** @param Builder<FinancialTransaction> $query */
    public function filterEligibility(User $actor, Builder $query, bool $eligible): void
    {
        $member = $this->access->member($actor);
        $query->whereExists($this->eligibility->correlated($member->organization_id)->selectRaw('1'), not: ! $eligible);
    }
}
