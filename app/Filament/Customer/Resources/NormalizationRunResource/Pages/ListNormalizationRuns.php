<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\NormalizationRunResource\Pages;

use App\Filament\Customer\Resources\NormalizationRunResource;
use Filament\Resources\Pages\ListRecords;

final class ListNormalizationRuns extends ListRecords
{
    protected static string $resource = NormalizationRunResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(NormalizationRunResource::canViewAny(), 403);
    }
}
