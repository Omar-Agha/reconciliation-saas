<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\Reconciliation\ConfigurationActions;
use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
use Filament\Resources\Pages\ListRecords;

final class ListReconciliationConfigurations extends ListRecords
{
    protected static string $resource = ReconciliationConfigurationResource::class;

    protected function getHeaderActions(): array
    {
        return [ConfigurationActions::create()];
    }
}
