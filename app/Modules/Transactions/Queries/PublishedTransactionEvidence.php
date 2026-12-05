<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Internal scoped projection. The caller owns member authorization and description disclosure. */
final readonly class PublishedTransactionEvidence
{
    public function __construct(
        private PublishedTransactions $transactions,
        private AcceptedObservationHistory $history,
        private CurrencyCatalog $catalog,
        private PublishedEligibility $eligibility,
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
        foreach (['reference', 'settlement_reference', 'occurred_at', 'utc_offset_seconds'] as $column) {
            $distinct = (clone $history)->reorder()->whereNotNull('o.'.$column)->select('o.'.$column)->distinct()->orderBy('o.'.$column)->limit(2);
            $projection->selectRaw('to_json(ARRAY('.$distinct->toSql().')) AS '.$column.'_values', $distinct->getBindings());
        }

        foreach (['reference', 'settlement_reference'] as $field) {
            $projection->selectSub((clone $history)->whereNotNull('o.'.$field)->select('o.id')->limit(1), $field.'_observation_id');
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

        $conflicts = $this->eligibility->conflicts($organizationId)->where('o.data_source_id', $transaction->data_source_id)
            ->where('o.financial_transaction_id', $transactionId);
        $projection->selectRaw('EXISTS('.$conflicts->toSql().') AS has_conflict', $conflicts->getBindings());
        if ($transaction->stable_external_id !== null) {
            $rejections = $this->eligibility->rejections($organizationId)->where('o.data_source_id', $transaction->data_source_id)
                ->where('o.rejected_external_id', $transaction->stable_external_id);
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

        $references = $this->reference($evidence->reference_values, $evidence->reference_observation_id);
        $settlementReferences = $this->reference($evidence->settlement_reference_values, $evidence->settlement_reference_observation_id);
        $instants = json_decode($evidence->occurred_at_values, true, flags: JSON_THROW_ON_ERROR);
        $offsets = json_decode($evidence->utc_offset_seconds_values, true, flags: JSON_THROW_ON_ERROR);
        $offsetAmbiguous = count($instants) === 1 && count($offsets) > 1;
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
            count($instants) > 1, $components, $ineligibility, $offsetAmbiguous,
        );
    }

    private function reference(string $json, ?int $observationId): ReferenceProjection
    {
        $values = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new ReferenceProjection($values, count($values) === 1 ? $observationId : null);
    }

    /** @return array{id:int,value:string,offset?:int}|null */
    private function decodeValue(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
