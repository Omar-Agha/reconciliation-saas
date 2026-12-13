<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\Reconciliation\RunActions;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use Filament\Resources\Pages\ListRecords;

final class ListReconciliationRuns extends ListRecords
{
    protected static string $resource = ReconciliationRunResource::class;

    protected function getHeaderActions(): array
    {
        return [RunActions::start()];
    }
}
