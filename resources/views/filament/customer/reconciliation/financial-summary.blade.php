@php
    use App\Modules\Reconciliation\Runs\RunSide;
    $sides = ['left' => $leftName, 'right' => $rightName];
    $counts = [
        'left' => $report->recordCounts(RunSide::Left),
        'right' => $report->recordCounts(RunSide::Right),
    ];
@endphp
<div style="display:grid;gap:1rem">
    <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,10rem),1fr));gap:0.75rem">
        @foreach ([
            'new_matches' => $report->run->acceptedCount,
            'pair_count' => array_sum(array_column($report->units, 'discrepancies')),
            'withheld_count' => $report->run->withheldCount,
        ] as $label => $count)
            <div style="padding:0.75rem;border:1px solid color-mix(in srgb,currentColor 15%,transparent);border-radius:0.65rem" @if ($label === 'new_matches') aria-label="{{ __('reconciliation.groups', ['count' => $count]) }}" @endif><dt>{{ __('reconciliation.'.$label) }}</dt><dd style="font-size:1.75rem;font-weight:700;font-variant-numeric:tabular-nums">{{ number_format($count) }}</dd></div>
        @endforeach
    </dl>
    @if ($report->units === [])
        <p>{{ __('reconciliation.empty_report') }}</p>
    @else
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem">
            @foreach ($sides as $side => $name)
                @php($metrics = $counts[$side])
                @if ($metrics['admitted'] === 0)
                    <div><x-filament::badge color="gray">{{ $name }}</x-filament::badge>
                        <p style="margin-block-start:0.45rem">{{ __('reconciliation.empty_source', ['source' => $name]) }}</p>
                    </div>
                    @continue
                @endif
                <div style="display:grid;gap:0.5rem" aria-label="{{ __('reconciliation.side_counts', ['admitted' => $metrics['admitted'], 'accepted' => $metrics['accepted'], 'unresolved' => $metrics['unresolved']]) }}">
                    <div><strong>{{ $name }}</strong> · {{ __('reconciliation.record_coverage', ['count' => $metrics['accepted'] + $metrics['previously_reconciled'], 'total' => $metrics['admitted']]) }}</div>
                    <div aria-hidden="true" style="display:flex;gap:2px;height:0.4rem;overflow:hidden;border-radius:0.5rem">
                        @foreach (['accepted' => '#268653', 'previously_reconciled' => '#1974a3', 'unresolved' => '#a66d21'] as $label => $color)
                            @if ($metrics[$label] > 0)<span style="flex:{{ $metrics[$label] }};background:{{ $color }}"></span>@endif
                        @endforeach
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:0.25rem 0.75rem">
                        <span>{{ __('reconciliation.new_records') }} <strong>{{ $metrics['accepted'] }}</strong></span>
                        <x-filament::badge color="info">{{ __('reconciliation.outcomes.already_reconciled') }} {{ $metrics['previously_reconciled'] }}</x-filament::badge>
                        <x-filament::badge color="warning">{{ __('reconciliation.unresolved_total') }} {{ $metrics['unresolved'] }}</x-filament::badge>
                    </div>
                </div>
            @endforeach
        </div>
        @if ($report->run->acceptedCount === 0 && ($counts['left']['previously_reconciled'] + $counts['right']['previously_reconciled']) > 0)
            <p>{{ __('reconciliation.repeat_run_help') }}</p>
        @endif
    @endif
</div>
