@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Resources\DataSourceResource;
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Modules\Ingestion\Enums\ImportBatchStatus as Status;
    $processing = Display::processing($batch);
    $guidance = match ($batch->status) {
        Status::Uploaded => __('Choose the parser settings to publish the source rows.'),
        Status::Parsing, Status::Validating => __('You can leave this page and return later. It refreshes automatically while processing is pending.'),
        Status::AwaitingMapping => $blocking ? __('ingestion.correction_intro') : __('Choose which source positions supply each financial field.'),
        Status::Ready => __('Review the current successful validation before confirming preparation.'),
        Status::Prepared => __('The source evidence and confirmed validation are preserved for later transaction creation and reconciliation.'),
        Status::Failed => Display::failure($batch->failure_code),
        Status::Cancelled => __('This import is paused. Resume it to continue with the retained source evidence.'),
    };
@endphp
<x-filament-panels::page>
    <div @if($reprocessingPollState) wire:poll.5s.visible="pollReprocessing" @elseif($processing) wire:poll.5s.visible @endif style="display:grid;gap:1.5rem">
        <x-filament::section :heading="__('Import progress')">
            <div role="status" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
                <x-filament::badge :color="Display::color($batch->status)">{{ Display::status($batch->status) }}</x-filament::badge>
                @if ($processing && ! $reprocessing)
                    @include('filament.customer.components.processing-indicator', ['mode' => $processing['mode']])
                    <strong>{{ $processing['label'] }}</strong>
                    @if ($processing['time']) <span>{{ $processing['timeLabel'] }} · {{ $processing['time'] }}</span> @endif
                @elseif ($batch->currentValidation?->completed_at)
                    <span>{{ __('Validation completed') }} · {{ $batch->currentValidation->completed_at->format('Y-m-d H:i T') }}</span>
                @elseif ($batch->published_revision !== null && ! $reprocessing && ! $previous)
                    <span>{{ __('Parsing completed') }}</span>
                @endif
            </div>
            @if (! $reprocessing)
                <p style="margin-top:0.5rem">{{ $guidance }}</p>
            @endif
            @if ($reprocessing || $previous || $this->canStartReprocessing)
                @include('filament.customer.ingestion.reprocessing-status')
            @endif
            @if ($blocking)
                @include('filament.customer.ingestion.blocking-diagnostics')
            @endif
            @if ($processing)
                @if ($processing['delayed'])
                    <p style="margin-top:0.5rem"><strong>{{ __('Taking longer than expected') }}</strong> {{ __('The import is still pending. Refresh to check for an update, or contact support if it stays here.') }}</p>
                @endif
                <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-top:0.75rem">
                    <x-filament::button color="gray" size="sm" wire:click="$refresh">{{ __('Refresh status') }}</x-filament::button>
                    @if (! $reprocessing && ImportBatchResource::can('cancel', $batch))<span>{{ __('Use Cancel import to stop this work and retain the file.') }}</span>@endif
                </div>
            @elseif (! $reprocessing && $batch->status === Status::Failed && $batch->dataSource?->isActive() && ImportBatchResource::can('retry', $batch))
                <p style="margin-top:0.5rem">{{ __('Use Retry to resume with the saved configuration when the issue is resolved.') }}</p>
            @endif
            @if (! $reprocessing && ! $batch->dataSource?->isActive() && in_array($batch->status, [Status::Ready, Status::Uploaded, Status::Failed, Status::Cancelled], true))
                <p style="margin-top:0.75rem">{{ __('Restore the data source before starting, resuming, or confirming this import.') }}</p>
            @endif
        </x-filament::section>

        @if ($readiness)
            <x-filament::section :heading="__('ingestion.readiness_title')">
                @include('filament.customer.ingestion.readiness', ['validation' => $batch->currentBlockingValidation() ?? $batch->currentValidation])
                @if (ImportBatchResource::can('validateImport', $batch))
                    <div style="margin-top:0.75rem"><x-filament::button color="gray" wire:click="mountAction('mapping')">{{ __('Revise mapping') }}</x-filament::button></div>
                @endif
            </x-filament::section>
        @endif

        @if ($admission)
            @include('filament.customer.transactions.normalization-status', ['fromImport' => true])
        @endif

        <x-filament::section :heading="__('File and source')">
            <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:1rem">
                <div><dt>{{ __('Data source') }}</dt><dd><x-filament::link :href="DataSourceResource::getUrl('view', ['record' => $batch->data_source_id])">{{ $batch->dataSource?->name }}</x-filament::link></dd></div>
                <div><dt>{{ __('Format') }}</dt><dd>{{ strtoupper($batch->file_format->value) }}</dd></div>
                <div><dt>{{ __('File size') }}</dt><dd>{{ \Illuminate\Support\Number::fileSize($batch->file_size, 1) }}</dd></div>
                <div><dt>{{ __('Uploaded by') }}</dt><dd>{{ $batch->uploadedBy?->name }} · {{ $batch->uploaded_at->format('Y-m-d H:i T') }}</dd></div>
                @if($batch->published_revision !== null)
                    <div><dt>{{ __(isset($parserMetadata['data_records_scanned']) ? 'ingestion.financial_rows' : 'Published rows') }}</dt><dd>{{ number_format($parserMetadata['record_count'] ?? 0) }}</dd></div>
                    @if (isset($parserMetadata['data_records_scanned']))
                        <div><dt>{{ __('ingestion.scanned_rows') }}</dt><dd>{{ number_format($parserMetadata['data_records_scanned']) }}</dd></div>
                        <div><dt>{{ __('ingestion.skipped_rows') }}</dt><dd>{{ number_format($parserMetadata['blank_records']) }}</dd></div>
                    @endif
                    <div><dt>{{ __('Source columns') }}</dt><dd>{{ $parserMetadata['column_count'] ?? 0 }}</dd></div>
                @endif
            </dl>
            @if (! empty($parserMetadata['blank_position_sample']))
                <p style="margin-top:0.5rem">{{ __('ingestion.skipped_sample', ['positions' => implode(', ', $parserMetadata['blank_position_sample'])]) }}</p>
            @endif
        </x-filament::section>

        @if ($parserConfig)
            <x-filament::section :heading="__('Parsing configuration')" compact>
                <p>{{ __('Header row number :position', ['position' => $parserConfig['header']]) }}
                    @if (isset($parserConfig['delimiter']))
                        · {{ match ($parserConfig['delimiter']) { ',' => __('Comma delimiter'), ';' => __('Semicolon delimiter'), default => __('Tab delimiter') } }} · UTF-8
                    @elseif($raw && isset($parserMetadata['worksheet']['name']))
                        · {{ __('Worksheet :name', ['name' => $parserMetadata['worksheet']['name']]) }}
                    @endif
                </p>
                @if (($parserMetadata['warnings']['width_mismatch'] ?? 0) > 0)
                    <p>{{ trans_choice(':count row has a different width from the header.|:count rows have a different width from the header.', $parserMetadata['warnings']['width_mismatch']) }}</p>
                @endif
                @if (($parserMetadata['warnings']['empty_data'] ?? 0) > 0)
                    <p>{{ __('No data rows were published.') }}</p>
                @endif
            </x-filament::section>
        @endif

        @if ($batch->published_revision !== null)
            <x-filament::section id="source-preview" :heading="__('Source preview')">
                @if (! $raw)
                    <p>{{ __('Your role can review import metadata and validation diagnostics. Raw cell values and header labels require original evidence access.') }}</p>
                @elseif ($rows === null)
                    <x-filament::button tag="a" color="gray" :href="ImportBatchResource::getUrl('view', ['record' => $batch, 'source' => 1]).'#source-preview'">
                        {{ __('Show source rows') }}
                    </x-filament::button>
                @else
                    @if ($preview !== null)
                        <p>{{ __('reprocessing.previewing', ['revision' => $preview->parsing_revision]) }}
                            @if ($this->previewPublication !== null && $preview->parsing_revision !== $batch->published_revision)
                                <x-filament::link :href="ImportBatchResource::getUrl('view', ['record' => $batch, 'source' => 1]).'#source-preview'">{{ __('reprocessing.return_current') }}</x-filament::link>
                            @endif
                        </p>
                    @endif
                    @include('filament.customer.ingestion.source-rows', ['parserMetadata' => $previewMetadata, 'blocking' => $this->previewPublication === null ? $blocking : null])
                @endif
            </x-filament::section>
        @endif

        @if ($publications !== null && $publications->isNotEmpty())
            @include('filament.customer.ingestion.publication-history')
        @endif

        <x-filament::section id="validation-history" :heading="__('Validation history')">
            @if ($history === null || $history->isEmpty())
                <p>{{ __('A validation revision appears here when a mapping is submitted.') }}</p>
            @else
                <ul role="list" style="display:grid;gap:0.75rem">
                    @foreach ($history as $revision)
                        <li style="display:flex;gap:0.65rem;align-items:center;flex-wrap:wrap">
                            <x-filament::link :href="ImportBatchResource::getUrl('validation', ['record' => $batch, 'validation' => $revision])">{{ __('Revision :revision', ['revision' => $revision->revision]) }}</x-filament::link>
                            <x-filament::badge color="gray">{{ Display::outcome($revision->status) }}</x-filament::badge>
                            <span>{{ Display::mappingName($revision) }}</span>
                            @if ($revision->id === $batch->current_validation_id)<x-filament::badge>{{ __('Current') }}</x-filament::badge>@endif
                            @if ($revision->summary)
                                <span>{{ trans_choice(':count blocking error|:count blocking errors', $revision->summary['blocking_errors']) }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @include('filament.customer.ingestion.pager', ['paginator' => $history, 'label' => __('Validation history pages')])
            @endif
        </x-filament::section>

        @if ($batch->confirmed_at)
            <x-filament::section :heading="__('Preparation details')">
                <p>{{ __('Confirmed by :actor on :date.', ['actor' => $batch->confirmedBy?->name, 'date' => $batch->confirmed_at->format('Y-m-d H:i T')]) }}</p>
                @if ($batch->currentValidation)
                    <p>{{ __('Confirmed revision :revision', ['revision' => $batch->currentValidation->revision]) }} · {{ Display::mappingName($batch->currentValidation) }}</p>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
