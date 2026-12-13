@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    $days = (new DateTimeImmutable($left->civilDate))->diff(new DateTimeImmutable($right->civilDate))->format('%r%a');
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('reconciliation.accepted_decision')">
        <p>{{ __('reconciliation.decision_by', ['name' => $actorName, 'time' => $decision->decidedAt]) }}</p>
        <p>{{ __('reconciliation.fixed_policy') }}</p>
        <p>{{ __('reconciliation.date_difference', ['days' => $days]) }}</p>
        <p>{{ __('reconciliation.reference') }} <bdi>{{ $left->reference }}</bdi></p>
        <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $decision->runId])">{{ $configurationName }} · {{ __('reconciliation.run_number', ['id' => $decision->runId]) }} · {{ __('reconciliation.version_number', ['version' => $policy->number]) }}</x-filament::link>
    </x-filament::section>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,17rem),1fr));gap:1rem">
        @foreach ([[$leftName, $left], [$rightName, $right]] as [$sourceName, $input])
            <x-filament::section :heading="$sourceName">
                <p>{{ __('reconciliation.date') }} <bdi dir="ltr">{{ $input->civilDate }}</bdi></p>
                <p>{{ __('reconciliation.amount') }} <bdi dir="ltr">{{ Display::amount($input->money['minor_units'], $input->money['scale'], $input->money['currency']) }}</bdi></p>
                <p>{{ __('reconciliation.allocated') }} <bdi dir="ltr">{{ Display::amount($decision->amountMinor, $decision->scale, $decision->currency) }}</bdi></p>
                <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $input->transactionId])">{{ __('reconciliation.transaction_lineage') }}</x-filament::link>
            </x-filament::section>
        @endforeach
    </div>
    <x-filament::section :heading="__('reconciliation.current_evidence')">
        @if ($decision->disputed())
            <p>{{ __('reconciliation.disputed') }}</p>
            @foreach ([[$leftName, $decision->leftCurrent], [$rightName, $decision->rightCurrent]] as [$source, $current])
                @foreach ($current?->holds ?? [] as $hold)
                    <p>{{ $source }} · {{ __('reconciliation.reason.' . $hold->value) }}</p>
                @endforeach
            @endforeach
        @else
            <p>{{ __('reconciliation.no_dispute') }}</p>
        @endif
        @if ($decision->requiredReferenceChanged())
            <p>{{ __('reconciliation.outcomes.required_reference_changed') }}</p>
        @endif
        <p>{{ __('reconciliation.historical_decision') }}</p>
        <details style="margin-block-start:0.75rem">
            <summary class="cursor-pointer">{{ __('reconciliation.provenance') }}</summary>
            @include('filament.customer.reconciliation.policy')
            <p>{{ __('reconciliation.match_provenance', ['left' => $decision->leftCheckedCutoff, 'right' => $decision->rightCheckedCutoff, 'revision' => $decision->openedRevision]) }}</p>
        </details>
    </x-filament::section>
</x-filament-panels::page>
