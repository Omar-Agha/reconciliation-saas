<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\CustomerIngestionResource;
use App\Filament\Customer\Ingestion\IngestionDisplay;
use App\Filament\Customer\Resources\MappingTemplateResource\Pages;
use App\Models\User;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Queries\MappingTemplateQuery;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends CustomerIngestionResource<MappingTemplate> */
final class MappingTemplateResource extends CustomerIngestionResource
{
    protected static ?string $model = MappingTemplate::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('Mapping template');
    }

    /** @return Builder<MappingTemplate> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(MappingTemplateQuery::class)->forActor($actor));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            IngestionDisplay::sourceSelect()->required(),
            TextInput::make('name')->label(__('Template name'))->maxLength(120)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['dataSource:id,name', 'createdBy:id,name'])->withCount('versions'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('dataSource.name')->label(__('Data source'))->searchable()->sortable(),
                TextColumn::make('versions_count')->label(__('Versions'))->sortable(),
                TextColumn::make('createdBy.name')->label(__('Created by')),
                TextColumn::make('created_at')->label(__('Created'))->dateTime()->sortable(),
                TextColumn::make('availability')->label(__('Status'))->state(fn (MappingTemplate $record): string => $record->archived_at ? __('Archived') : __('Active'))
                    ->badge()->color(fn (MappingTemplate $record): string => $record->archived_at ? 'gray' : 'success'),
            ])
            ->defaultSort('created_at', 'desc')->paginated([15, 30, 50])->defaultPaginationPageOption(15)
            ->filters([IngestionDisplay::sourceFilter()])
            ->recordActions([ViewAction::make()])
            ->emptyStateHeading(__('No mapping templates found'))
            ->emptyStateDescription(__('A reusable mapping binds a source’s column layout to financial fields.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMappingTemplates::route('/'),
            'create' => Pages\CreateMappingTemplate::route('/create'),
            'view' => Pages\ViewMappingTemplate::route('/{record}'),
        ];
    }
}
