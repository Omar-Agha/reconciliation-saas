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
    @if ($details->proof->samples)
        <table style="inline-size:100%;font-size:0.875rem;overflow-wrap:anywhere;table-layout:fixed">
            <caption class="sr-only">{{ __('reconciliation.candidate_details') }}</caption>
            <thead>
                <tr>
                    @foreach (['transaction', 'date', 'amount'] as $column)
                        <th scope="col" style="text-align:start;padding:0.4rem">{{ __('reconciliation.'.$column) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($details->proof->samples as $candidate)
                    @php($captured = $evidence[$candidate] ?? null)
                    <tr style="border-block-start:1px solid color-mix(in srgb,currentColor 14%,transparent)">
                        <td style="padding:0.4rem">
                            <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $candidate])">
                                <bdi>{{ $externalIds[$candidate] ?? __('transactions.numbered_transaction', ['id' => $candidate]) }}</bdi>
                            </x-filament::link>
                        </td>
                        <td style="padding:0.4rem"><bdi>{{ $captured?->civilDate ?? '—' }}</bdi></td>
                        <td style="padding:0.4rem"><bdi dir="ltr">{{ $captured ? Display::amount($captured->money['minor_units'], $captured->money['scale'], $captured->money['currency']) : '—' }}</bdi></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
