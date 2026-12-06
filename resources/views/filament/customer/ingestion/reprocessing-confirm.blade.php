<div style="display:grid;gap:0.75rem">
    @if ($operation === 'start')
        @php($profile = $batch->parser_config ?? [])
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,10rem),1fr));gap:0.75rem;overflow-wrap:anywhere">
            <div><dt>{{ __('Original file') }}</dt><dd>{{ $batch->original_filename }}</dd></div>
            <div><dt>{{ __('Data source') }}</dt><dd>{{ $batch->dataSource?->name }}</dd></div>
            <div><dt>{{ __('reprocessing.current') }}</dt><dd>{{ __('reprocessing.revision', ['revision' => $intent['base'] ?? $batch->published_revision]) }} · {{ __('reprocessing.parser', ['version' => $batch->parser_version]) }}</dd></div>
            <div><dt>{{ __('reprocessing.target') }}</dt><dd>{{ __('reprocessing.parser', ['version' => $target]) }}</dd></div>
            @if (isset($profile['header']))
                <div><dt>{{ __('Header row number') }}</dt><dd>{{ $profile['header'] }}</dd></div>
            @endif
            @if (isset($profile['delimiter']))
                <div><dt>{{ __('Delimiter') }}</dt><dd>{{ match ($profile['delimiter']) { ',' => __('Comma delimiter'), ';' => __('Semicolon delimiter'), default => __('Tab delimiter') } }}</dd></div>
            @elseif ($raw && isset($batch->parser_metadata['worksheet']['name']))
                <div><dt>{{ __('Worksheet') }}</dt><dd>{{ $batch->parser_metadata['worksheet']['name'] }}</dd></div>
            @endif
        </dl>
    @endif
    <p>{{ __('reprocessing.confirmations.'.$operation) }}</p>
</div>
