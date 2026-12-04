<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

use LogicException;

final readonly class ResolvedCurrency
{
    /**
     * @internal Resolve currency through CurrencyCatalog rather than constructing metadata from input.
     */
    public function __construct(
        public string $code,
        public int $scale,
        public int $catalogEdition,
    ) {
        if ($scale < 0 || $scale > 4) {
            throw new LogicException('Currency catalog scale must be between zero and four.');
        }
    }
}
