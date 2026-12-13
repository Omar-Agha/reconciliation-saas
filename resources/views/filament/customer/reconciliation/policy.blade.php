<div class="mt-3 space-y-2 text-sm">
    <p>{{ __('reconciliation.fixed_policy') }}</p>
    <p>
        {{ $policy->policy->maxForwardDays === 0 ? __('reconciliation.same_day') : __('reconciliation.days', ['count' => $policy->policy->maxForwardDays]) }}
        · {{ implode(' · ', array_map(fn ($pair) => __('reconciliation.direction.' . $pair), \App\Filament\Customer\Reconciliation\Display::directions($policy->policy))) }}
    </p>
    <p>{{ __('reconciliation.technical_policy', ['schema' => $policy->policy::SCHEMA_VERSION, 'strategy' => $policy->policy::STRATEGY_VERSION]) }}</p>
</div>
