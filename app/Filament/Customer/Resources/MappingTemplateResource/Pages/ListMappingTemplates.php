<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\MappingTemplateResource\Pages;

use App\Filament\Customer\Resources\MappingTemplateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListMappingTemplates extends ListRecords
{
    protected static string $resource = MappingTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('New mapping template'))];
    }
}
