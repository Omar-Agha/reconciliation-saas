<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\DataSourceResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\DataSourceResource;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Filament\Customer\Transactions\SourceIdentityAction;
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Queries\IngestionOverviewQuery;
use App\Modules\Ingestion\Queries\MappingTemplateQuery;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

final class ViewDataSource extends ViewRecord
{
    protected static string $resource = DataSourceResource::class;

    protected function getHeaderActions(): array
    {
        $source = $this->getRecord();
        abort_unless($source instanceof DataSource, 404);

        return [
            Action::make('newImport')->label(__('New import'))
                ->authorize(fn (): bool => ImportBatchResource::canCreate())
                ->visible(fn (): bool => $source->isActive())
                ->url(ImportBatchResource::getUrl('source-create', ['source' => $source->id])),
            SourceIdentityAction::make($source->id),
            EditAction::make(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getInfolistContentComponent(),
            View::make('filament.customer.transactions.source-identity')->viewData(function (): array {
                $source = $this->getRecord();
                abort_unless($source instanceof DataSource, 404);

                return ['identity' => SourceIdentityAction::details($source->id)];
            }),
            View::make('filament.customer.ingestion.source-overview')->viewData(function (): array {
                $source = $this->getRecord();
                abort_unless($source instanceof DataSource, 404);

                return app(CustomerAccess::class)->run(fn (User $actor): array => [
                    'source' => $source,
                    'overview' => app(IngestionOverviewQuery::class)->forActor($actor, $source->id),
                    'templates' => app(MappingTemplateQuery::class)->forActor($actor)->where('data_source_id', $source->id)
                        ->orderBy('name')->limit(5)->get(['id', 'name', 'archived_at']),
                ]);
            }),
        ]);
    }
}
