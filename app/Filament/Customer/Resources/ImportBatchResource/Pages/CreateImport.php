<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\ImportBatchResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\IngestionDisplay;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\DataSources\Queries\DataSourceQuery;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Actions\UploadImportResult;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Tenancy\TenantContext;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class CreateImport extends CreateRecord
{
    protected static string $resource = ImportBatchResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public ?int $sourceId = null;

    #[Locked]
    public ?int $correctionId = null;

    protected bool $reused = false;

    public function mount(?string $source = null, ?string $correction = null): void
    {
        if ($source !== null) {
            abort_unless(ctype_digit($source) && (int) $source > 0, 404);
            $this->sourceId = (int) $source;
        }
        if ($correction !== null) {
            abort_unless($this->sourceId !== null && ctype_digit($correction) && (int) $correction > 0, 404);
            $this->correctionId = (int) $correction;
        }
        parent::mount();
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        if ($this->sourceId !== null) {
            $this->fixedSource();
        }
        if ($this->correctionId !== null) {
            $batch = ImportBatchResource::getEloquentQuery()->where('data_source_id', $this->sourceId)
                ->with('currentValidation')->findOrFail($this->correctionId);
            abort_unless($batch->acceptsCorrectedUpload(), 403);
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->correctionId === null ? parent::getTitle() : __('ingestion.corrected_upload');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            ...($this->correctionId === null ? [] : [
                Placeholder::make('correction_guidance')->hiddenLabel()->content(__('ingestion.corrected_upload_help')),
            ]),
            $this->sourceId === null
                ? IngestionDisplay::sourceSelect()->required()
                : Placeholder::make('selected_source')->label(__('Selected data source'))->content(fn (): string => $this->fixedSource()->name),
            FileUpload::make('file')->label(__('CSV or XLSX file'))->storeFiles(false)->disk('ingestion-temporary')->visibility('private')
                ->previewable(false)->openable(false)->downloadable(false)->required()
                ->maxSize((int) ceil((int) config('ingestion.max_upload_bytes') / 1024))
                ->helperText(__('Choose a UTF-8 CSV or XLSX file up to :limit. You can set the delimiter or worksheet after upload.', [
                    'limit' => Number::fileSize((int) config('ingestion.max_upload_bytes')),
                ])),
        ])->columns(1);
    }

    protected function handleRecordCreation(array $data): ImportBatch
    {
        $file = $data['file'] ?? null;
        if (! $file instanceof TemporaryUploadedFile || ! $file->exists()) {
            throw ValidationException::withMessages(['data.file' => __('Select a file and wait for the upload to finish.')]);
        }

        try {
            $result = app(CustomerAccess::class)->run(fn (User $actor, TenantContext $context): UploadImportResult => app(UploadImportBatch::class)
                ->execute($actor, $context->organizationId(), $this->sourceId ?? (int) ($data['data_source_id'] ?? 0), $file));
        } catch (ValidationException $exception) {
            $messages = $exception->errors();
            if (isset($messages['data_source'])) {
                $messages[$this->sourceId === null ? 'data_source_id' : 'file'] = $messages['data_source'];
            }
            throw ValidationException::withMessages(Arr::prependKeysWith($messages, 'data.'));
        } catch (EvidenceException $exception) {
            IngestionDisplay::formError(ValidationException::withMessages(['file' => IngestionDisplay::failure($exception->failure)]), 'data.file');
        }

        $this->reused = ! $result->created;
        $file->delete();

        return $result->batch;
    }

    protected function getCreatedNotification(): Notification
    {
        return Notification::make()->success()->title($this->reused ? __('Existing import opened') : __('Original file uploaded'))
            ->body($this->reused ? __('This source already has an import for these exact bytes. Its evidence and progress were preserved.') : __('Continue by configuring the parser.'));
    }

    protected function getRedirectUrl(): string
    {
        return ImportBatchResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    private function fixedSource(): DataSource
    {
        return app(CustomerAccess::class)->run(fn (User $actor): DataSource => app(DataSourceQuery::class)->forActor($actor)
            ->whereNull('archived_at')->findOrFail($this->sourceId));
    }
}
