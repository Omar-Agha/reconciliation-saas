<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\Money;

final readonly class FinancialFacts
{
    /** @param array<'gross'|'fee'|'net', Money> $components */
    public function __construct(
        public Money $magnitude,
        public string $civilDate,
        public ?TransactionDirection $direction,
        public ?string $instant = null,
        public array $components = [],
    ) {}
}
