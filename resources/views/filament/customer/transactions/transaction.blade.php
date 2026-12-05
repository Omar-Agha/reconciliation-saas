@php
    use App\Filament\Customer\Transactions\TransactionDisplay as Display;
    $evidence = $transaction['evidence'];
    $grid = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));gap:1rem';
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('transactions.financial_facts')">
        <dl style="{{ $grid }}">
            <div><dt>{{ __('transactions.primary_amount') }}</dt><dd><strong><bdi>{{ Display::exact($transaction['amount'], $transaction['scale']) }} {{ $transaction['currency'] }}</bdi></strong></dd></div>
            <div><dt>{{ __('transactions.scale') }}</dt><dd>{{ $transaction['scale'] }}</dd></div>
            <div><dt>{{ __('transactions.direction') }}</dt><dd>{{ __('transactions.direction_value.'.($transaction['direction']?->value ?? 'unknown')) }}</dd></div>
            <div><dt>{{ __('transactions.civil_date') }}</dt><dd><bdi>{{ $transaction['date'] }}</bdi></dd></div>
            <div><dt>{{ __('transactions.timestamp') }}</dt><dd>
                @if ($evidence->instantAmbiguous)
                    {{ __('transactions.ambiguous') }}
                @elseif ($evidence->instant)
                    <bdi>{{ $evidence->instant->value }}</bdi>
                    <div>{{ __('transactions.observation_id', ['id' => $evidence->instant->observationId]) }}</div>
                @else
                    {{ __('transactions.missing') }}
                @endif
            </dd></div>
            @if ($evidence->instant)
                <div><dt>{{ __('transactions.historical_offset') }}</dt><dd>
                    @if ($evidence->offsetAmbiguous)
                        {{ __('transactions.ambiguous') }}
                    @else
                        <bdi>{{ __('transactions.offset_seconds', ['seconds' => $evidence->instant->offsetSeconds]) }}</bdi>
                    @endif
                </dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('transactions.source_identity')">
        <dl style="{{ $grid }}">
            <div><dt>{{ __('Data source') }}</dt><dd><bdi>{{ $transaction['source'] }}</bdi></dd></div>
            <div><dt>{{ __('transactions.transaction_id') }}</dt><dd><bdi>#{{ $transaction['id'] }}</bdi></dd></div>
            <div><dt>{{ __('transactions.identity_mode') }}</dt><dd>{{ Display::identity($transaction['mode']) }}</dd></div>
            @if ($transaction['externalId'] !== null)
                <div><dt>{{ __('transactions.external_id') }}</dt><dd style="overflow-wrap:anywhere"><bdi>{{ $transaction['externalId'] }}</bdi></dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('transactions.additional_evidence')">
        <dl style="{{ $grid }}">
            @foreach (['gross', 'fee', 'net'] as $name)
                @php($component = $evidence->components[$name] ?? null)
                <div><dt>{{ __('transactions.'.$name) }}</dt><dd>
                    @if ($component)
                        <bdi>{{ $component->value->toDecimal() }} {{ $component->value->currencyCode() }}</bdi>
                        <div>{{ __('transactions.observation_id', ['id' => $component->observationId]) }}</div>
                    @else
                        {{ __('transactions.missing') }}
                    @endif
                </dd></div>
            @endforeach
            @foreach (['reference' => $evidence->reference, 'settlement_reference' => $evidence->settlementReference] as $name => $projection)
                <div><dt>{{ __('transactions.'.$name) }}</dt><dd style="overflow-wrap:anywhere">
                    @if ($projection->isAmbiguous())
                        {{ __('transactions.ambiguous') }}
                    @elseif ($projection->value() !== null)
                        <bdi>{{ $projection->value() }}</bdi>
                        <div>{{ __('transactions.observation_id', ['id' => $projection->observationId]) }}</div>
                    @else
                        {{ __('transactions.missing') }}
                    @endif
                </dd></div>
            @endforeach
            @if ($evidence->description)
                <div><dt>{{ __('transactions.description') }}</dt><dd style="overflow-wrap:anywhere;white-space:pre-wrap"><bdi>{{ $evidence->description->value }}</bdi></dd>
                    <dd>{{ __('transactions.observation_id', ['id' => $evidence->description->observationId]) }}</dd></div>
            @endif
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('transactions.eligibility')">
        <div style="display:grid;gap:0.5rem">
            <div><x-filament::badge :color="$evidence->isEligible() ? 'success' : 'warning'">{{ __($evidence->isEligible() ? 'transactions.eligible' : 'transactions.ineligible') }}</x-filament::badge></div>
            @if ($evidence->ineligibility)
                <ul role="list">
                    @foreach ($evidence->ineligibility as $reason)
                        <li>{{ __('transactions.eligibility_reason.'.$reason->value) }}</li>
                    @endforeach
                </ul>
            @endif
            <p>{{ __('transactions.eligibility_help') }}</p>
        </div>
    </x-filament::section>

    <x-filament::section id="evidence-lineage" :heading="__('transactions.accepted_history')">
        @include('filament.customer.transactions.observations', ['paginator' => $history, 'isIssue' => false])
    </x-filament::section>
</x-filament-panels::page>
