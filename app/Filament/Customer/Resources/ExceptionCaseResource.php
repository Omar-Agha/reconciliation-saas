<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Exceptions\InvestigationDisplay;
use App\Filament\Customer\Exceptions\ListExceptionCases;
use App\Filament\Customer\Exceptions\ViewExceptionCase;
use App\Filament\Customer\Reconciliation\Display;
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
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Grid;
use Filament\Tables\Columns\Layout\Stack;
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
        $url = fn (ExceptionCase $record): string => self::getUrl('view', ['record' => $record, 'occurrence' => $record->getAttribute('latest_id')]);

        return self::customerTable($table)->enforcePaginationPageOptions()->paginated([25])->defaultPaginationPageOption(25)
            ->query(fn () => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->listing($actor)))
            ->recordUrl($url)->recordActions([
                Action::make('view')->icon(Heroicon::Eye)->url($url)
                    ->label(fn (ExceptionCase $record) => __('exceptions.view_case', ['id' => $record->id])),
            ])
            ->searchable()->searchPlaceholder(__('exceptions.search'))
            ->searchUsing(fn (Builder $query, string $search) => app(CaseQueries::class)->search($query, $search))
            ->columns([
                Grid::make(['md' => 2, 'xl' => 3])->schema([
                    Stack::make([
                        TextColumn::make('id')->wrap()->weight('semibold')
                            ->formatStateUsing(fn (ExceptionCase $record): string => __('exceptions.number', ['id' => $record->id]).' · '.InvestigationDisplay::subject($record->getAttribute('outcome'))),
                        TextColumn::make('reference_value')->wrap()->placeholder(__('reconciliation.reference').' · '.__('transactions.missing')),
                        TextColumn::make('amount_minor')->wrap()->formatStateUsing(fn (ExceptionCase $record): string => InvestigationDisplay::amount($record)),
                    ])->space(1),
                    Stack::make([
                        TextColumn::make('status')->badge()->color(fn (CaseStatus $state) => InvestigationDisplay::color($state))
                            ->formatStateUsing(fn (CaseStatus $state): string => __('exceptions.statuses.'.$state->value)),
                        TextColumn::make('classification')->wrap()
                            ->state(fn (ExceptionCase $record): string => InvestigationDisplay::classification($record->classification?->value)),
                        TextColumn::make('assignee_name')->wrap()
                            ->state(fn (ExceptionCase $record): string => __('exceptions.assignee').' · '.InvestigationDisplay::assignee($record)),
                    ])->space(1),
                    Stack::make([
                        TextColumn::make('configuration_name')->wrap(),
                        TextColumn::make('latest_run_id')->wrap()->formatStateUsing(fn (int $state): string => __('exceptions.latest', ['id' => $state])),
                        TextColumn::make('activity_at')->wrap()->color('gray')
                            ->formatStateUsing(fn (ExceptionCase $record): string => __('exceptions.activity_at').' · '.Display::decisionTime($record->activity_at)),
                    ])->space(1),
                ]),
            ])->defaultSort(fn (Builder $query) => $query->orderByDesc('cursor_activity')->orderByDesc('exception_cases.id'))->defaultKeySort(false)
            ->filters([
                SelectFilter::make('status')->label(__('exceptions.status'))->attribute('exception_cases.status')
                    ->options(array_combine(array_column(CaseStatus::cases(), 'value'),
                        array_map(fn (CaseStatus $status) => __('exceptions.statuses.'.$status->value), CaseStatus::cases()))),
                SelectFilter::make('classification')->label(__('exceptions.classification'))->attribute('exception_cases.classification')
                    ->options(array_combine(array_column(Classification::cases(), 'value'),
                        array_map(fn (Classification $item) => __('exceptions.classifications.'.$item->value), Classification::cases()))),
                SelectFilter::make('assignment')->label(__('exceptions.assignee'))->options(['mine' => __('exceptions.mine'), 'unassigned' => __('exceptions.unassigned')])
                    ->query(fn (Builder $query, array $data) => self::assignment($query, $data['value'] ?? null)),
                Filter::make('configuration')->label(__('reconciliation.configuration'))->schema([Forms::configuration()->required(false)])
                    ->query(fn (Builder $query, array $data) => $query->when(TransactionDisplay::filterId($data['configuration_id'] ?? null),
                        fn (Builder $query, int $id) => $query->where('exception_cases.configuration_id', $id))),
            ])->emptyStateHeading(__('exceptions.empty'))->emptyStateDescription(__('exceptions.empty_help'));
    }

    public static function assignment(Builder $query, ?string $value): Builder
    {
        return match ($value) {
            'mine' => $query->where('exception_cases.assignee_user_id', auth()->id())->whereNotNull('assignee.id'),
            'unassigned' => $query->whereNull('assignee.id'),
            default => $query,
        };
    }

    public static function getPages(): array
    {
        return ['index' => ListExceptionCases::route('/'), 'view' => ViewExceptionCase::route('/{record}')];
    }
}
