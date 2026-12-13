<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\FinancialTransactionResource\Pages;

use App\Filament\Customer\Resources\FinancialTransactionResource;
use Filament\Resources\Pages\ListRecords;

final class ListTransactions extends ListRecords
{
    protected static string $resource = FinancialTransactionResource::class;

    public function getSubheading(): string
    {
        return __('transactions.source_transactions_help');
    }

    protected function authorizeAccess(): void
    {
        abort_unless(FinancialTransactionResource::canViewAny(), 403);
    }
}
