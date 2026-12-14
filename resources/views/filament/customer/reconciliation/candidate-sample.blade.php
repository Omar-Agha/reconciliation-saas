@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
@endphp
<div style="display:grid;gap:0.5rem;margin-block-start:0.5rem">
    @if ($details->proof->degree !== null)
        <p><strong>{{ __('reconciliation.candidate_count', ['count' => $details->proof->degree]) }}</strong></p>
    @else
        <p><strong>{{ __('reconciliation.candidate_sample_count', ['count' => count($details->proof->samples)]) }}</strong></p>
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
