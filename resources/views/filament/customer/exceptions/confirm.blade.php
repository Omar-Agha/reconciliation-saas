@php
    use App\Filament\Customer\Reconciliation\Display;
    $match = isset($decision);
    $records = $match ? [$left, $right] : array_filter([$evidence[$selected->transaction_id], $evidence[$selected->counterpart_id] ?? null]);
@endphp
<div style="display:grid;gap:0.65rem;overflow-wrap:anywhere">
    <p>{{ __($reviewCase ? 'exceptions.attach_help' : ($match ? 'exceptions.open_match_help' : 'exceptions.open_help')) }}</p>
    <strong>{{ $match ? __('reconciliation.match_number', ['id' => $decision->id]) : __('reconciliation.outcomes.'.$selected->outcome) }}
        · {{ __('reconciliation.run_number', ['id' => $match ? $decision->runId : $runId]) }}</strong>
    @if ($match)
        <p>{{ __('exceptions.automated') }} · {{ __('reconciliation.evidence_status.'.$currentStatus) }}</p>
    @endif
    @foreach ($records as $recordInput)
        <div>
            <bdi>{{ $recordInput->side->value === 'left' ? $leftName : $rightName }}</bdi> ·
            <bdi>{{ $recordInput->reference ?? __($recordInput->referenceAmbiguous ? 'transactions.ambiguous' : 'transactions.missing') }}</bdi> ·
            <strong><bdi>{{ Display::amount($recordInput->money['minor_units'], $recordInput->money['scale'], $recordInput->money['currency']) }}</bdi></strong>
        </div>
    @endforeach
    @if (! $match && $selected->delta_minor !== null)
        <p>{{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}
            <strong><bdi>{{ Display::amount((string) $selected->delta_minor, $selected->currency_scale, $selected->currency_code) }}</bdi></strong></p>
    @endif
</div>
