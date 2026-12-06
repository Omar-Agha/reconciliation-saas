@php
    use App\Filament\Customer\Resources\ImportBatchResource;
@endphp
<x-filament::section id="publication-history" :heading="__('reprocessing.history')">
    <ul role="list" style="display:grid;gap:0.8rem">
        @foreach ($publications as $entry)
            <li style="display:flex;align-items:center;gap:0.5rem 0.75rem;flex-wrap:wrap">
                <strong>{{ __('reprocessing.revision', ['revision' => $entry->parsing_revision]) }}</strong>
                <span>{{ __('reprocessing.parser', ['version' => $entry->parser_version]) }}</span>
                <x-filament::badge :color="$entry->parsing_revision === $batch->published_revision ? 'success' : 'gray'">
                    {{ $entry->parsing_revision === $batch->published_revision ? __('Current') : __('reprocessing.historical') }}
                </x-filament::badge>
                <span>{{ __('Published rows') }} · {{ number_format($entry->record_count) }}</span>
                @if ($entry->published_at)
                    <time datetime="{{ $entry->published_at->toAtomString() }}">{{ $entry->published_at->format('Y-m-d H:i T') }}</time>
                @endif
                @if (isset($entry->parser_metadata['data_records_scanned']))
                    <span>{{ __('ingestion.skipped_rows') }} · {{ number_format($entry->parser_metadata['blank_records']) }}</span>
                    @if ($entry->parser_metadata['blank_position_sample'] ?? [])
                        <span>{{ __('ingestion.skipped_sample', ['positions' => implode(', ', $entry->parser_metadata['blank_position_sample'])]) }}</span>
                    @endif
                @endif
                @if ($raw)
                    <x-filament::link :href="ImportBatchResource::getUrl('view', ['record' => $batch, 'publication' => $entry->parsing_revision]).'#source-preview'">
                        {{ __('reprocessing.preview', ['revision' => $entry->parsing_revision]) }}
                    </x-filament::link>
                @endif
            </li>
        @endforeach
    </ul>
    @include('filament.customer.ingestion.pager', ['paginator' => $publications, 'label' => __('reprocessing.pages')])
</x-filament::section>
