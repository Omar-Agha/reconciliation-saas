<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Policy;

use App\Modules\DataSources\Enums\DataSourceClassification;

enum SourceRole: string
{
    case Orders = 'orders';
    case PaymentProvider = 'payment_provider';
    case BankAccount = 'bank_account';

    public function label(): string
    {
        return DataSourceClassification::from($this->value)->label();
    }

    public function accepts(DataSourceClassification $classification): bool
    {
        return $classification === DataSourceClassification::Other || $classification->value === $this->value;
    }
}
