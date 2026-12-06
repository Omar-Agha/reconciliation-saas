<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Policy;

use App\Modules\Transactions\Enums\TransactionDirection;

enum DirectionPair: string
{
    case DebitDebit = 'debit_debit';
    case DebitCredit = 'debit_credit';
    case CreditDebit = 'credit_debit';
    case CreditCredit = 'credit_credit';

    public function bit(): int
    {
        return match ($this) {
            self::DebitDebit => 1,
            self::DebitCredit => 2,
            self::CreditDebit => 4,
            self::CreditCredit => 8,
        };
    }

    public static function ordered(TransactionDirection $left, TransactionDirection $right): self
    {
        return self::from($left->value.'_'.$right->value);
    }
}
