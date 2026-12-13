<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\PreparedCivilDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** @internal Published facts for a member-authorized two-source financial input scope. */
final readonly class PublishedInputs
{
    public const int PROJECTION_EDITION = 1;

    public function __construct(
        private CustomerTransactionAccess $access,
        private PublishedTransactions $transactions,
        private AcceptedObservationHistory $history,
        private PublishedEligibility $eligibility,
        private CurrencyCatalog $catalog,
    ) {}

    public function capture(User $actor, int $firstSource, int $secondSource): PublishedInputBoundary
    {
        if ($firstSource === $secondSource) {
            throw new InvalidArgumentException('Choose two distinct financial sources.');
        }

        return $this->captureSources($actor, [$firstSource, $secondSource]);
    }

    /** @param list<int> $sourceIds */
    public function captureSources(User $actor, array $sourceIds): PublishedInputBoundary
    {
        $organizationId = $this->access->member($actor)->organization_id;
        $sources = array_values(array_unique($sourceIds));
        if ($sources === [] || count($sources) > 64) {
            throw new InvalidArgumentException('Invalid current evidence source page.');
        }

        $sequences = DB::table('data_sources as s')->leftJoin('normalization_executions as e', fn (JoinClause $join) => $join
            ->on('e.organization_id', 's.organization_id')->on('e.data_source_id', 's.id')->whereIn('e.status', NormalizationStatus::PUBLISHED))
            ->where('s.organization_id', $organizationId)->whereIntegerInRaw('s.id', $sources)
            ->groupBy('s.id')->selectRaw('s.id, coalesce(max(e.source_sequence), 0) as sequence')->pluck('sequence', 'id');
        if ($sequences->count() !== count($sources)) {
            throw new AuthorizationException;
        }

        return new PublishedInputBoundary($organizationId, $sequences->map(static fn (int|string $value): int => (int) $value)->all());
    }

    /**
     * The last returned civil date and transaction ID form the exclusive cursor for the same scope.
     *
     * @param  array{date:string,id:int}|null  $after
     * @return list<PublishedInput>
     */
    public function page(
        User $actor, PublishedInputBoundary $boundary, int $sourceId, string $from, string $through,
        ?string $currency = null, ?array $after = null, int $limit = 64,
    ): array {
        $query = $this->scoped($actor, $boundary, $sourceId);
        PreparedCivilDate::validate($from);
        PreparedCivilDate::validate($through);
        if ($from > $through || $limit < 1 || $limit > 128) {
            throw new InvalidArgumentException('Invalid financial input page bounds.');
        }
        $query->whereBetween('financial_transactions.transaction_date', [$from, $through]);
        if ($currency !== null) {
            $query->where('financial_transactions.currency_code', $currency);
        }
        if ($after !== null) {
            PreparedCivilDate::validate($after['date']);
            $query->whereRowValues(['financial_transactions.transaction_date', 'financial_transactions.id'], '>', [$after['date'], $after['id']]);
        }

        $page = $query->addSelect('creation.source_sequence as creation_sequence')
            ->orderBy('financial_transactions.transaction_date')->orderBy('financial_transactions.id')->limit($limit);
        $query = FinancialTransaction::query()->fromSub($page, 'financial_transactions')->select('financial_transactions.*');
        $cutoff = $boundary->sourceSequences[$sourceId];
        $this->projectHolds($query, $boundary->organizationId, $cutoff);
        $history = $this->history->publishedForCatalog($boundary->organizationId)->where('e.source_sequence', '<=', $cutoff)
            ->select('o.*', 'e.source_sequence');
        foreach (['reference', 'occurred_at'] as $field) {
            $column = 'o.'.$field;
            $value = $field === 'reference' ? $column : 'to_char(o.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\')';
            // Keep the accepted history lookup ahead of the import-row provenance join.
            $accepted = (clone $history)->whereNotNull($column)->offset(0);
            $distinct = DB::query()->fromSub($accepted, 'o')
                ->join('import_rows as r', fn (JoinClause $join) => $join
                    ->on('r.organization_id', 'o.organization_id')->on('r.import_batch_id', 'o.import_batch_id')
                    ->on('r.processing_revision', 'o.parsing_revision')->on('r.id', 'o.import_row_id'))
                ->selectRaw("jsonb_build_object('value', $value, 'id', o.id) AS evidence")->distinct($column)
                ->orderBy($column)->orderBy('o.source_sequence')->orderBy('r.source_position')->limit(2);
            $query->selectRaw('to_json(ARRAY('.$distinct->toSql().')) AS '.$field.'_evidence', $distinct->getBindings());
        }

        $records = $query->orderBy('financial_transactions.transaction_date')->orderBy('financial_transactions.id')->get();

        return $records->map(function (FinancialTransaction $record): PublishedInput {
            /** @var list<array{value:string,id:int}> $references */
            $references = json_decode((string) $record->getAttribute('reference_evidence'), true, flags: JSON_THROW_ON_ERROR);
            /** @var list<array{value:string,id:int}> $instants */
            $instants = json_decode((string) $record->getAttribute('occurred_at_evidence'), true, flags: JSON_THROW_ON_ERROR);

            return new PublishedInput(
                $record->id, $record->data_source_id, $record->transaction_date, $record->primaryAmount($this->catalog), $record->direction,
                new ReferenceProjection(array_column($references, 'value'), count($references) === 1 ? $references[0]['id'] : null),
                count($instants) === 1 ? new PublishedEvidenceValue($instants[0]['id'], $instants[0]['value']) : null,
                count($instants) > 1, (int) $record->getAttribute('creation_sequence'),
                $record->created_in_execution_id, $record->created_from_observation_id, $this->reasons($record),
            );
        })->all();
    }

    /** @return list<EligibilityReason>|null Null means the transaction is outside the captured input scope. */
    public function currentEligibility(User $actor, PublishedInputBoundary $boundary, int $sourceId, int $transactionId): ?array
    {
        $query = $this->scoped($actor, $boundary, $sourceId)->whereKey($transactionId);
        $this->projectHolds($query, $boundary->organizationId);
        $record = $query->first();

        return $record === null ? null : $this->reasons($record);
    }

    /** @return Builder<FinancialTransaction> */
    private function scoped(User $actor, PublishedInputBoundary $boundary, int $sourceId): Builder
    {
        $organizationId = $this->access->member($actor)->organization_id;
        if ($boundary->organizationId !== $organizationId || ! isset($boundary->sourceSequences[$sourceId])) {
            throw new AuthorizationException;
        }

        return $this->transactions->transactionQuery($organizationId)->where('financial_transactions.data_source_id', $sourceId)
            ->where('creation.source_sequence', '<=', $boundary->sourceSequences[$sourceId]);
    }

    /** @param Builder<FinancialTransaction> $query */
    private function projectHolds(Builder $query, int $organizationId, ?int $cutoff = null): void
    {
        $conflicts = $this->eligibility->canonicalConflicts($organizationId);
        $rejections = $this->eligibility->canonicalRejections($organizationId);
        if ($cutoff !== null) {
            $conflicts->where('e.source_sequence', '<=', $cutoff);
            $rejections->where('e.source_sequence', '<=', $cutoff);
        }
        $query->selectRaw('EXISTS('.$conflicts->toSql().') AS has_conflict', $conflicts->getBindings())
            ->selectRaw('EXISTS('.$rejections->toSql().') AS has_rejection', $rejections->getBindings());
    }

    /** @return list<EligibilityReason> */
    private function reasons(FinancialTransaction $record): array
    {
        return array_values(array_filter([
            $record->getAttribute('has_conflict') ? EligibilityReason::PublishedConflict : null,
            $record->getAttribute('has_rejection') ? EligibilityReason::PublishedTrustedKeyRejection : null,
            $record->amount_minor === '0' ? EligibilityReason::ZeroAmount : null,
            $record->stable_external_id === null ? EligibilityReason::RowIdentity : null,
        ]));
    }
}
