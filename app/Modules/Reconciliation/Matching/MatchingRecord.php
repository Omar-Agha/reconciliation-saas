<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use stdClass;

final readonly class MatchingRecord
{
    public function __construct(
        public int $id,
        public RunSide $side,
        public Money $amount,
        public string $date,
        public ?TransactionDirection $direction,
        public ?string $reference,
        public bool $referenceAmbiguous,
        public bool $ineligible,
        public bool $available,
    ) {}

    public static function fromRow(stdClass $row, CurrencyCatalog $currencies): self
    {
        $currency = $currencies->resolve($row->catalog_version, $row->currency_code, $row->civil_date);

        return new self(
            $row->transaction_id, RunSide::from($row->side),
            Money::hydrate(['minor_units' => (string) $row->amount_minor,
                'currency' => $row->currency_code, 'scale' => $row->currency_scale], $currency),
            $row->civil_date, $row->direction === null ? null : TransactionDirection::from($row->direction),
            $row->reference_value, $row->reference_ambiguous, $row->ineligibility_mask !== 0,
            $row->allocation_available,
        );
    }
}
