@php
    use App\Filament\Customer\Resources\DataSourceResource;
    use App\Filament\Customer\Resources\ImportBatchResource;
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="$name" :description="__('Your access is :role.', ['role' => $role])">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:1rem">
            @foreach (['sources' => __('Active data sources'), 'total' => __('Total imports'), 'attention' => __('Requires attention'), 'processing' => __('Processing'), 'prepared' => __('Prepared imports')] as $key => $label)
                <div><dt>{{ $label }}</dt><dd style="font-size:1.55rem;font-weight:650">{{ number_format($overview[$key]) }}</dd></div>
            @endforeach
        </dl>
        @if (DataSourceResource::canCreate() || (ImportBatchResource::canCreate() && $overview['sources'] > 0))
            <div style="display:flex;flex-wrap:wrap;gap:0.75rem;margin-top:1rem">
                @if (DataSourceResource::canCreate())
                    <x-filament::button tag="a" :color="$overview['sources'] > 0 ? 'gray' : 'primary'" :href="DataSourceResource::getUrl('create')">{{ __('Create data source') }}</x-filament::button>
                @endif
                @if (ImportBatchResource::canCreate() && $overview['sources'] > 0)
                    <x-filament::button tag="a" :href="ImportBatchResource::getUrl('create')">{{ __('New import') }}</x-filament::button>
                @endif
            </div>
        @endif
    </x-filament::section>
    <x-filament::section :heading="__('Recent imports')">
        @include('filament.customer.ingestion.recent', ['imports' => $overview['recent']])
        @if ($overview['total'] > 0)
            <x-filament::link :href="ImportBatchResource::getUrl('index')">{{ __('View all imports') }}</x-filament::link>
        @elseif ($overview['sources'] === 0)
            <p>{{ __('An organization administrator can create a data source to get started.') }}</p>
        @else
            <p>{{ __('Select an active source to upload the first CSV or XLSX file.') }}</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
