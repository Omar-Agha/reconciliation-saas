@if ($mode === 'queued' || $mode === 'active')
    <x-filament::loading-indicator aria-hidden="true" :data-processing-state="$mode" style="width:1rem;height:1rem;flex:none" />
@elseif ($mode === 'retry')
    <x-filament::icon icon="heroicon-o-arrow-path" aria-hidden="true" data-processing-state="retry" style="width:1rem;height:1rem;flex:none" />
@endif
