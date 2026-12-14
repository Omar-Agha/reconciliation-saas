@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Modules\Reconciliation\Runs\RunSide;
@endphp
<x-filament::section :heading="__('reconciliation.outcomes.'.$selected->outcome)">
    <div style="display:grid;gap:1rem">
        @foreach ($details->messages as $message)
            <p>{{ __('reconciliation.'.$message) }}</p>
        @endforeach
        @if ($selected->delta_minor !== null)
            <div style="padding:0.75rem;border-inline-start:0.25rem solid currentColor">
                <div>{{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}</div>
                <strong style="font-size:1.75rem"><bdi>{{ Display::amount((string) $selected->delta_minor, $selected->currency_scale, $selected->currency_code) }}</bdi></strong>
            </div>
        @endif
        @if (in_array($selected->outcome, ['ambiguous', 'search_incomplete'], true))
            @include('filament.customer.reconciliation.candidate-sample')
        @endif
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem">
            @foreach ([$selected->transaction_id, $selected->counterpart_id] as $transactionId)
                @if (isset($evidence[$transactionId]))
                    @include('filament.customer.reconciliation.participant', [
                        'input' => $evidence[$transactionId],
                        'sourceName' => $evidence[$transactionId]->side === RunSide::Left ? $leftName : $rightName,
                        'participantLink' => $transactionId === $selected->counterpart_id ? __('reconciliation.counterpart_transaction') : null,
                    ])
                @endif
            @endforeach
        </div>
        @foreach ($evidence[$selected->transaction_id]->ineligibility ?? [] as $reason)
            <p>{{ __('reconciliation.reason.'.$reason->value) }}</p>
        @endforeach
        @if ($selected->applied_match_id || $selected->previous_match_id)
            <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $selected->applied_match_id ?? $selected->previous_match_id])">{{ __($selected->previous_match_id ? 'reconciliation.previous_match_link' : 'reconciliation.match') }}</x-filament::link>
        @endif
        @if (! in_array($selected->outcome, ['ambiguous', 'search_incomplete', 'already_reconciled'], true) && $details->proof->samples !== [])
            <details>
                <summary style="cursor:pointer">{{ __('reconciliation.candidate_details') }}</summary>
                @include('filament.customer.reconciliation.candidate-sample')
            </details>
        @endif
    </div>
</x-filament::section>
