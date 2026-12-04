<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Models;

use App\Modules\Transactions\Enums\ObservationOutcome;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\PreparedCivilDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * @internal Use PublishedTransactions for published reads.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $normalization_execution_id
 * @property int $import_batch_id
 * @property int $parsing_revision
 * @property int $import_row_id
 * @property int|null $financial_transaction_id
 * @property ObservationOutcome $outcome
 * @property-read list<string>|null $issue_codes_json
 * @property string|null $rejected_external_id
 * @property TransactionDirection|null $observed_direction
 * @property CarbonImmutable|null $occurred_at
 * @property int|null $utc_offset_seconds
 * @property string|null $reference
 * @property string|null $settlement_reference
 * @property string|null $description
 * @property string|null $gross_minor
 * @property string|null $fee_minor
 * @property string|null $net_minor
 * @property CarbonImmutable $recorded_at
 */
final class TransactionObservation extends Model
{
    public $timestamps = false;

    protected $visible = ['id', 'outcome', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'outcome' => ObservationOutcome::class,
            'issue_codes_json' => 'array',
            'observed_direction' => TransactionDirection::class,
            'occurred_at' => 'immutable_datetime',
            'gross_minor' => 'string',
            'fee_minor' => 'string',
            'net_minor' => 'string',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    public function civilDate(FinancialTransaction $transaction): string
    {
        $this->requireTransaction($transaction);
        if ($this->occurred_at === null) {
            return PreparedCivilDate::fromEvaluated(['kind' => 'date', 'value' => $transaction->transaction_date]);
        }

        return PreparedCivilDate::fromEvaluated([
            'kind' => 'timestamp',
            'value' => $this->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'offset_seconds' => $this->utc_offset_seconds,
        ]);
    }

    /** @return array<'gross'|'fee'|'net', Money> */
    public function monetaryComponents(FinancialTransaction $transaction, CurrencyCatalog $catalog): array
    {
        $this->requireTransaction($transaction);
        $currency = $transaction->resolvedCurrency($catalog);
        $components = [];
        foreach (['gross' => $this->gross_minor, 'fee' => $this->fee_minor, 'net' => $this->net_minor] as $field => $minorUnits) {
            if ($minorUnits !== null) {
                $components[$field] = Money::hydrate([
                    'minor_units' => $minorUnits,
                    'currency' => $transaction->currency_code,
                    'scale' => $transaction->currency_scale,
                ], $currency);
            }
        }

        return $components;
    }

    private function requireTransaction(FinancialTransaction $transaction): void
    {
        if (! in_array($this->outcome, [ObservationOutcome::Materialized, ObservationOutcome::Observed], true)
            || $transaction->id !== $this->financial_transaction_id || $transaction->organization_id !== $this->organization_id
            || $transaction->data_source_id !== $this->data_source_id) {
            throw new InvalidArgumentException('Accepted observation requires its scoped financial transaction.');
        }
    }
}
