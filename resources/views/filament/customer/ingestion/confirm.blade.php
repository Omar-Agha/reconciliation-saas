@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
@endphp
<div style="display:grid;gap:0.75rem">
    <p>{{ __('Confirming freezes this exact validation and its source evidence. This step prepares the import for a later transaction stage.') }}</p>
    <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.65rem">
        <div><dt>{{ __('Original file') }}</dt><dd>{{ $batch->original_filename }}</dd></div>
        <div><dt>{{ __('Data source') }}</dt><dd>{{ $batch->dataSource?->name }}</dd></div>
        <div><dt>{{ __('Published rows') }}</dt><dd>{{ $batch->parser_metadata['record_count'] ?? 0 }}</dd></div>
        <div><dt>{{ __('Validation revision') }}</dt><dd>{{ $validation->revision }} · {{ Display::outcome($validation->status) }}</dd></div>
        <div><dt>{{ __('Mapping') }}</dt><dd>{{ Display::mappingName($validation) }}</dd></div>
        <div><dt>{{ __('Blocking errors and warnings') }}</dt><dd>{{ $validation->summary['blocking_errors'] ?? '—' }} / {{ $validation->summary['warnings'] ?? '—' }}</dd></div>
        @foreach (Display::settings($validation->effective_settings) as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
</div>
