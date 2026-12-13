@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
@endphp
<x-filament::section :heading="$sourceName" compact>
    <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:0.65rem">
        @if (isset($externalIds[$input->transactionId]))
            <div><dt>{{ __('transactions.external_id') }}</dt><dd style="overflow-wrap:anywhere"><bdi>{{ $externalIds[$input->transactionId] }}</bdi></dd></div>
        @endif
        <div><dt>{{ __('reconciliation.reference') }}</dt><dd style="overflow-wrap:anywhere"><bdi>{{ $input->reference ?? ($input->referenceAmbiguous ? __('transactions.ambiguous') : __('transactions.missing')) }}</bdi></dd></div>
        <div><dt>{{ __('Transaction date') }}</dt><dd><bdi>{{ $input->civilDate }}</bdi></dd></div>
        <div><dt>{{ __('transactions.primary_amount') }}</dt><dd><strong><bdi>{{ Display::amount($input->money['minor_units'], $input->money['scale'], $input->money['currency']) }}</bdi></strong></dd></div>
        <div><dt>{{ __('transactions.direction') }}</dt><dd>{{ __('transactions.direction_value.'.($input->direction?->value ?? 'unknown')) }}</dd></div>
        @isset($allocated)
            <div><dt>{{ __('reconciliation.allocated') }}</dt><dd><bdi>{{ $allocated }}</bdi></dd></div>
        @endisset
    </dl>
    <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $input->transactionId])" style="margin-block-start:0.65rem">{{ $participantLink ?? __('reconciliation.transaction_lineage') }}</x-filament::link>
</x-filament::section>
