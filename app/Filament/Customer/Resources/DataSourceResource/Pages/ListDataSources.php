<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\DataSourceResource\Pages;

use App\Filament\Customer\Resources\DataSourceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListDataSources extends ListRecords
{
    protected static string $resource = DataSourceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
