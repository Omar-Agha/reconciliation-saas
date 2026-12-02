<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\DataSourceResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\DataSourceResource;
use App\Models\User;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use Filament\Resources\Pages\CreateRecord;

final class CreateDataSource extends CreateRecord
{
    protected static string $resource = DataSourceResource::class;

    protected function handleRecordCreation(array $data): DataSource
    {
        return DataSourceResource::saveFromForm(fn (): DataSource => app(CustomerAccess::class)->run(
            fn (User $actor): DataSource => app(ManageDataSources::class)->create($actor, $data),
        ));
    }
}
