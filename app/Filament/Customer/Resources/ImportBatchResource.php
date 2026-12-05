<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\CustomerIngestionResource;
use App\Filament\Customer\Ingestion\IngestionDisplay;
use App\Filament\Customer\Resources\ImportBatchResource\Pages;
use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

/** @extends CustomerIngestionResource<ImportBatch> */
final class ImportBatchResource extends CustomerIngestionResource
{
    protected static ?string $model = ImportBatch::class;

    protected static ?string $slug = 'imports';

    protected static ?string $recordTitleAttribute = 'original_filename';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('Import');
    }

    /** @return Builder<ImportBatch> */
    public static function getEloquentQuery(): Builder
    {
        return app(CustomerAccess::class)->run(fn (User $actor): Builder => app(ImportBatchQuery::class)->forActor($actor));
    }

    public static function table(Table $table): Table
    {
        $formats = collect(ImportFileFormat::cases())->mapWithKeys(fn (ImportFileFormat $format): array => [$format->value => strtoupper($format->value)]);
        $canDownload = app(CustomerAccess::class)->allows(OrganizationPermission::DownloadOriginalEvidence);
        $statuses = collect(ImportBatchStatus::cases())->mapWithKeys(fn (ImportBatchStatus $status): array => [$status->value => IngestionDisplay::status($status)]);

        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['dataSource:id,name', 'uploadedBy:id,name', 'currentValidation:id,summary,status']))
            ->columns([
                TextColumn::make('original_filename')->label(__('Original file'))->searchable()->sortable()->wrap(),
                TextColumn::make('dataSource.name')->label(__('Data source'))->searchable()->sortable(),
                TextColumn::make('file_format')->label(__('Format'))->formatStateUsing(fn (ImportFileFormat $state): string => strtoupper($state->value))->badge()->sortable(),
                TextColumn::make('file_size')->label(__('Size'))->formatStateUsing(fn (int $state): string => Number::fileSize($state))->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (ImportBatchStatus $state): string => IngestionDisplay::status($state))
                    ->color(fn (ImportBatchStatus $state): string => IngestionDisplay::color($state))->sortable(),
                TextColumn::make('uploadedBy.name')->label(__('Uploaded by'))->sortable()->toggleable(),
                TextColumn::make('uploaded_at')->label(__('Uploaded'))->dateTime()->sortable(),
                TextColumn::make('published_rows')->label(__('Rows'))->state(fn (ImportBatch $record): ?int => $record->parser_metadata['record_count'] ?? null),
                TextColumn::make('validation_summary')->label(__('Validation result'))->state(static function (ImportBatch $record): ?string {
                    $validation = $record->currentValidation;
                    $summary = $validation?->summary;
                    if ($validation === null || $summary === null) {
                        return $validation === null ? null : IngestionDisplay::outcome($validation->status);
                    }

                    return trans_choice(':count valid row|:count valid rows', $summary['valid']).' · '
                        .trans_choice(':count blocking error|:count blocking errors', $summary['blocking_errors']);
                })->wrap()->toggleable(),
                TextColumn::make('confirmed_at')->label(__('Prepared'))->dateTime()->sortable()->toggleable(),
            ])
            ->defaultSort('uploaded_at', 'desc')
            ->paginated([15, 30, 50])->defaultPaginationPageOption(15)
            ->filters([
                IngestionDisplay::sourceFilter(),
                SelectFilter::make('status')->options($statuses),
                SelectFilter::make('file_format')->label(__('Format'))->options($formats),
                Filter::make('uploaded')->label(__('Upload date'))->schema([
                    DatePicker::make('from')->label(__('Uploaded from')),
                    DatePicker::make('until')->label(__('Uploaded through')),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when(self::dateFilter($data['from'] ?? null), fn (Builder $query, string $from): Builder => $query->whereDate('uploaded_at', '>=', $from))
                    ->when(self::dateFilter($data['until'] ?? null), fn (Builder $query, string $until): Builder => $query->whereDate('uploaded_at', '<=', $until))),
            ])
            ->recordActions([
                Action::make('continue')->label(fn (ImportBatch $record): string => $record->status === ImportBatchStatus::Prepared ? __('View') : __('Open import'))
                    ->icon(Heroicon::OutlinedArrowRight)->url(fn (ImportBatch $record): string => self::getUrl('view', ['record' => $record])),
                Action::make('original')->label(__('Download original'))->icon(Heroicon::OutlinedArrowDownTray)
                    ->authorize(fn (): bool => $canDownload)
                    ->url(fn (ImportBatch $record): string => self::originalUrl($record)),
            ])
            ->emptyStateHeading(__('No imports found'))
            ->emptyStateDescription(__('Upload a CSV or XLSX file from an active source, or adjust the filters.'));
    }

    private static function dateFilter(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    public static function validationErrorsUrl(int $batch, int $validation, ?int $position = null): string
    {
        return self::getUrl('validation', ['record' => $batch, 'validation' => $validation, 'severity' => 'error']
            + ($position === null ? [] : ['position' => $position])).'#row-diagnostics';
    }

    public static function originalUrl(ImportBatch $record): string
    {
        return route('import-batches.original', ['organization' => $record->organization_id, 'batch' => $record->id]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListImports::route('/'),
            'create' => Pages\CreateImport::route('/create'),
            'source-create' => Pages\CreateImport::route('/create/source/{source}'),
            'corrected-upload' => Pages\CreateImport::route('/create/source/{source}/correct/{correction}'),
            'view' => Pages\ViewImport::route('/{record}'),
            'validation' => Pages\ViewValidation::route('/{record}/validation/{validation}'),
        ];
    }
}
