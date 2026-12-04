<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

use RuntimeException;

final class MoneyException extends RuntimeException
{
    public function __construct(public readonly MoneyError $reason)
    {
        parent::__construct($reason->value);
    }
}
