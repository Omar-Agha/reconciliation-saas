<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\ImportBatchResource\Pages\Concerns;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Models\User;
use App\Modules\Ingestion\Actions\ManageImportReprocessing;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

trait InteractsWithImportReprocessing
{
    /** @var array{name:string,uuid:string,workflow:int,base:?int}|null */
    #[Locked]
    public ?array $reprocessingIntent = null;

    #[Computed]
    public function canManageReprocessing(): bool
    {
        return app(CustomerAccess::class)->run(fn (User $actor, TenantContext $context): bool => $context->organizationId() === $this->batch()->organization_id && ManageImportReprocessing::allowsRole($context->membership()->role));
    }

    #[Computed]
    public function canStartReprocessing(): bool
    {
        return $this->canManageReprocessing && $this->batch()->dataSource !== null
            && app(ManageImportReprocessing::class)->canStart($this->batch(), $this->batch()->dataSource);
    }

    /** @return list<Action> */
    private function reprocessingActions(): array
    {
        return [
            $this->reprocessingAction('start'),
            $this->reprocessingAction('retry'),
            $this->reprocessingAction('cancel'),
            $this->reprocessingAction('resumeMapping'),
        ];
    }

    /** @param 'start'|'retry'|'cancel'|'resumeMapping' $operation */
    private function reprocessingAction(string $operation): Action
    {
        $label = __('reprocessing.actions.'.$operation);

        return Action::make($operation.'Reprocessing')->label($label)
            ->color($operation === 'cancel' ? 'danger' : 'gray')
            ->authorize(fn (): bool => $this->canManageReprocessing)
            ->visible(fn (): bool => $this->canManageReprocessing && $this->reprocessingAvailable($operation, $this->batch()))
            ->requiresConfirmation()->modalSubmitActionLabel($label)
            ->schema([Checkbox::make('confirmed')->label(__('reprocessing.confirm'))->required()->accepted()])
            ->mountUsing(function (Schema $schema) use ($operation): void {
                $batch = ImportBatchResource::getEloquentQuery()->with('dataSource')->findOrFail($this->batch()->id);
                abort_unless($this->reprocessingAvailable($operation, $batch), 409);
                $previous = $this->reprocessingIntent;
                $sameIntent = $previous !== null && $previous['name'] === $operation
                    && $previous['workflow'] === $batch->processing_revision && $previous['base'] === $batch->published_revision;
                $this->reprocessingIntent = [
                    'name' => $operation,
                    'uuid' => $batch->reprocess_request_id ?? ($sameIntent ? $previous['uuid'] : (string) Str::uuid()),
                    'workflow' => $batch->processing_revision,
                    'base' => $batch->published_revision,
                ];
                $schema->fill();
            })
            ->modalContent(fn (): View => view('filament.customer.ingestion.reprocessing-confirm', [
                'operation' => $operation,
                'batch' => $this->batch(),
                'intent' => $this->reprocessingIntent,
                'target' => ParserProfile::FINANCIAL_BLANK_VERSION,
                'raw' => ImportBatchResource::can('download', $this->batch()),
            ]))
            ->action(function (array $data, Action $action) use ($operation): void {
                $intent = $this->reprocessingIntent;
                abort_unless($intent !== null && $intent['name'] === $operation && ($data['confirmed'] ?? null) === true, 403);
                $batch = $this->batch();
                try {
                    $this->record = app(CustomerAccess::class)->run(function (User $actor) use ($operation, $batch, $intent): ImportBatch {
                        $service = app(ManageImportReprocessing::class);
                        $source = $batch->data_source_id;
                        $id = $batch->id;
                        $uuid = $intent['uuid'];
                        $revision = $intent['workflow'];

                        return match ($operation) {
                            'start' => $service->start($actor, $source, $id, $intent['base'] ?? 0, $revision, $uuid, ReprocessingReason::EmptyRowPolicy, true),
                            'retry' => $service->retry($actor, $source, $id, $uuid, $revision, true),
                            'cancel' => $service->cancel($actor, $source, $id, $uuid, $revision, true),
                            'resumeMapping' => $service->resumeMapping($actor, $source, $id, $uuid, $revision, true),
                        };
                    });
                } catch (ValidationException $exception) {
                    $this->reject($action, $exception);
                }

                Notification::make()->success()->title(__('reprocessing.feedback.'.$operation))->send();
                $this->redirectToBatch();
            });
    }

    private function reprocessingAvailable(string $operation, ImportBatch $batch): bool
    {
        if ($operation === 'start') {
            return $batch === $this->batch() ? $this->canStartReprocessing : (
                $batch->dataSource !== null && app(ManageImportReprocessing::class)->canStart($batch, $batch->dataSource)
            );
        }

        return $batch->reprocess_request_id !== null && ($operation === 'cancel'
            ? $batch->status === ImportBatchStatus::Parsing
            : $batch->status->canRetry() && $batch->dataSource?->isActive() === true);
    }
}
