<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Policy;

enum ReconciliationPurpose: string
{
    case OrderCollection = 'order_collection';
    case ProviderSettlement = 'provider_settlement';

    public function label(): string
    {
        return match ($this) {
            self::OrderCollection => __('Order collection'),
            self::ProviderSettlement => __('Provider settlement'),
        };
    }

    public function leftRole(): SourceRole
    {
        return match ($this) {
            self::OrderCollection => SourceRole::Orders,
            self::ProviderSettlement => SourceRole::PaymentProvider,
        };
    }

    public function rightRole(): SourceRole
    {
        return match ($this) {
            self::OrderCollection => SourceRole::PaymentProvider,
            self::ProviderSettlement => SourceRole::BankAccount,
        };
    }
}
