@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Modules\Ingestion\Enums\ImportBatchStatus as Status;
@endphp
<div style="display:grid;gap:0.55rem;margin-top:0.75rem">
    @if ($reprocessing)
        <div role="status" style="display:flex;align-items:center;gap:0.5rem">
            @include('filament.customer.components.processing-indicator', ['mode' => $processing['mode'] ?? null])
            <strong>{{ $reprocessing['delivery'] === 'waiting' && ($processing['mode'] ?? null) === 'retry'
                ? $processing['label'] : __('reprocessing.'.($reprocessing['delivery'] ?? $reprocessing['status'])) }}</strong>
        </div>
        <p>{{ __('reprocessing.base', ['revision' => $reprocessing['base_revision']]) }} {{ __('reprocessing.pending', ['version' => $reprocessing['target_version']]) }}.</p>
        @if ($reprocessing['status'] === 'failed')
            <p>{{ Display::failure($batch->failure_code) }}</p>
        @endif
        @if (! $batch->dataSource?->isActive() && $batch->status->canRetry() && $this->canManageReprocessing)
            <p>{{ __('reprocessing.archive') }}</p>
        @endif
    @elseif ($previous)
        <strong role="status">{{ __('reprocessing.complete') }}</strong>
        <p>{{ __('reprocessing.comparison', [
            'previous' => $previous->parser_version, 'before' => number_format($previous->record_count),
            'current' => $publication->parser_version, 'after' => number_format($publication->record_count),
        ]) }}</p>
        @if (isset($parserMetadata['data_records_scanned']))
            <p>{{ __('ingestion.skipped_rows') }} · {{ number_format($parserMetadata['blank_records']) }}
                @if ($parserMetadata['blank_position_sample'] ?? [])
                    · {{ __('ingestion.skipped_sample', ['positions' => implode(', ', $parserMetadata['blank_position_sample'])]) }}
                @endif
            </p>
        @endif
        @if ($batch->status === Status::AwaitingMapping)
            <p>{{ __($layoutChanged ? 'reprocessing.layout' : 'reprocessing.fresh') }}</p>
            @if ($batch->dataSource?->isActive() && ImportBatchResource::can('validateImport', $batch))
                <div><x-filament::button size="sm" wire:click="mountAction('mapping')">{{ __('Configure mapping') }}</x-filament::button></div>
            @endif
        @endif
    @elseif ($this->canStartReprocessing)
        <strong>{{ __('reprocessing.title') }}</strong>
        <p>{{ __('reprocessing.guide') }}</p>
        <p>{{ __('reprocessing.paths') }}</p>
    @endif
</div>
