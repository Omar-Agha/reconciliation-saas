<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\FinancialTransactionResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\FinancialTransactionResource;
use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Queries\CustomerObservationHistory;
use App\Modules\Transactions\Queries\CustomerTransactionDetail;
use Filament\Resources\Pages\ViewRecord;

final class ViewTransaction extends ViewRecord
{
    protected static string $resource = FinancialTransactionResource::class;

    protected string $view = 'filament.customer.transactions.transaction';

    public function getTitle(): string
    {
        return __('transactions.numbered_transaction', ['id' => $this->getRecord()->getKey()]);
    }

    protected function getViewData(): array
    {
        $id = (int) $this->getRecord()->getKey();

        return app(CustomerAccess::class)->run(function (User $actor) use ($id): array {
            $transaction = app(CustomerTransactionDetail::class)->find($actor, $id);
            $history = app(CustomerObservationHistory::class)->accepted($actor, $id);
            $history->withPath(FinancialTransactionResource::getUrl('view', ['record' => $id]))->fragment('evidence-lineage');

            return [
                'transaction' => $transaction,
                'history' => $history,
                'original' => app(CustomerAccess::class)->allows(OrganizationPermission::DownloadOriginalEvidence),
            ];
        });
    }
}
