<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\Forms;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationRuns;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationFindings;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationReport;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationRun;
use App\Filament\Customer\Reconciliation\ReconciliationResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Filament\Customer\Transactions\TransactionFilters;
use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends ReconciliationResource<ReconciliationRun> */
final class ReconciliationRunResource extends ReconciliationResource
{
    protected static ?string $model = ReconciliationRun::class;

    protected static ?string $slug = 'reconciliation-runs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('reconciliation.run');
    }

    public static function getPluralModelLabel(): string
    {
        return __('reconciliation.runs');
    }

    /** @return Builder<ReconciliationRun> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(CustomerReconciliation::class)->runs($actor));
    }

    public static function table(Table $table): Table
    {
        return self::customerTable($table)->columns([
            TextColumn::make('id')->label(__('reconciliation.run'))->prefix('#')
                ->description(fn (ReconciliationRun $record): string => $record->admitted_at->toDateTimeString()),
            TextColumn::make('configuration_name')->label(__('reconciliation.configuration'))->wrap()
                ->description(fn (ReconciliationRun $record): string => __('reconciliation.version_number', ['version' => $record->getAttribute('policy_number')])),
            TextColumn::make('left_name')->label(__('reconciliation.left_source'))->wrap()
                ->description(fn (ReconciliationRun $record): string => $record->left_from.' – '.$record->left_through),
            TextColumn::make('right_name')->label(__('reconciliation.right_source'))->wrap()
                ->description(fn (ReconciliationRun $record): string => $record->right_from.' – '.$record->right_through),
            TextColumn::make('display_state')->label(__('reconciliation.status'))->badge()
                ->formatStateUsing(fn (string $state): string => __('reconciliation.state.'.$state))
                ->description(function (ReconciliationRun $record): ?string {
                    $stage = $record->getAttribute('execution_state') === 'processing' ? ProcessingStage::forRun($record) : null;

                    return $stage === null ? null : __('reconciliation.stages.'.$stage->value);
                }),
            TextColumn::make('accepted_count')->label(__('reconciliation.matches')),
            TextColumn::make('report')->label(__('reconciliation.report'))
                ->state(fn (ReconciliationRun $record): string => __($record->financial_stage === FinancialStage::Completed
                    ? 'reconciliation.report_ready' : 'reconciliation.report_pending')),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('reconciliation_runs.id'))->defaultKeySort(false)->filters([
            Filter::make('configuration')->label(__('reconciliation.configuration'))->schema([Forms::configuration()->required(false)])
                ->query(fn (Builder $query, array $data): Builder => $query->when(TransactionDisplay::filterId($data['configuration_id'] ?? null),
                    fn (Builder $query, int $id): Builder => $query->where('reconciliation_runs.configuration_id', $id))),
            SelectFilter::make('execution')->label(__('reconciliation.status'))->options(Display::options('state', ExecutionState::cases()))
                ->query(fn (Builder $query, array $data): Builder => $query->when(ExecutionState::tryFrom((string) ($data['value'] ?? '')),
                    fn (Builder $query, ExecutionState $state): Builder => $query->where('e.state', $state->value))),
            SelectFilter::make('purpose')->label(__('reconciliation.purpose'))->options(Display::options('purposes', ReconciliationPurpose::cases()))
                ->query(fn (Builder $query, array $data): Builder => $query->when(ReconciliationPurpose::tryFrom((string) ($data['value'] ?? '')),
                    fn (Builder $query, ReconciliationPurpose $purpose): Builder => $query->where('reconciliation_runs.purpose_code', $purpose->value))),
            TransactionFilters::dates('admission', __('reconciliation.admitted'), 'reconciliation_runs.admitted_at', timestamp: true),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReconciliationRuns::route('/'), 'view' => ViewReconciliationRun::route('/{record}'),
            'summary' => ViewReconciliationReport::route('/{record}/summary'), 'findings' => ViewReconciliationFindings::route('/{record}/findings')];
    }
}
