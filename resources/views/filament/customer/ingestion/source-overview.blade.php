@php
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Filament\Customer\Resources\MappingTemplateResource;
    $filters = ['filters' => ['data_source_id' => ['value' => $source->id]]];
@endphp
<div style="display:grid;gap:1.5rem">
    <x-filament::section :heading="__('Ingestion summary')">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:1rem">
            @foreach (['total' => __('Total imports'), 'prepared' => __('Prepared imports'), 'attention' => __('Requires attention'), 'templates' => __('Active mapping templates')] as $key => $label)
                <div><dt>{{ $label }}</dt><dd style="font-size:1.35rem;font-weight:650">{{ number_format($overview[$key]) }}</dd></div>
            @endforeach
            <div><dt>{{ __('Last upload') }}</dt><dd>{{ $overview['last_upload'] ? \Illuminate\Support\Carbon::parse($overview['last_upload'])->format('Y-m-d H:i T') : __('No uploads') }}</dd></div>
        </dl>
    </x-filament::section>
    <x-filament::section :heading="__('Source import history')">
        @include('filament.customer.ingestion.recent', ['imports' => $overview['recent']])
        @if ($overview['total'] === 0)<p>{{ __('This source has no uploads yet.') }}</p>@endif
        <x-filament::link :href="ImportBatchResource::getUrl('index', $filters)">{{ __('View imports for this source') }}</x-filament::link>
    </x-filament::section>
    <x-filament::section :heading="__('Source mapping templates')">
        @forelse ($templates as $template)
            <p>
                <x-filament::link :href="MappingTemplateResource::getUrl('view', ['record' => $template])">{{ $template->name }}</x-filament::link>
                @if($template->archived_at)<x-filament::badge color="gray">{{ __('Archived') }}</x-filament::badge>@endif
            </p>
        @empty
            <p>{{ __('This source has no mapping templates yet.') }}</p>
        @endforelse
        <x-filament::link :href="MappingTemplateResource::getUrl('index', $filters)">{{ __('View templates for this source') }}</x-filament::link>
    </x-filament::section>
</div>
