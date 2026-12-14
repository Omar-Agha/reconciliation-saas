<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\FinancialTransactionResource\Pages;
use App\Filament\Customer\Transactions\CustomerTransactionsResource;
use App\Filament\Customer\Transactions\TransactionDisplay as Display;
use App\Filament\Customer\Transactions\TransactionFilters;
use App\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Queries\CustomerTransactionAccess;
use App\Modules\Transactions\Queries\CustomerTransactionCatalog;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends CustomerTransactionsResource<FinancialTransaction> */
final class FinancialTransactionResource extends CustomerTransactionsResource
{
    protected static ?string $model = FinancialTransaction::class;

    protected static ?string $slug = 'transactions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return __('transactions.transaction');
    }

    public static function getPluralModelLabel(): string
    {
        return __('transactions.transactions');
    }

    /** @return Builder<FinancialTransaction> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(CustomerTransactionCatalog::class)->forActor($actor));
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('source_name')->label(__('Data source'))->wrap(),
            TextColumn::make('stable_external_id')->label(__('transactions.external_id'))->wrap()
                ->visible(fn (): bool => app(CustomerAccess::class)->run(
                    fn (User $actor, TenantContext $tenant): bool => CustomerTransactionAccess::administersIdentity($tenant->membership()->role),
                ))->placeholder(__('transactions.missing')),
            TextColumn::make('transaction_date')->label(__('Transaction date'))->date(),
            TextColumn::make('amount_minor')->label(__('transactions.primary_amount'))
                ->formatStateUsing(fn (string $state, FinancialTransaction $record): string => Display::exact($state, $record->currency_scale).' '.$record->currency_code),
            TextColumn::make('direction')->label(__('transactions.direction'))
                ->state(fn (FinancialTransaction $record): string => __('transactions.direction_value.'.($record->direction->value ?? 'unknown'))),
            TextColumn::make('reference')->label(__('transactions.reference'))->wrap()
                ->state(function (FinancialTransaction $record): ?string {
                    $values = json_decode($record->getAttribute('reference_values'), true, flags: JSON_THROW_ON_ERROR);

                    return count($values) > 1 ? __('transactions.ambiguous') : ($values[0] ?? null);
                })->placeholder(__('transactions.missing')),
            TextColumn::make('uses_stable_identity')->label(__('transactions.identity_mode'))
                ->formatStateUsing(fn (bool $state): string => Display::identity($state ? TransactionIdentityMode::StableExternal : TransactionIdentityMode::RowOnly))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('id')->label(__('transactions.transaction_id'))->formatStateUsing(fn (int $state): string => '#'.$state)
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('automatically_eligible')->label(__('transactions.eligibility'))->badge()
                ->formatStateUsing(fn (bool $state): string => __($state ? 'transactions.eligible' : 'transactions.ineligible'))
                ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('transaction_date')->orderByDesc('transaction_key'))
            ->defaultKeySort(false)->paginationMode(PaginationMode::Cursor)->paginated([15, 30, 50])->defaultPaginationPageOption(15)
            ->filters([
                TransactionFilters::source('financial_transactions.data_source_id'),
                Filter::make('import')->label(__('Import'))->schema([
                    TextInput::make('id')->label(__('transactions.import_id'))->integer()->minValue(1),
                ])->query(function (Builder $query, array $data): Builder {
                    if (filled($data['id'] ?? null)) {
                        app(CustomerAccess::class)->run(fn (User $actor) => app(CustomerTransactionCatalog::class)
                            ->filterImport($actor, $query, Display::filterId($data['id']) ?? 0));
                    }

                    return $query;
                }),
                Filter::make('currency')->label(__('Currency'))->schema([TextInput::make('code')->label(__('Currency'))->maxLength(3)])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(is_string($data['code'] ?? null) && filled($data['code']),
                        fn (Builder $query): Builder => $query->where('financial_transactions.currency_code', strtoupper(trim($data['code']))))),
                TransactionFilters::dates('civil_date', __('Transaction date'), 'financial_transactions.transaction_date'),
                SelectFilter::make('direction')->label(__('transactions.direction'))->options([
                    TransactionDirection::Debit->value => __('transactions.direction_value.debit'),
                    TransactionDirection::Credit->value => __('transactions.direction_value.credit'),
                    'unknown' => __('transactions.direction_value.unknown'),
                ])->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null),
                    fn (Builder $query): Builder => $data['value'] === 'unknown'
                        ? $query->whereNull('financial_transactions.direction')
                        : $query->where('financial_transactions.direction', $data['value']))),
                SelectFilter::make('identity')->label(__('transactions.identity_mode'))->options(Display::identities())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->whereNull('financial_transactions.stable_external_id',
                            not: $data['value'] === TransactionIdentityMode::StableExternal->value))),
                SelectFilter::make('eligibility')->label(__('transactions.eligibility'))->options([
                    'yes' => __('transactions.eligible'), 'no' => __('transactions.ineligible'),
                ])->query(function (Builder $query, array $data): Builder {
                    if (filled($data['value'] ?? null)) {
                        app(CustomerAccess::class)->run(fn (User $actor) => app(CustomerTransactionCatalog::class)
                            ->filterEligibility($actor, $query, $data['value'] === 'yes'));
                    }

                    return $query;
                }),
            ], layout: FiltersLayout::AboveContent)->filtersFormColumns(3)->recordActions([self::recordLink()])
            ->emptyStateHeading(__('transactions.no_transactions'))->emptyStateDescription(__('transactions.no_transactions_help'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListTransactions::route('/'), 'view' => Pages\ViewTransaction::route('/{record}')];
    }
}
