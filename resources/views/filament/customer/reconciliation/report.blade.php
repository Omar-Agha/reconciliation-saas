@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
@endphp
<x-filament-panels::page>
    <div style="display:flex;flex-wrap:wrap;gap:1rem">
        <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $runId])">{{ __('reconciliation.back_run') }}</x-filament::link>
        <x-filament::link :href="ReconciliationRunResource::getUrl('findings', ['record' => $runId])">{{ __('reconciliation.findings') }}</x-filament::link>
    </div>
    <x-filament::section :heading="__('reconciliation.report')">
        <p>{{ __('reconciliation.historical_report') }}</p>
        <p>{{ __('reconciliation.groups', ['count' => $report->run->acceptedCount]) }}</p>
        <p>{{ __('reconciliation.discrepancy_pairs', ['count' => array_sum(array_column($report->units, 'discrepancies'))]) }}</p>
        <p>{{ __('reconciliation.withheld', ['count' => $report->run->withheldCount]) }}</p>
        @if ($report->units === [])
            <p style="margin-block-start:1rem">{{ __('reconciliation.empty_report') }}</p>
        @endif
    </x-filament::section>
    @foreach ($report->units as $unit)
        <x-filament::section :heading="($unit['side'] === 'left' ? $leftName : $rightName) . ' · ' . $unit['currency'] . ' · ' . __('reconciliation.scale', ['scale' => $unit['scale']])">
            <p>{{ __('reconciliation.side_counts', ['admitted' => $unit['admitted'], 'accepted' => $unit['accepted'], 'unresolved' => $unit['unresolved']]) }}</p>
            <p>{{ __('reconciliation.exact_totals') }}</p>
            <ul class="mt-3 space-y-2">
                @foreach ($report->outcomes as $key => $bucket)
                    @php [$side, $code, $scale, $outcome] = explode(':', $key); @endphp
                    @if ($side === $unit['side'] && $code === $unit['currency'] && (int) $scale === $unit['scale'])
                        <li>
                            {{ __('reconciliation.outcomes.' . $outcome) }} · {{ $bucket['records'] }} ·
                            <bdi dir="ltr">{{ Display::amount($bucket['primary_minor'], (int) $scale, $code) }}</bdi>
                            @if ($bucket['discrepancies'] > 0)
                                <span> · {{ __('reconciliation.signed_difference') }} <bdi dir="ltr">{{ Display::amount($bucket['signed_delta_minor'], (int) $scale, $code) }}</bdi></span>
                            @endif
                        </li>
                    @endif
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
