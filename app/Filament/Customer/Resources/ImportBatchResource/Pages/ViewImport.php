<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\ImportBatchResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\IngestionDisplay;
use App\Filament\Customer\Ingestion\MappingInputs;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Filament\Customer\Resources\ImportBatchResource\Pages\Concerns\InteractsWithImportReprocessing;
use App\Filament\Customer\Transactions\NormalizationActions;
use App\Models\User;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\InspectImportStructure;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Parsing\ParseException;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Queries\ImportPreviewQuery;
use App\Modules\Ingestion\Queries\ImportPublicationQuery;
use App\Modules\Ingestion\Queries\ImportReprocessingQuery;
use App\Modules\Ingestion\Queries\ImportValidationQuery;
use App\Modules\Ingestion\Queries\MappingTemplateQuery;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Queries\ImportReadiness;
use App\Modules\Transactions\Queries\NormalizationStatusQuery;
use App\Modules\Transactions\Queries\SourceIdentityDetails;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * @phpstan-import-type MappedSample from ImportPreviewQuery
 *
 * @property-read bool $canManageReprocessing
 * @property-read bool $canStartReprocessing
 */
final class ViewImport extends ViewRecord
{
    use InteractsWithImportReprocessing;

    protected static string $resource = ImportBatchResource::class;

    protected string $view = 'filament.customer.ingestion.import';

    /** @var array<string,mixed> */
    #[Locked]
    public array $setup = [];

    #[Locked]
    public ?string $mappingRequest = null;

    /** @var MappedSample|array{} */
    protected array $mappedPreview = [];

    /** @var array<int, array{source:SourceIdentityDetails, bindings:array<string,int>, normalization:list<string>, automatic:list<string>, limitations:bool}> */
    private array $readinessByRevision = [];

    #[Url(as: 'source')]
    public bool $showSource = false;

    #[Locked]
    #[Url(as: 'publication')]
    public ?int $previewPublication = null;

    protected function getHeaderActions(): array
    {
        $batch = $this->batch();

        return [
            $this->parseAction(),
            $this->mappingAction(),
            $this->savedMappingAction(),
            $this->confirmationAction(),
            ...$this->reprocessingActions(),
            Action::make('uploadCorrectedFile')->label(__('ingestion.corrected_upload'))->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')->authorize(fn (): bool => ImportBatchResource::canCreate())
                ->visible(fn (): bool => $batch->acceptsCorrectedUpload() && $batch->dataSource?->isActive() === true)
                ->url(ImportBatchResource::getUrl('corrected-upload', ['source' => $batch->data_source_id, 'correction' => $batch->id])),
            ...($batch->status === ImportBatchStatus::Prepared ? [
                NormalizationActions::start($batch->id),
                NormalizationActions::retry(fn (): ?int => app(CustomerAccess::class)->run(
                    fn (User $actor): ?int => app(NormalizationStatusQuery::class)->idForImport($actor, $batch->data_source_id, $batch->id),
                )),
            ] : []),
            Action::make('retry')->label(__('Retry'))->authorize(fn (): bool => ImportBatchResource::can('retry', $batch))
                ->visible(fn (): bool => $batch->reprocess_request_id === null && $batch->status->canRetry() && $batch->dataSource?->isActive() === true)->requiresConfirmation()
                ->action(fn (Action $action) => $this->lifecycle($action, true)),
            Action::make('reset')->label(fn (): string => $batch->published_revision === null ? __('Change parser setup') : __('Return to mapping'))
                ->authorize(fn (): bool => ImportBatchResource::can('retry', $batch))
                ->visible(fn (): bool => $batch->reprocess_request_id === null && $batch->status->canRetry() && $batch->parser_version !== null && $batch->dataSource?->isActive() === true)
                ->requiresConfirmation()->action(fn (Action $action) => $this->lifecycle($action, true, true)),
            Action::make('cancel')->label(__('Cancel import'))->color('danger')->authorize(fn (): bool => ImportBatchResource::can('cancel', $batch))
                ->visible(fn (): bool => $batch->reprocess_request_id === null && $batch->status->canCancel())->requiresConfirmation()
                ->modalDescription(__('The original file and completed evidence remain in the import history.'))
                ->action(fn (Action $action) => $this->lifecycle($action, false)),
            Action::make('original')->label(__('Download original'))->color('gray')->icon(Heroicon::OutlinedArrowDownTray)
                ->authorize(fn (): bool => ImportBatchResource::can('download', $batch))->url(ImportBatchResource::originalUrl($batch)),
        ];
    }

    protected function getViewData(): array
    {
        $batch = ImportBatchResource::getEloquentQuery()->with(['dataSource', 'uploadedBy', 'confirmedBy', 'currentValidation.mappingVersion.template'])
            ->findOrFail($this->batch()->id);
        $raw = ImportBatchResource::can('download', $batch);
        $publication = $batch->currentPublication();
        $parserMetadata = $publication?->metadata() ?? [];
        $parserConfig = $publication->parser_config ?? $batch->parser_config;
        [$publications, $previous, $preview, $rows] = app(CustomerAccess::class)->run(function (User $actor) use ($batch, $publication, $raw): array {
            $query = app(ImportPublicationQuery::class);
            $publications = $publication === null ? null : $query->history($actor, $batch);
            $previous = $publication?->parser_version === ParserProfile::FINANCIAL_BLANK_VERSION ? $query->previous($actor, $batch) : null;
            $preview = $this->previewPublication === null ? $publication : $query->evidence($actor, $batch, $this->previewPublication);
            $rows = $preview !== null && $raw && ($this->showSource || $this->previewPublication !== null)
                ? $query->rows($actor, $batch, $preview) : null;

            return [$publications, $previous, $preview, $rows];
        });
        $reprocessing = app(ImportReprocessingQuery::class)->forScopedBatch($batch);
        $this->reprocessingPollState = $this->activeReprocessingState($batch, $reprocessing);
        $layoutChanged = $previous !== null && ColumnMapping::structureSignature($batch, $previous) !== ColumnMapping::structureSignature($batch, $publication);
        $previewMetadata = $preview?->metadata() ?? [];
        $history = $batch->published_revision === null ? null : app(CustomerAccess::class)->run(
            fn (User $actor) => app(ImportValidationQuery::class)->history($actor, $batch->id),
        );

        $blocking = $batch->currentBlockingValidation() === null ? null : app(CustomerAccess::class)->run(
            fn (User $actor): ?array => app(ImportValidationQuery::class)->blocking($actor, $batch->id, $this->previewPublication === null ? ($rows?->getCollection()->pluck('id')->all() ?? []) : []),
        );

        $readiness = match ($batch->status) {
            ImportBatchStatus::Ready => $batch->currentValidation === null ? null : $this->readiness($batch, $batch->currentValidation, $publication),
            ImportBatchStatus::AwaitingMapping => $batch->currentBlockingValidation() === null ? null : $this->readiness($batch, $batch->currentBlockingValidation(), $publication),
            default => null,
        };

        $path = ImportBatchResource::getUrl('view', ['record' => $batch]);
        $rows?->withPath($path)->appends($this->previewPublication === null ? ['source' => 1] : ['publication' => $this->previewPublication])
            ->fragment('source-preview');
        $publications?->withPath($path)->fragment('publication-history');
        $history?->withPath($path)->fragment('validation-history');

        $admission = $batch->status === ImportBatchStatus::Prepared ? NormalizationActions::admission($batch->id) : null;
        $run = $admission?->executionId === null ? null : NormalizationActions::run($admission->executionId);

        return compact(
            'batch',
            'raw',
            'rows',
            'history',
            'admission',
            'run',
            'blocking',
            'parserMetadata',
            'parserConfig',
            'publication',
            'publications',
            'previous',
            'preview',
            'previewMetadata',
            'layoutChanged',
            'reprocessing',
            'readiness'
        );
    }

    private function parseAction(): Action
    {
        $batch = $this->batch();
        $csv = $batch->file_format === ImportFileFormat::Csv;

        return Action::make('parser')->label(__('Configure parser'))->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->visible(fn (): bool => $batch->status === ImportBatchStatus::Uploaded && $batch->dataSource?->isActive() === true)
            ->authorize(fn (): bool => ImportBatchResource::can('parse', $batch))
            ->modalDescription($csv ? __('Choose the delimiter used by this UTF-8 CSV.') : __('Choose which worksheet to import.'))
            ->modalSubmitActionLabel(__('Queue parsing'))
            ->mountUsing(function (Action $action, Schema $schema) use ($batch): void {
                try {
                    $this->setup = app(CustomerAccess::class)->run(
                        fn (User $actor): array => app(InspectImportStructure::class)->execute($actor, $batch->id),
                    );
                } catch (ParseException|EvidenceException $exception) {
                    Notification::make()->danger()->title(__('Could not inspect the file'))
                        ->body(__(':message', ['message' => IngestionDisplay::failure($exception->failure)]))->send();
                    $action->cancel();
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }
                $sheets = $this->setup['worksheets'] ?? [];
                $schema->fill(['header' => 1, 'worksheet' => count($sheets) === 1 ? $sheets[0] : null]);
            })
            ->schema([
                $csv ? Select::make('delimiter')->label(__('Delimiter'))->required()->options([
                    ',' => __('Comma (,)'),
                    ';' => __('Semicolon (;)'),
                    'tab' => __('Tab'),
                ])->helperText(fn (): string => $this->dialectHints())
                    : Select::make('worksheet')->label(__('Worksheet'))->required()->options(fn (): array => array_combine(
                        $this->setup['worksheets'] ?? [],
                        $this->setup['worksheets'] ?? [],
                    )),
                TextInput::make('header')->label(__('Header row number'))->numeric()->integer()->minValue(1)->required()
                    ->helperText($csv
                        ? __('Enter the record containing column names. Transaction extraction starts after it. A quoted value spanning several lines still belongs to one CSV record.')
                        : __('Enter the worksheet row containing column names. Transaction extraction starts below it. Use the worksheet row number, including any gaps.')),
            ])
            ->action(function (array $data, Action $action) use ($batch, $csv): void {
                $profile = ['header' => (int) $data['header']] + ($csv ? ['delimiter' => $data['delimiter'] === 'tab' ? "\t" : $data['delimiter']] : ['worksheet' => (string) $data['worksheet']]);
                try {
                    $this->record = app(CustomerAccess::class)->run(
                        fn (User $actor): ImportBatch => app(StartImportParsing::class)->execute($actor, $batch->id, $profile),
                    );
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }
                $this->setup = [];
                Notification::make()->success()->title(__('Parsing queued'))->send();
                $this->redirectToBatch();
            });
    }

    private function dialectHints(): string
    {
        $hints = [];
        foreach ($this->setup['csv_candidates'] ?? [] as $candidate) {
            if ($candidate['consistent_width']) {
                $hints[] = match ($candidate['delimiter']) {
                    ',' => __('Comma'),
                    ';' => __('Semicolon'),
                    default => __('Tab'),
                };
            }
        }

        return $hints === [] ? __('Choose the delimiter used by your source export.')
            : __('Consistent sample widths with :choices. Confirm the export delimiter.', ['choices' => implode(', ', $hints)]);
    }

    private function mappingAction(): Action
    {
        $batch = $this->batch();
        $raw = ImportBatchResource::can('download', $batch);
        $manage = $batch->dataSource?->isActive() === true && app(CustomerAccess::class)->allows(OrganizationPermission::ManageDataSources);

        return Action::make('mapping')->label($batch->status === ImportBatchStatus::Ready ? __('Revise mapping') : __('Configure mapping'))
            ->authorize(fn (): bool => ImportBatchResource::can('validateImport', $batch))
            ->visible(fn (): bool => $this->canMap())->modalSubmitActionLabel(__('Queue validation'))
            ->modalWidth('6xl')
            ->mountUsing(function (Schema $schema) use ($batch): void {
                $this->mappingRequest = (string) Str::uuid();
                $current = $batch->validations()->find($batch->current_validation_id);
                $configuration = $current === null ? null : ($current->inline_mapping ?? $current->mappingVersion?->configuration);
                $schema->fill(MappingInputs::formState($configuration));
            })
            ->schema(fn (): array => [
                ...MappingInputs::schema($batch, $raw),
                ...($manage ? [TextInput::make('template_name')->label(__('Save as a reusable template'))->maxLength(120)
                    ->helperText(__('Optional. A named template keeps this configuration for compatible files from this source.'))] : []),
            ])
            ->extraModalFooterActions(fn (Action $action): array => $raw ? [
                $action->makeModalSubmitAction('preview', arguments: ['preview' => true])->label(__('Preview mapping'))->color('gray'),
            ] : [])
            ->modalContentFooter(fn (): View => view('filament.customer.ingestion.mapped-preview', ['preview' => $this->mappedPreview]))
            ->action(function (array $data, array $arguments, Action $action) use ($batch): void {
                try {
                    $configuration = MappingInputs::configuration($data);
                    if ($arguments['preview'] ?? false) {
                        $this->mappedPreview = app(CustomerAccess::class)->run(
                            fn (User $actor): array => app(ImportPreviewQuery::class)->mapped($actor, $batch->id, $configuration),
                        );
                        $action->halt();
                    }
                    $this->submitMapping($batch, $configuration, $data['template_name'] ?? null);
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }
                Notification::make()->success()->title(__('Validation queued'))->send();
                $this->redirectToBatch();
            });
    }

    /** @param array<string,mixed> $configuration */
    private function submitMapping(ImportBatch $batch, array $configuration, ?string $name): void
    {
        app(CustomerAccess::class)->run(function (User $actor) use ($batch, $configuration, $name): void {
            if (blank($name)) {
                app(StartImportValidation::class)->execute($actor, $batch->id, $this->mappingRequest ?? '', inlineMapping: $configuration);

                return;
            }

            DB::transaction(function () use ($batch, $actor, $configuration, $name): void {
                $templates = app(ManageMappingTemplates::class);
                $template = $templates->create($actor, $batch->data_source_id, $name);
                $version = $templates->publishVersion($actor, $batch->data_source_id, $template->id, $batch->id, $configuration);
                app(StartImportValidation::class)->execute($actor, $batch->id, $this->mappingRequest ?? '', mappingVersionId: $version->id);
            });
        });
    }

    private function savedMappingAction(): Action
    {
        $batch = $this->batch();
        $options = fn (string $search = ''): array => app(CustomerAccess::class)->run(
            fn (User $actor): array => app(MappingTemplateQuery::class)->compatible($actor, $batch->id)
                ->when($search !== '', fn ($query) => $query->whereHas('template', fn ($query) => $query->where('name', 'ilike', '%'.$search.'%')))
                ->latest('id')->limit(50)->get()->mapWithKeys(fn (MappingVersion $version): array => [
                    $version->id => __(':template · version :number', ['template' => $version->template->name, 'number' => $version->version_number]),
                ])->all(),
        );

        return Action::make('savedMapping')->label(__('Use saved mapping'))->color('gray')
            ->authorize(fn (): bool => ImportBatchResource::can('validateImport', $batch))->visible(fn (): bool => $this->canMap())
            ->modalDescription(__('Only active, compatible versions from this source are listed. For a changed column layout, configure a new mapping.'))
            ->modalSubmitActionLabel(__('Queue validation'))->mountUsing(function (Schema $schema): void {
                $this->mappingRequest = (string) Str::uuid();
                $schema->fill();
            })
            ->schema([
                Select::make('version')->label(__('Mapping version'))->required()->native(false)->searchable()
                    ->options($options)->getSearchResultsUsing($options)
                    ->getOptionLabelUsing(fn ($value): ?string => app(CustomerAccess::class)->run(function (User $actor) use ($batch, $value): ?string {
                        $version = app(MappingTemplateQuery::class)->compatible($actor, $batch->id)->find($value);

                        return $version === null ? null : __(':template · version :number', ['template' => $version->template->name, 'number' => $version->version_number]);
                    })),
            ])
            ->action(function (array $data, Action $action) use ($batch): void {
                try {
                    app(CustomerAccess::class)->run(fn (User $actor) => app(StartImportValidation::class)
                        ->execute($actor, $batch->id, $this->mappingRequest ?? '', mappingVersionId: (int) $data['version']));
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }
                Notification::make()->success()->title(__('Validation queued'))->send();
                $this->redirectToBatch();
            });
    }

    private function confirmationAction(): Action
    {
        $batch = $this->batch();

        return Action::make('confirmImport')->label(__('Review and confirm'))->icon(Heroicon::OutlinedCheckCircle)
            ->arguments(['validation' => $batch->current_validation_id])
            ->authorize(fn (): bool => ImportBatchResource::can('confirmImport', $batch))
            ->visible(fn (): bool => $batch->status === ImportBatchStatus::Ready && $batch->dataSource?->isActive() === true)
            ->requiresConfirmation()->modalWidth('6xl')->stickyModalFooter()
            ->modalHeading(__('ingestion.preparation_title'))->modalDescription(__('ingestion.preparation_description'))
            ->modalCancelActionLabel(__('Return to import'))->modalFooterActionsAlignment('start')
            ->modalFooterActions(fn (Action $action): array => [
                Action::make('preparationWarning')->view('filament.customer.ingestion.preparation-warning'),
                $action->getModalCancelAction(),
                $action->getModalSubmitAction()?->extraAttributes(['aria-describedby' => 'preparation-freeze']),
            ])
            ->modalSubmitActionLabel(function (array $arguments) use ($batch): string {
                $validation = $this->reviewValidation($batch, $arguments);

                return $this->readiness($batch, $validation, $batch->currentPublication())['limitations']
                    ? __('ingestion.prepare_anyway') : __('Confirm preparation');
            })
            ->modalContent(function (array $arguments) use ($batch): View {
                $validation = $this->reviewValidation($batch, $arguments);
                $readiness = $this->readiness($batch, $validation, $batch->currentPublication());
                $preview = ImportBatchResource::can('download', $batch) && $validation->id === $batch->current_validation_id
                    ? app(CustomerAccess::class)->run(fn (User $actor): array => app(ImportPreviewQuery::class)->validated($actor, $batch->id, $validation->id))
                    : [];
                $revise = $this->canMap() && ImportBatchResource::can('validateImport', $batch);

                return view('filament.customer.ingestion.confirm', compact('batch', 'validation', 'readiness', 'preview', 'revise'));
            })
            ->action(function (array $arguments, Action $action) use ($batch): void {
                try {
                    $this->record = app(CustomerAccess::class)->run(fn (User $actor): ImportBatch => app(ConfirmImport::class)
                        ->execute($actor, $batch->id, (int) ($arguments['validation'] ?? 0)));
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }

                Notification::make()->success()->title(__('Import prepared'))->send();
                $this->redirectToBatch();
            });
    }

    /** @param array<string,mixed> $arguments */
    private function reviewValidation(ImportBatch $batch, array $arguments): ImportValidation
    {
        $id = (int) ($arguments['validation'] ?? 0);
        $batch->loadMissing('currentValidation.mappingVersion.template');
        if ($batch->currentValidation?->id === $id) {
            return $batch->currentValidation;
        }

        return $batch->validations()->with('mappingVersion.template')->findOrFail($id);
    }

    /** @return array{source:SourceIdentityDetails, bindings:array<string,int>, normalization:list<string>, automatic:list<string>, limitations:bool} */
    private function readiness(ImportBatch $batch, ImportValidation $validation, ?ImportParsePublication $publication): array
    {
        return $this->readinessByRevision[$validation->id] ??= app(CustomerAccess::class)->run(
            fn (User $actor): array => app(ImportReadiness::class)->assess($actor, $batch, $validation, $publication),
        );
    }

    private function lifecycle(Action $action, bool $retry, bool $reset = false): void
    {
        try {
            $this->record = app(CustomerAccess::class)->run(function (User $actor) use ($retry, $reset): ImportBatch {
                $service = app(ManageImportBatchLifecycle::class);

                return $retry ? $service->retry($actor, $this->batch()->id, $reset) : $service->cancel($actor, $this->batch()->id);
            });
        } catch (ValidationException $exception) {
            $this->reject($action, $exception);
        } catch (EvidenceException $exception) {
            Notification::make()->danger()->title(__('Could not resume the import'))->body(IngestionDisplay::failure($exception->failure))->send();
            $action->halt();
        }
        Notification::make()->success()->title($retry ? __('Import resumed') : __('Import cancelled'))->send();
        $this->redirectToBatch();
    }

    private function canMap(): bool
    {
        return in_array($this->batch()->status, [ImportBatchStatus::AwaitingMapping, ImportBatchStatus::Ready], true);
    }

    private function redirectToBatch(): void
    {
        $this->redirect(ImportBatchResource::getUrl('view', ['record' => $this->batch()]));
    }

    private function batch(): ImportBatch
    {
        $record = $this->getRecord();
        abort_unless($record instanceof ImportBatch, 404);

        return $record;
    }

    private function reject(Action $action, ValidationException $exception): never
    {
        Notification::make()->danger()->title(__('Check the import settings'))->body($exception->validator->errors()->first())->send();
        $action->halt();
        throw new \LogicException('Unreachable action state.');
    }
}
