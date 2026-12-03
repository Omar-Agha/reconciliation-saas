@php
    use App\Filament\Customer\Ingestion\MappingInputs;
    use App\Filament\Customer\Ingestion\IngestionDisplay;
    use App\Filament\Customer\Resources\DataSourceResource;
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('Template details')">
        <p><x-filament::link :href="DataSourceResource::getUrl('view', ['record' => $template->data_source_id])">{{ $template->dataSource?->name }}</x-filament::link>
            · {{ $template->archived_at ? __('Archived') : __('Active') }}</p>
        <p>{{ __('Created by :actor on :date.', ['actor' => $template->createdBy?->name, 'date' => $template->created_at->format('Y-m-d H:i T')]) }}</p>
    </x-filament::section>
    <x-filament::section :heading="__('Immutable versions')">
        @forelse ($versions as $version)
            <details style="padding:0.65rem 0">
                <summary style="cursor:pointer">
                    <strong>{{ __('Version :number', ['number' => $version->version_number]) }}</strong>
                    · {{ $version->createdBy?->name }} · {{ $version->created_at->format('Y-m-d H:i T') }}
                </summary>
                <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem;margin-top:0.75rem">
                    @foreach ($version->configuration['bindings'] as $field => $position)
                        <div><dt>{{ MappingInputs::fields()[$field] ?? $field }}</dt><dd>{{ __('Column :position', ['position' => $position]) }}</dd></div>
                    @endforeach
                    @foreach (IngestionDisplay::settings($version->configuration['settings']) as $field => $value)
                        <div><dt>{{ $field }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
            </details>
        @empty
            <p>{{ __('Choose a parsed import from this source to publish the first version.') }}</p>
        @endforelse
        @include('filament.customer.ingestion.pager', ['paginator' => $versions, 'label' => __('Mapping version pages')])
    </x-filament::section>
</x-filament-panels::page>
