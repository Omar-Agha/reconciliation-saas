<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Enums;

enum DataSourceClassification: string
{
    case Orders = 'orders';
    case PaymentProvider = 'payment_provider';
    case BankAccount = 'bank_account';
    case AccountingLedger = 'accounting_ledger';
    case Logistics = 'logistics';
    case FinancialPartner = 'financial_partner';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Orders => __('Orders'),
            self::PaymentProvider => __('Payment provider'),
            self::BankAccount => __('Bank account'),
            self::AccountingLedger => __('Accounting ledger'),
            self::Logistics => __('Logistics'),
            self::FinancialPartner => __('Financial partner'),
            self::Other => __('Other'),
        };
    }
}
