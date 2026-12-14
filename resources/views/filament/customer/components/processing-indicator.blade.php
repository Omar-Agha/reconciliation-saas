@if ($mode === 'active')
    <x-filament::loading-indicator aria-hidden="true" data-processing-state="active" style="width:1rem;height:1rem;flex:none" />
@elseif ($mode === 'queued' || $mode === 'retry')
    <x-filament::icon icon="heroicon-o-clock" aria-hidden="true" :data-processing-state="$mode" style="width:1rem;height:1rem;flex:none" />
@endif
