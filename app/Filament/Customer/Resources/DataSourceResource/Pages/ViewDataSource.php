<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\DataSourceResource\Pages;

use App\Filament\Customer\Resources\DataSourceResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

final class ViewDataSource extends ViewRecord
{
    protected static string $resource = DataSourceResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}
