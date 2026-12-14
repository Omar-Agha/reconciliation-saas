<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\Forms;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationMatches;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationMatch;
use App\Filament\Customer\Reconciliation\ReconciliationResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Filament\Customer\Transactions\TransactionFilters;
use App\Models\User;
use App\Modules\Reconciliation\Models\ReconciliationMatch;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends ReconciliationResource<ReconciliationMatch> */
final class ReconciliationMatchResource extends ReconciliationResource
{
    protected static ?string $model = ReconciliationMatch::class;

    protected static ?string $slug = 'reconciliation-matches';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('reconciliation.match');
    }

    public static function getPluralModelLabel(): string
    {
        return __('reconciliation.matches');
    }

    /** @return Builder<ReconciliationMatch> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(CustomerReconciliation::class)->matches($actor));
    }

    public static function table(Table $table): Table
    {
        return self::customerTable($table)->modifyQueryUsing(fn (Builder $query, ListReconciliationMatches $livewire): Builder => $livewire
            ->run === null ? $query : $query->where('reconciliation_matches.run_id', $livewire->run))
            ->columns([
                TextColumn::make('reference_value')->label(__('reconciliation.reference'))->wrap()
                    ->url(fn (ReconciliationMatch $record): string => self::getUrl('view', ['record' => $record]))
                    ->placeholder(__('transactions.missing'))
                    ->description(fn (ReconciliationMatch $record): string => __('reconciliation.match_number', ['id' => $record->getKey()])),
                TextColumn::make('source_pair')->label(__('reconciliation.source_pair'))->wrap()
                    ->state(fn (ReconciliationMatch $record): string => $record->getAttribute('left_name').' · '.$record->getAttribute('right_name')),
                TextColumn::make('exact_amount')->label(__('reconciliation.reconciled_amount'))
                    ->state(fn (ReconciliationMatch $record): string => Display::amount((string) $record->left_minor, $record->currency_scale, $record->currency_code)),
                TextColumn::make('purpose_code')->label(__('reconciliation.purpose'))
                    ->formatStateUsing(fn (string $state): string => __('reconciliation.purposes.'.$state)),
                TextColumn::make('configuration_name')->label(__('reconciliation.configuration'))->wrap()
                    ->description(fn (ReconciliationMatch $record): string => __('reconciliation.run_number', ['id' => $record->run_id])),
                TextColumn::make('decided_at')->label(__('reconciliation.decision_time'))
                    ->formatStateUsing(fn (string $state): string => Display::decisionTime(CarbonImmutable::parse($state))),
                TextColumn::make('current_evidence_status')->label(__('reconciliation.current_evidence_status'))->badge()
                    ->state(fn (ReconciliationMatch $record, ListReconciliationMatches $livewire): string => $livewire->currentEvidence((int) $record->getKey()))
                    ->color(fn (string $state): string => $state === 'disputed' ? 'warning' : 'gray')
                    ->formatStateUsing(fn (string $state): string => __('reconciliation.evidence_status.'.$state)),
            ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('reconciliation_matches.id'))->defaultKeySort(false)
            ->filters([
                Filter::make('configuration')->label(__('reconciliation.configuration'))->schema([Forms::configuration()->required(false)])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(TransactionDisplay::filterId($data['configuration_id'] ?? null),
                        fn (Builder $query, int $id): Builder => $query->where('r.configuration_id', $id))),
                SelectFilter::make('purpose')->label(__('reconciliation.purpose'))->options(Display::options('purposes', ReconciliationPurpose::cases()))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(ReconciliationPurpose::tryFrom((string) ($data['value'] ?? '')),
                        fn (Builder $query, ReconciliationPurpose $purpose): Builder => $query->where('reconciliation_matches.purpose_code', $purpose->value))),
                TransactionFilters::dates('decision', __('reconciliation.decision_time'), 'reconciliation_matches.decided_at', timestamp: true),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReconciliationMatches::route('/'), 'view' => ViewReconciliationMatch::route('/{record}')];
    }
}
