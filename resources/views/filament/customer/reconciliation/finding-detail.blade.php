@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Modules\Reconciliation\Runs\RunSide;
@endphp
<x-filament::section :heading="__('reconciliation.outcomes.'.$selected->outcome)">
    <div style="display:grid;gap:1rem">
        @foreach ($details->messages as $message)
            <p>{{ __('reconciliation.'.$message) }}</p>
        @endforeach
        @if ($selected->delta_minor !== null)
            <div style="font-size:1.125rem"><strong>{{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}
                <bdi>{{ Display::amount((string) $selected->delta_minor, $selected->currency_scale, $selected->currency_code) }}</bdi></strong></div>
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
        @if ($details->proof->samples !== [] && $selected->outcome !== 'already_reconciled')
            <details>
                <summary style="cursor:pointer">{{ __('reconciliation.candidate_details') }}</summary>
                <div style="display:grid;gap:0.5rem;margin-block-start:0.5rem">
                    @if ($details->proof->degree !== null)
                        <p>{{ __('reconciliation.candidate_count', ['count' => $details->proof->degree]) }}</p>
                    @endif
                    <p>{{ __($details->completeSample() ? 'reconciliation.candidates_complete' : 'reconciliation.candidate_samples') }}</p>
                    <ul role="list">
                        @foreach ($details->proof->samples as $candidate)
                            @php($captured = $evidence[$candidate] ?? null)
                            <li>
                                <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $candidate])">
                                    <bdi>{{ $externalIds[$candidate] ?? __('transactions.numbered_transaction', ['id' => $candidate]) }}</bdi>
                                </x-filament::link>
                                @if ($captured)
                                    · <bdi>{{ $captured->civilDate }}</bdi>
                                    · <bdi>{{ Display::amount($captured->money['minor_units'], $captured->money['scale'], $captured->money['currency']) }}</bdi>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </details>
        @endif
    </div>
</x-filament::section>
