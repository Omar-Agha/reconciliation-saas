@if ($paginator->hasPages())
    <nav aria-label="{{ $label }}" style="display:flex;align-items:center;gap:0.75rem;margin-top:1rem">
        @if ($paginator->previousPageUrl())
            <x-filament::button tag="a" :href="$paginator->previousPageUrl()" color="gray" size="sm">{{ __('Previous') }}</x-filament::button>
        @endif
        <span>{{ __('Page :number', ['number' => $paginator->currentPage()]) }}</span>
        @if ($paginator->nextPageUrl())
            <x-filament::button tag="a" :href="$paginator->nextPageUrl()" color="gray" size="sm">{{ __('Next') }}</x-filament::button>
        @endif
    </nav>
@endif
