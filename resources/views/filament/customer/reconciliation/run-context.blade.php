@php
    use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
@endphp
<div style="display:grid;gap:0.65rem">
    <div style="display:flex;flex-wrap:wrap;gap:0.5rem 1rem;align-items:center">
        <x-filament::link :href="ReconciliationConfigurationResource::getUrl('view', ['record' => $run->configurationId])">{{ $configurationName }}</x-filament::link>
        <span>{{ __('reconciliation.run_number', ['id' => $run->id]) }}</span>
        <span>{{ __('reconciliation.purposes.'.$run->purpose->value) }}</span>
        <span>{{ __('reconciliation.version_number', ['version' => $policyNumber]) }}</span>
        @if ($run->currencyCode)
            <bdi>{{ $run->currencyCode }}</bdi>
        @endif
    </div>
    <dl style="display:flex;gap:0.5rem 1.5rem;flex-wrap:wrap">
        @foreach ([[$leftName, $run->left], [$rightName, $run->right]] as [$name, $period])
            <div><dt><strong>{{ $name }}</strong></dt><dd><bdi>{{ $period['from'] }} – {{ $period['through'] }}</bdi></dd></div>
        @endforeach
    </dl>
</div>
