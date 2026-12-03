<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\DataSourceResource\Pages;
use App\Models\User;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Enums\DataSourceStatus;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\DataSources\Queries\DataSourceQuery;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** @extends resource<DataSource> */
final class DataSourceResource extends Resource
{
    protected static ?string $model = DataSource::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isScopedToTenant = false;

    protected static bool $isGloballySearchable = false;

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): string
    {
        return __('Data Management');
    }

    public static function getModelLabel(): string
    {
        return __('Data source');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Data sources');
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (Filament::getTenant() === null || ! Filament::auth()->user() instanceof User) {
            return Response::deny();
        }

        return app(CustomerAccess::class)->run(fn (): Response => parent::getAuthorizationResponse($action, $record));
    }

    /** @return Builder<DataSource> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(DataSourceQuery::class)->forActor($actor));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(120),
            Select::make('classification')->label(__('Classification'))->options(self::classifications())->required(),
            TextInput::make('account_label')->label(__('Account label'))->maxLength(120),
            TextInput::make('default_currency')->label(__('Default currency'))->maxLength(3)
                ->helperText(__('Optional three-letter code, such as USD. A source may contain multiple currencies.')),
            TextInput::make('timezone')->label(__('Timezone'))->maxLength(64)
                ->helperText(__('Optional IANA timezone, such as Europe/London.')),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label(__('Name')),
            TextEntry::make('classification')->label(__('Classification'))->formatStateUsing(fn (DataSourceClassification $state): string => $state->label()),
            TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn (DataSourceStatus $state): string => $state->label())->badge(),
            TextEntry::make('account_label')->label(__('Account label'))->placeholder(__('Unspecified')),
            TextEntry::make('default_currency')->label(__('Default currency'))->placeholder(__('Unspecified')),
            TextEntry::make('timezone')->label(__('Timezone'))->placeholder(__('Unspecified')),
            TextEntry::make('archived_at')->label(__('Archived at'))->dateTime()->visible(fn (DataSource $record): bool => ! $record->isActive()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('classification')->label(__('Classification'))->formatStateUsing(fn (DataSourceClassification $state): string => $state->label()),
                TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn (DataSourceStatus $state): string => $state->label())->badge(),
                TextColumn::make('account_label')->label(__('Account label'))->searchable()->placeholder(__('Unspecified')),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('classification')->label(__('Classification'))->options(self::classifications()),
                SelectFilter::make('status')->label(__('Status'))->options([
                    DataSourceStatus::Active->value => DataSourceStatus::Active->label(),
                    DataSourceStatus::Archived->value => DataSourceStatus::Archived->label(),
                ]),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('archive')->label(__('Archive'))->icon(Heroicon::OutlinedArchiveBox)
                    ->visible(fn (DataSource $record): bool => $record->isActive())
                    ->authorize(fn (DataSource $record): bool => self::can('archive', $record))
                    ->requiresConfirmation()
                    ->modalDescription(__('The data source and its history will remain available for viewing.'))
                    ->modalSubmitActionLabel(__('Archive'))
                    ->action(function (DataSource $record, ManageDataSources $sources): void {
                        app(CustomerAccess::class)->run(fn (User $actor): DataSource => $sources->archive($actor, $record->id));
                        Notification::make()->title(__('Data source archived'))->success()->send();
                    }),
                Action::make('restore')->label(__('Restore'))->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->visible(fn (DataSource $record): bool => ! $record->isActive())
                    ->authorize(fn (DataSource $record): bool => self::can('restore', $record))
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel(__('Restore'))
                    ->action(function (DataSource $record, ManageDataSources $sources): void {
                        app(CustomerAccess::class)->run(fn (User $actor): DataSource => $sources->restore($actor, $record->id));
                        Notification::make()->title(__('Data source restored'))->success()->send();
                    }),
            ])
            ->emptyStateHeading(__('No data sources found'))
            ->emptyStateDescription(__('Data sources identify the systems and accounts your organization uses.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDataSources::route('/'),
            'create' => Pages\CreateDataSource::route('/create'),
            'view' => Pages\ViewDataSource::route('/{record}'),
            'edit' => Pages\EditDataSource::route('/{record}/edit'),
        ];
    }

    /** @param Closure(): DataSource $save */
    public static function saveFromForm(Closure $save): DataSource
    {
        try {
            return $save();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(Arr::prependKeysWith($exception->errors(), 'data.'));
        }
    }

    /** @return array<string, string> */
    private static function classifications(): array
    {
        return Arr::mapWithKeys(DataSourceClassification::cases(), fn (DataSourceClassification $case): array => [$case->value => $case->label()]);
    }
}
