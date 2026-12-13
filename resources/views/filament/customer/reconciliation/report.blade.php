@php
    use App\Filament\Customer\Resources\ReconciliationRunResource;
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('reconciliation.published_results')">
        <div style="display:grid;gap:1rem">
            @include('filament.customer.reconciliation.run-context')
            <nav aria-label="{{ __('reconciliation.run_navigation') }}" style="display:flex;flex-wrap:wrap;gap:1rem">
                <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $runId])">{{ __('reconciliation.run_overview') }}</x-filament::link>
                <x-filament::link :href="ReconciliationRunResource::getUrl('findings', ['record' => $runId])">{{ __('reconciliation.findings') }}</x-filament::link>
            </nav>
            <p>{{ __('reconciliation.historical_report') }}</p>
            @include('filament.customer.reconciliation.financial-summary')
        </div>
    </x-filament::section>
    @include('filament.customer.reconciliation.financial-comparison', ['fullBreakdown' => true])
    @if ($report->units !== [])
        <p>{{ __('reconciliation.unresolved_help') }}</p>
    @endif
</x-filament-panels::page>
