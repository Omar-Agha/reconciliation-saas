@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    $calendar = new DateTimeZone('UTC');
    $days = (new DateTimeImmutable($left->civilDate, $calendar))->diff(new DateTimeImmutable($right->civilDate, $calendar))->format('%r%a');
    $allocated = Display::amount($decision->amountMinor, $decision->scale, $decision->currency);
@endphp
<x-filament-panels::page>
    @if ($mayReview)
        @include('filament.customer.exceptions.intake')
    @endif
    <x-filament::section :heading="__('reconciliation.accepted_decision')">
        <div style="display:grid;gap:0.75rem">
            <div><x-filament::badge color="success">{{ __('reconciliation.accepted_status') }}</x-filament::badge></div>
            <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,11rem),1fr));gap:0.75rem">
                <div><dt>{{ __('reconciliation.reconciled_amount') }}</dt><dd style="font-size:1.8rem"><strong><bdi>{{ $allocated }}</bdi></strong></dd></div>
                <div><dt>{{ __('reconciliation.reference') }}</dt><dd style="overflow-wrap:anywhere"><strong style="font-size:1.25rem"><bdi>{{ $left->reference }}</bdi></strong></dd></div>
                <div><dt>{{ __('reconciliation.purpose') }}</dt><dd>{{ __('reconciliation.purposes.'.$purpose) }}</dd></div>
                <div><dt>{{ __('reconciliation.match') }}</dt><dd><bdi>#{{ $decision->id }}</bdi></dd></div>
            </dl>
            <p>{{ __('reconciliation.automatic_decision_by', ['name' => $actorName, 'time' => $decisionTime]) }}</p>
            <nav aria-label="{{ __('reconciliation.run_navigation') }}" style="display:flex;flex-wrap:wrap;gap:1rem">
                <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $decision->runId])">{{ $configurationName }} · {{ __('reconciliation.run_number', ['id' => $decision->runId]) }} · {{ __('reconciliation.version_number', ['version' => $policy->number]) }}</x-filament::link>
                <x-filament::link :href="ReconciliationMatchResource::getUrl('index', ['run' => $decision->runId])">{{ __('reconciliation.run_matches') }}</x-filament::link>
            </nav>
        </div>
    </x-filament::section>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,17rem),1fr));gap:1rem">
        @include('filament.customer.reconciliation.participant', ['sourceName' => $leftName, 'input' => $left])
        @include('filament.customer.reconciliation.participant', ['sourceName' => $rightName, 'input' => $right])
    </div>
    <x-filament::section :heading="__('reconciliation.match_explanation')">
        <div style="display:grid;gap:0.75rem">
            <p>{{ __('reconciliation.proof_accepted') }}</p>
            <dl style="display:flex;flex-wrap:wrap;gap:0.5rem 1.5rem">
                <div><dt>{{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}</dt><dd><bdi>{{ Display::amount($decision->deltaMinor, $decision->scale, $decision->currency) }}</bdi></dd></div>
                <div><dt>{{ __('reconciliation.observed_delay') }}</dt><dd>{{ $days === '0' ? __('reconciliation.same_day') : trans_choice('reconciliation.observed_delay_days', (int) $days, ['count' => $days]) }}</dd></div>
            </dl>
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('reconciliation.current_evidence')">
        <div style="display:grid;gap:0.65rem">
            <div><x-filament::badge :color="$currentStatus === 'disputed' ? 'warning' : 'gray'">{{ __('reconciliation.evidence_status.'.$currentStatus) }}</x-filament::badge></div>
            @if ($decision->disputed())
                <p>{{ __('reconciliation.disputed') }}</p>
            @elseif ($currentStatus === 'clear')
                <p>{{ __('reconciliation.no_dispute') }}</p>
            @endif
            @foreach ([[$leftName, $decision->leftCurrent], [$rightName, $decision->rightCurrent]] as [$source, $current])
                <div>
                    <strong>{{ $source }}</strong>
                    <p>{{ __('reconciliation.current_reference.'.($current?->referenceState->value ?? 'unavailable')) }}</p>
                    @foreach ($current?->holds ?? [] as $hold)
                        <p>{{ __('reconciliation.reason.'.$hold->value) }}</p>
                    @endforeach
                </div>
            @endforeach
            @if ($decision->requiredReferenceChanged() && $currentStatus === 'disputed')
                <p>{{ __('reconciliation.outcomes.required_reference_changed') }}</p>
            @endif
            <p>{{ __('reconciliation.historical_decision') }}</p>
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('reconciliation.provenance')" collapsible collapsed>
        @include('filament.customer.reconciliation.policy')
        <p>{{ __('reconciliation.match_provenance', ['left' => $decision->leftCheckedCutoff, 'right' => $decision->rightCheckedCutoff, 'revision' => $decision->openedRevision]) }}</p>
    </x-filament::section>
</x-filament-panels::page>
