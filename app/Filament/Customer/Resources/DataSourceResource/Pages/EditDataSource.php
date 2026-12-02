<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\DataSourceResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\DataSourceResource;
use App\Models\User;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditDataSource extends EditRecord
{
    protected static string $resource = DataSourceResource::class;

    protected function handleRecordUpdate(Model $record, array $data): DataSource
    {
        /** @var DataSource $record */
        return DataSourceResource::saveFromForm(fn (): DataSource => app(CustomerAccess::class)->run(
            fn (User $actor): DataSource => app(ManageDataSources::class)->update($actor, $record->id, $data),
        ));
    }
}
