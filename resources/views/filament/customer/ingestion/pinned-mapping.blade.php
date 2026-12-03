@php
    use App\Filament\Customer\Ingestion\IngestionDisplay;
    use App\Filament\Customer\Ingestion\MappingInputs;

    $configuration = $validation->inline_mapping ?? $validation->mappingVersion?->configuration;
    $columnLabels = MappingInputs::columns($batch, true);
    $fieldLabels = MappingInputs::fields();
@endphp
<dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem">
    @foreach ($configuration['bindings'] ?? [] as $field => $position)
        <div><dt>{{ $fieldLabels[$field] ?? $field }}</dt><dd>{{ $columnLabels[$position] ?? __('Column :position', ['position' => $position]) }}</dd></div>
    @endforeach
    @foreach (IngestionDisplay::settings($validation->effective_settings) as $label => $value)
        <div><dt>{{ $label }}</dt><dd style="overflow-wrap:anywhere">{{ $value }}</dd></div>
    @endforeach
</dl>
