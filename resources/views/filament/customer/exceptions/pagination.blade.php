@if ($page->previousPageUrl() || $page->nextPageUrl())
    <div style="display:flex;flex-wrap:wrap;gap:1rem;margin-block-start:0.75rem">
        @if ($page->previousPageUrl())
            <x-filament::link :href="$page->previousPageUrl()">{{ __('reconciliation.previous') }}</x-filament::link>
        @endif
        @if ($page->nextPageUrl())
            <x-filament::link :href="$page->nextPageUrl()">{{ __('reconciliation.next') }}</x-filament::link>
        @endif
    </div>
@endif
