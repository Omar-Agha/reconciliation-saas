<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Exceptions\ListExceptionCases;
use App\Filament\Customer\Exceptions\ViewExceptionCase;
use App\Filament\Customer\Reconciliation\Forms;
use App\Filament\Customer\Reconciliation\ReconciliationResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\CaseStatus;
use App\Modules\Exceptions\Classification;
use App\Modules\Exceptions\ExceptionCase;
use App\Modules\Exceptions\InvestigationAccess;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** @extends ReconciliationResource<ExceptionCase> */
final class ExceptionCaseResource extends ReconciliationResource
{
    protected static ?string $model = ExceptionCase::class;

    protected static ?string $slug = 'exceptions';

    protected static ?int $navigationSort = 40;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getModelLabel(): string
    {
        return __('exceptions.case');
    }

    public static function getPluralModelLabel(): string
    {
        return __('exceptions.title');
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (! parent::getAuthorizationResponse($action, $record)->allowed()) {
            return Response::deny();
        }

        try {
            app(CustomerAccess::class)->run(fn (User $actor) => app(InvestigationAccess::class)->member($actor));

            return Response::allow();
        } catch (AuthorizationException) {
            return Response::deny();
        }
    }

    /** @return Builder<ExceptionCase> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->cases($actor));
    }

    public static function table(Table $table): Table
    {
        return self::customerTable($table)->paginated([25])->defaultPaginationPageOption(25)
            ->query(fn () => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->listing($actor)))
            ->columns([
                TextColumn::make('id')->label(__('exceptions.case'))->formatStateUsing(fn (int $state): string => '#'.$state)
                    ->description(fn (ExceptionCase $record): string => __('exceptions.kinds.'.$record->kind)),
                TextColumn::make('configuration_name')->label(__('reconciliation.configuration'))->wrap()
                    ->description(fn (ExceptionCase $record): string => __('reconciliation.run_number', ['id' => $record->getAttribute('latest_run_id')])),
                TextColumn::make('status')->label(__('exceptions.status'))->badge()
                    ->formatStateUsing(fn (CaseStatus $state): string => __('exceptions.statuses.'.$state->value)),
                TextColumn::make('classification')->label(__('exceptions.classification'))
                    ->formatStateUsing(fn (Classification $state): string => __('exceptions.classifications.'.$state->value)),
                TextColumn::make('assignee_name')->label(__('exceptions.assignee'))
                    ->state(fn (ExceptionCase $record): string => $record->getAttribute('assignee_name')
                        ?? __($record->assignee_membership_id === null ? 'exceptions.unassigned' : 'exceptions.needs_reassignment')),
                TextColumn::make('activity_at')->label(__('exceptions.activity'))->dateTime(),
            ])->defaultSort(fn (Builder $query) => $query->orderByDesc('exception_cases.activity_at')->orderByDesc('exception_cases.id'))->defaultKeySort(false)
            ->filters([
                SelectFilter::make('status')->label(__('exceptions.status'))->attribute('exception_cases.status')
                    ->options(array_combine(array_column(CaseStatus::cases(), 'value'),
                        array_map(fn (CaseStatus $status) => __('exceptions.statuses.'.$status->value), CaseStatus::cases()))),
                SelectFilter::make('classification')->label(__('exceptions.classification'))->attribute('exception_cases.classification')
                    ->options(array_combine(array_column(Classification::cases(), 'value'),
                        array_map(fn (Classification $item) => __('exceptions.classifications.'.$item->value), Classification::cases()))),
                SelectFilter::make('assignment')->label(__('exceptions.assignee'))->options(['mine' => __('exceptions.mine'), 'unassigned' => __('exceptions.unassigned')])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'mine' => $query->where('exception_cases.assignee_user_id', auth()->id())->whereNotNull('assignee.id'),
                        'unassigned' => $query->whereNull('assignee.id'),
                        default => $query,
                    }),
                Filter::make('configuration')->label(__('reconciliation.configuration'))->schema([Forms::configuration()->required(false)])
                    ->query(fn (Builder $query, array $data) => $query->when(TransactionDisplay::filterId($data['configuration_id'] ?? null),
                        fn (Builder $query, int $id) => $query->where('exception_cases.configuration_id', $id))),
            ])->emptyStateHeading(__('exceptions.empty'))->emptyStateDescription(__('exceptions.empty_help'));
    }

    public static function getPages(): array
    {
        return ['index' => ListExceptionCases::route('/'), 'view' => ViewExceptionCase::route('/{record}')];
    }
}
