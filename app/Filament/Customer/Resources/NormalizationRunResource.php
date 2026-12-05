<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\NormalizationRunResource\Pages;
use App\Filament\Customer\Transactions\CustomerTransactionsResource;
use App\Filament\Customer\Transactions\TransactionFilters;
use App\Models\User;
use App\Modules\Transactions\Enums\CustomerNormalizationState;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Queries\NormalizationStatusQuery;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends CustomerTransactionsResource<NormalizationExecution> */
final class NormalizationRunResource extends CustomerTransactionsResource
{
    protected static ?string $model = NormalizationExecution::class;

    protected static ?string $slug = 'normalization-runs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('transactions.run');
    }

    public static function getPluralModelLabel(): string
    {
        return __('transactions.runs');
    }

    /** @return Builder<NormalizationExecution> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(NormalizationStatusQuery::class)->history($actor));
    }

    public static function table(Table $table): Table
    {
        $states = collect(NormalizationStatus::cases())->mapWithKeys(fn (NormalizationStatus $status): array => [
            $status->value => __('transactions.durable_state.'.$status->value),
        ])->all();

        return $table->columns([
            TextColumn::make('source_name')->label(__('Data source'))->wrap(),
            TextColumn::make('import_name')->label(__('transactions.prepared_import'))->wrap()
                ->description(fn (NormalizationExecution $record): string => '#'.$record->import_batch_id),
            TextColumn::make('source_sequence')->label(__('transactions.source_sequence')),
            TextColumn::make('customer_state')->label(__('Status'))->badge()
                ->formatStateUsing(fn (string $state): string => __('transactions.state.'.$state))
                ->color(fn (string $state): string => CustomerNormalizationState::from($state)->color()),
            TextColumn::make('processed_rows')->label(__('transactions.committed_progress'))
                ->formatStateUsing(fn (int $state, NormalizationExecution $record): string => $state.' / '.$record->expected_row_count),
            TextColumn::make('requested_at')->label(__('transactions.request_time'))->dateTime(),
            TextColumn::make('published_at')->label(__('transactions.publication_time'))->dateTime()->placeholder(__('transactions.unpublished_label')),
            TextColumn::make('published_results')->label(__('transactions.published_results'))->wrap()
                ->state(fn (NormalizationExecution $record): ?string => $record->published_at === null ? null : __('transactions.outcome_summary', [
                    'new' => $record->materialized_count, 'observed' => $record->observed_count,
                    'conflicts' => $record->conflict_count, 'rejected' => $record->rejected_count,
                ])),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('requested_at')->orderByDesc('run_key'))
            ->defaultKeySort(false)->paginationMode(PaginationMode::Cursor)->paginated([15, 30, 50])->defaultPaginationPageOption(15)
            ->filters([
                TransactionFilters::source('normalization_executions.data_source_id'),
                SelectFilter::make('status')->label(__('transactions.execution_state'))->options($states)
                    ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->where('normalization_executions.status', $data['value']))),
                TransactionFilters::dates('requested', __('transactions.request_date'), 'normalization_executions.requested_at', timestamp: true),
            ])->recordActions([self::recordLink()])
            ->emptyStateHeading(__('transactions.no_runs'))->emptyStateDescription(__('transactions.no_runs_help'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListNormalizationRuns::route('/'), 'view' => Pages\ViewNormalizationRun::route('/{record}')];
    }
}
