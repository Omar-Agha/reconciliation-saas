<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\MappingTemplateResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\MappingInputs;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Filament\Customer\Resources\MappingTemplateResource;
use App\Models\User;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Queries\MappingTemplateQuery;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class ViewMappingTemplate extends ViewRecord
{
    protected static string $resource = MappingTemplateResource::class;

    protected string $view = 'filament.customer.ingestion.template';

    protected function getHeaderActions(): array
    {
        $template = $this->template();

        return [
            Action::make('publishVersion')->label(__('Publish version'))->modalWidth('4xl')
                ->authorize(fn (): bool => MappingTemplateResource::can('manage', $template))
                ->visible(fn (): bool => $template->archived_at === null && $template->dataSource?->isActive() === true)
                ->modalDescription(__('Choose a published import to fix the exact positional layout for this version.'))
                ->schema([
                    Select::make('batch')->label(__('Published import'))->native(false)->searchable()->live()->required()
                        ->options(fn (): array => $this->batchOptions())
                        ->getSearchResultsUsing(fn (string $search): array => $this->batchOptions($search))
                        ->getOptionLabelUsing(fn ($value): ?string => $this->sourceBatches()->find($value)?->original_filename)
                        ->afterStateUpdated(function (Select $component, Set $set): void {
                            // Discard positional bindings for the previous file before hydrating this layout.
                            $set('bindings', []);
                            $set('settings', []);
                            $set('currency_mode', null);
                            $set('verify_direction', false);

                            $mapping = $component->getContainer()->getComponent('mappingFields');
                            if ($mapping instanceof Group) {
                                $mapping->getChildSchema()?->fill();
                            }
                        }),
                    Group::make()->key('mappingFields')->schema(function (Get $get): array {
                        $batch = filled($get('batch')) ? $this->sourceBatches()->find($get('batch')) : null;

                        return $batch === null ? [] : [
                            Group::make(MappingInputs::schema($batch, ImportBatchResource::can('download', $batch)))
                                ->key('batch-'.$batch->id),
                        ];
                    }),
                ])
                ->action(function (array $data, Action $action) use ($template): void {
                    try {
                        app(CustomerAccess::class)->run(fn (User $actor): MappingVersion => app(ManageMappingTemplates::class)->publishVersion(
                            $actor, $template->data_source_id, $template->id, (int) $data['batch'], MappingInputs::configuration($data),
                        ));
                    } catch (ValidationException $exception) {
                        Notification::make()->danger()->title(__('Check the mapping'))->body($exception->validator->errors()->first())->send();
                        $action->halt();
                    }
                    Notification::make()->success()->title(__('Mapping version published'))->send();
                }),
            Action::make('archive')->label(__('Archive template'))->color('danger')->requiresConfirmation()
                ->authorize(fn (): bool => MappingTemplateResource::can('manage', $template))
                ->visible(fn (): bool => $template->archived_at === null)
                ->modalDescription(__('Archived versions remain in validation history. New validations cannot select them.'))
                ->action(function () use ($template): void {
                    $this->record = app(CustomerAccess::class)->run(fn (User $actor): MappingTemplate => app(ManageMappingTemplates::class)
                        ->archive($actor, $template->data_source_id, $template->id));
                    Notification::make()->success()->title(__('Template archived'))->send();
                    $this->redirect(MappingTemplateResource::getUrl('view', ['record' => $template]));
                }),
        ];
    }

    protected function getViewData(): array
    {
        $template = MappingTemplateResource::getEloquentQuery()->with(['dataSource', 'createdBy'])->findOrFail($this->template()->id);
        $versions = app(CustomerAccess::class)->run(fn (User $actor) => app(MappingTemplateQuery::class)->versions($actor, $template->id)
            ->with('createdBy:id,name')->orderByDesc('version_number')->simplePaginate(10, pageName: 'versions'));
        $versions->withPath(MappingTemplateResource::getUrl('view', ['record' => $template]));

        return compact('template', 'versions');
    }

    /** @return Builder<ImportBatch> */
    private function sourceBatches(): Builder
    {
        return ImportBatchResource::getEloquentQuery()->where('data_source_id', $this->template()->data_source_id)->whereNotNull('published_revision');
    }

    /** @return array<int,string> */
    private function batchOptions(string $search = ''): array
    {
        return $this->sourceBatches()->when($search !== '', fn (Builder $query) => $query->where('original_filename', 'ilike', '%'.$search.'%'))
            ->latest('id')->limit(30)->pluck('original_filename', 'id')->all();
    }

    private function template(): MappingTemplate
    {
        $record = $this->getRecord();
        abort_unless($record instanceof MappingTemplate, 404);

        return $record;
    }
}
