@php
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
@endphp
@if ($imports->isNotEmpty())
    <ul role="list" style="display:grid;gap:0.75rem;margin-bottom:0.75rem">
        @foreach ($imports as $import)
            <li style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
                <x-filament::link :href="ImportBatchResource::getUrl('view', ['record' => $import])">{{ $import->original_filename }}</x-filament::link>
                <x-filament::badge :color="Display::color($import->status)">{{ Display::status($import->status) }}</x-filament::badge>
                <span>{{ $import->dataSource?->name }} · {{ $import->uploaded_at->format('Y-m-d H:i T') }}</span>
            </li>
        @endforeach
    </ul>
@endif
