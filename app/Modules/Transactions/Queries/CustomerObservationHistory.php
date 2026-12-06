<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Transactions\Enums\ObservationOutcome;
use App\Modules\Transactions\Models\TransactionObservation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\CursorPaginator;
use stdClass;

final readonly class CustomerObservationHistory
{
    private const PAGE_SIZE = 15;

    public function __construct(private CustomerTransactionAccess $access, private PublishedTransactions $published) {}

    /** @return CursorPaginator<int, stdClass> */
    public function accepted(User $actor, int $transactionId): CursorPaginator
    {
        $member = $this->access->member($actor);

        return $this->safeHistory($member->organization_id)
            ->where('transaction_observations.financial_transaction_id', $transactionId)
            ->whereIn('transaction_observations.outcome', [ObservationOutcome::Materialized->value, ObservationOutcome::Observed->value])
            ->toBase()->cursorPaginate(self::PAGE_SIZE, cursorName: 'lineage');
    }

    /** @return CursorPaginator<int, stdClass> */
    public function issues(User $actor, int $executionId): CursorPaginator
    {
        $member = $this->access->member($actor, OrganizationPermission::InvestigateExceptions);
        if (! in_array($member->role, [OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Analyst], true)) {
            throw new AuthorizationException;
        }

        $canonical = $this->published->transactionQuery($member->organization_id)
            ->select('financial_transactions.id')
            ->whereColumn('financial_transactions.data_source_id', 'transaction_observations.data_source_id')
            ->whereColumn('financial_transactions.stable_external_id', 'transaction_observations.rejected_external_id')
            ->whereNotNull('financial_transactions.stable_external_id');

        return $this->safeHistory($member->organization_id)
            ->selectRaw('to_json(transaction_observations.issue_codes) AS safe_reason_codes')
            ->selectRaw('COALESCE(transaction_observations.financial_transaction_id, ('.$canonical->toSql().')) AS related_transaction_id',
                $canonical->getBindings())
            ->where('transaction_observations.normalization_execution_id', $executionId)
            ->whereIn('transaction_observations.outcome', [ObservationOutcome::Conflict->value, ObservationOutcome::Rejected->value])
            ->toBase()->cursorPaginate(self::PAGE_SIZE, cursorName: 'issues');
    }

    /** @return Builder<TransactionObservation> */
    private function safeHistory(int $organizationId): Builder
    {
        return $this->published->observationQuery($organizationId)
            ->join('import_rows as r', fn (JoinClause $join) => $join
                ->on('r.organization_id', 'transaction_observations.organization_id')
                ->on('r.import_batch_id', 'transaction_observations.import_batch_id')
                ->on('r.processing_revision', 'transaction_observations.parsing_revision')->on('r.id', 'transaction_observations.import_row_id'))
            ->join('data_sources as s', fn (JoinClause $join) => $join
                ->on('s.organization_id', 'transaction_observations.organization_id')->on('s.id', 'transaction_observations.data_source_id'))
            ->join('import_validations as v', fn (JoinClause $join) => $join
                ->on('v.organization_id', 'observation_execution.organization_id')->on('v.data_source_id', 'observation_execution.data_source_id')
                ->on('v.import_batch_id', 'observation_execution.import_batch_id')->on('v.id', 'observation_execution.import_validation_id'))
            ->join('import_parse_publications as p', fn (JoinClause $join) => $join
                ->on('p.organization_id', 'transaction_observations.organization_id')->on('p.data_source_id', 'transaction_observations.data_source_id')
                ->on('p.import_batch_id', 'transaction_observations.import_batch_id')->on('p.parsing_revision', 'transaction_observations.parsing_revision'))
            ->select('transaction_observations.id as observation_id', 'transaction_observations.import_batch_id',
                'transaction_observations.outcome', 'r.source_position', 's.name as source_name', 'p.parser_version',
                'observation_execution.parsing_revision', 'observation_execution.import_validation_id', 'observation_execution.normalizer_version',
                'observation_execution.catalog_version', 'v.validator_version', 'v.mapping_version_id')
            ->orderBy('observation_id');
    }
}
