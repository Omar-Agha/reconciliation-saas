<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationConfigurations;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationConfiguration;
use App\Filament\Customer\Reconciliation\ReconciliationResource;
use App\Models\User;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends ReconciliationResource<Configuration> */
final class ReconciliationConfigurationResource extends ReconciliationResource
{
    protected static ?string $model = Configuration::class;

    protected static ?string $slug = 'reconciliation-configurations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return __('reconciliation.configuration');
    }

    public static function getPluralModelLabel(): string
    {
        return __('reconciliation.configurations');
    }

    /** @return Builder<Configuration> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(CustomerReconciliation::class)->configurations($actor));
    }

    public static function table(Table $table): Table
    {
        return self::customerTable($table)->columns([
            TextColumn::make('name')->label(__('reconciliation.name'))->wrap()->searchable(query: fn (Builder $query, string $search): Builder => $query
                ->where('name', 'ilike', CustomerReconciliation::namePattern($search))),
            TextColumn::make('purpose_code')->label(__('reconciliation.purpose'))->formatStateUsing(fn (ReconciliationPurpose $state): string => __('reconciliation.purposes.'.$state->value)),
            TextColumn::make('leftSource.name')->label(__('reconciliation.left_source'))->wrap()
                ->description(fn (Configuration $record): ?string => $record->leftSource !== null && (! $record->leftSource->isActive()
                    || ! $record->left_role->accepts($record->leftSource->classification)) ? __('reconciliation.source_unavailable') : null),
            TextColumn::make('rightSource.name')->label(__('reconciliation.right_source'))->wrap()
                ->description(fn (Configuration $record): ?string => $record->rightSource !== null && (! $record->rightSource->isActive()
                    || ! $record->right_role->accepts($record->rightSource->classification)) ? __('reconciliation.source_unavailable') : null),
            TextColumn::make('activeVersion.version_number')->label(__('reconciliation.policy_version'))->placeholder('—'),
            TextColumn::make('status')->label(__('reconciliation.status'))->badge()
                ->formatStateUsing(fn (ConfigurationStatus $state): string => __('reconciliation.configuration_state.'.$state->value)),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('purpose_code')->label(__('reconciliation.purpose'))->options(Display::options('purposes', ReconciliationPurpose::cases())),
            SelectFilter::make('status')->label(__('reconciliation.status'))->options(Display::options('configuration_state', ConfigurationStatus::cases())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReconciliationConfigurations::route('/'), 'view' => ViewReconciliationConfiguration::route('/{record}')];
    }
}
