<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Internal scoped projection. The caller owns member authorization and description disclosure. */
final readonly class PublishedTransactionEvidence
{
    public function __construct(
        private PublishedTransactions $transactions,
        private AcceptedObservationHistory $history,
        private CurrencyCatalog $catalog,
    ) {}

    public function find(int $organizationId, int $transactionId, bool $includeDescription = false): ?PublishedFinancialEvidence
    {
        try {
            return $this->project($organizationId, $transactionId, $includeDescription);
        } catch (PDOException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }

    private function project(int $organizationId, int $transactionId, bool $includeDescription): ?PublishedFinancialEvidence
    {
        $transaction = $this->transactions->find($organizationId, $transactionId);
        if ($transaction === null) {
            return null;
        }

        $history = $this->history->published($transaction);
        $projection = DB::query();
        foreach (['reference', 'settlement_reference', 'occurred_at'] as $column) {
            $distinct = (clone $history)->reorder()->whereNotNull('o.'.$column)->select('o.'.$column)->distinct()->orderBy('o.'.$column)->limit(2);
            $projection->selectRaw('to_json(ARRAY('.$distinct->toSql().')) AS '.$column.'_values', $distinct->getBindings());
        }

        if ($includeDescription) {
            $projection->selectSub((clone $history)->where('o.description', '<>', '')
                ->selectRaw("jsonb_build_object('id', o.id, 'value', o.description)")->limit(1), 'description');
        }
        $projection->selectSub((clone $history)->whereNotNull('o.occurred_at')
            ->selectRaw(<<<'SQL'
                jsonb_build_object('id', o.id, 'value', to_char(o.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                    'offset', o.utc_offset_seconds)
                SQL)->limit(1), 'instant');

        foreach (['gross', 'fee', 'net'] as $field) {
            $column = 'o.'.$field.'_minor';
            $projection->selectSub((clone $history)->whereNotNull($column)
                ->selectRaw("jsonb_build_object('id', o.id, 'value', $column::text)")->limit(1), $field);
        }

        $conflicts = $this->publishedIssues($transaction)->where('o.financial_transaction_id', $transactionId)->where('o.outcome', 'conflict');
        $projection->selectRaw('EXISTS('.$conflicts->toSql().') AS has_conflict', $conflicts->getBindings());
        if ($transaction->stable_external_id !== null) {
            $rejections = $this->publishedIssues($transaction)->where('o.rejected_external_id', $transaction->stable_external_id);
            $projection->selectRaw('EXISTS('.$rejections->toSql().') AS has_rejection', $rejections->getBindings());
        }

        // All mutable visibility predicates are evaluated under one statement snapshot.
        $evidence = $projection->first();
        $ineligibility = [];
        if ($evidence->has_conflict) {
            $ineligibility[] = EligibilityReason::PublishedConflict;
        }
        if ($evidence->has_rejection ?? false) {
            $ineligibility[] = EligibilityReason::PublishedTrustedKeyRejection;
        }
        $amount = $transaction->primaryAmount($this->catalog);
        if ($amount->isZero()) {
            $ineligibility[] = EligibilityReason::ZeroAmount;
        }
        if ($transaction->stable_external_id === null) {
            $ineligibility[] = EligibilityReason::RowIdentity;
        }

        $references = new ReferenceProjection(json_decode($evidence->reference_values, true, flags: JSON_THROW_ON_ERROR));
        $settlementReferences = new ReferenceProjection(json_decode($evidence->settlement_reference_values, true, flags: JSON_THROW_ON_ERROR));
        $instants = json_decode($evidence->occurred_at_values, true, flags: JSON_THROW_ON_ERROR);
        $description = $this->decodeValue($evidence->description ?? null);
        $instant = count($instants) === 1 ? $this->decodeValue($evidence->instant) : null;
        $components = [];
        foreach (['gross', 'fee', 'net'] as $field) {
            if (($value = $this->decodeValue($evidence->{$field})) !== null) {
                $money = Money::hydrate([
                    'minor_units' => $value['value'],
                    'currency' => $amount->currencyCode(),
                    'scale' => $amount->scale(),
                ], $transaction->resolvedCurrency($this->catalog));
                $components[$field] = new PublishedEvidenceValue($value['id'], $money);
            }
        }

        return new PublishedFinancialEvidence(
            $transactionId, $references, $settlementReferences,
            $description === null ? null : new PublishedEvidenceValue($description['id'], $description['value']),
            $instant === null ? null : new PublishedEvidenceValue($instant['id'], $instant['value'], $instant['offset'] ?? null),
            count($instants) > 1, $components, $ineligibility,
        );
    }

    private function publishedIssues(FinancialTransaction $transaction): Builder
    {
        return DB::table('transaction_observations as o')->selectRaw('1')
            ->join('normalization_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', '=', 'o.organization_id')->on('e.data_source_id', '=', 'o.data_source_id')
                ->on('e.id', '=', 'o.normalization_execution_id'))
            ->where('o.organization_id', $transaction->organization_id)->where('o.data_source_id', $transaction->data_source_id)
            ->whereIn('e.status', NormalizationStatus::PUBLISHED);
    }

    /** @return array{id:int,value:string,offset?:int}|null */
    private function decodeValue(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
