@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    use App\Modules\Reconciliation\Execution\ExecutionState;
    use App\Modules\Reconciliation\Runs\MatchingStage;
@endphp
<x-filament-panels::page>
    @if ($report)
        <x-filament::section :heading="__('reconciliation.completed_results')">
            <div style="display:grid;gap:1rem">
                @include('filament.customer.reconciliation.run-context')
                <nav aria-label="{{ __('reconciliation.run_navigation') }}" style="display:flex;gap:0.75rem;flex-wrap:wrap">
                    <x-filament::button tag="a" :href="ReconciliationRunResource::getUrl('findings', ['record' => $run->id])">{{ __('reconciliation.review_findings') }}</x-filament::button>
                    <x-filament::button tag="a" color="gray" :href="ReconciliationMatchResource::getUrl('index', $run->acceptedCount > 0 ? ['run' => $run->id] : [])">{{ __($run->acceptedCount > 0 ? 'reconciliation.matches' : 'reconciliation.all_matches') }}</x-filament::button>
                    <x-filament::button tag="a" color="gray" :href="ReconciliationRunResource::getUrl('summary', ['record' => $run->id])">{{ __('reconciliation.report') }}</x-filament::button>
                </nav>
                @include('filament.customer.reconciliation.financial-summary')
            </div>
        </x-filament::section>
        @include('filament.customer.reconciliation.financial-comparison')
    @else
        <x-filament::section compact>
            @include('filament.customer.reconciliation.run-context')
        </x-filament::section>
    @endif
    <div @if (in_array($status->state, [ExecutionState::Pending, ExecutionState::Processing], true)) wire:poll.5s @endif>
        <x-filament::section :heading="__('reconciliation.progress')" :collapsible="$report !== null" :collapsed="$report !== null">
            <div aria-live="polite" class="space-y-2">
                <div style="display:flex;align-items:center;gap:0.5rem">
                    @include('filament.customer.components.processing-indicator', ['mode' => match ($status->state) {
                        ExecutionState::Processing => 'active',
                        ExecutionState::Pending => $status->retryAt === null ? 'queued' : 'retry',
                        default => null,
                    }])
                    <x-filament::badge>{{ __('reconciliation.state.' . Display::state($status)) }}</x-filament::badge>
                </div>
                @if ($status->state === ExecutionState::Pending && $status->retryAt === null)
                    <p>{{ __('reconciliation.queued_help') }}</p>
                @endif
                @if ($status->state === ExecutionState::Processing && $status->processingStage !== null)
                    <p style="font-weight:600">{{ __('reconciliation.stages.' . $status->processingStage->value) }}</p>
                @endif
                @if ($status->retryAt !== null)
                    <p>{{ __('reconciliation.retry_at', ['time' => $status->retryAt->toDateTimeString()]) }}</p>
                @endif
                @if ($status->failure !== null && in_array($status->state, [ExecutionState::Failed, ExecutionState::Blocked], true))
                    <p>{{ __('reconciliation.failure.' . $status->failure->value) }}</p>
                    @if ($run->acceptedCount > 0)
                        <p>{{ __('reconciliation.partial_help', ['count' => $run->acceptedCount]) }}</p>
                    @endif
                @endif
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem;margin-block-start:1rem">
                @foreach ([[$leftName, $run->left, $run->searchedLeft, $run->evaluatedLeft, $run->reportedLeft], [$rightName, $run->right, $run->searchedRight, $run->evaluatedRight, $run->reportedRight]] as [$name, $side, $searched, $evaluated, $reported])
                    <div class="space-y-1">
                        <p style="font-weight:600">{{ $name }}</p>
                        <p dir="ltr" class="inline-block text-sm">{{ $side['from'] }} – {{ $side['through'] }}</p>
                        <p>{{ __('reconciliation.loaded', ['count' => $side['count']]) }}</p>
                        @if ($side['done'])
                            <p>{{ __('reconciliation.searched', ['count' => $searched, 'total' => $side['count']]) }}</p>
                            <p>{{ __('reconciliation.evaluated', ['count' => $evaluated, 'total' => $side['count']]) }}</p>
                            <p>{{ __('reconciliation.reported', ['count' => $reported, 'total' => $side['count']]) }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
            @if ($run->financialStage !== \App\Modules\Reconciliation\Financial\FinancialStage::AwaitingApply)
                <p style="margin-block-start:1rem">{{ __('reconciliation.applied_summary', ['proposals' => $run->acceptedCount + $run->withheldCount, 'matched' => $run->acceptedCount, 'withheld' => $run->withheldCount]) }}</p>
            @endif
            @if (! $report)
            <p>{{ $status->reportAvailable ? __('reconciliation.report_ready') : __('reconciliation.report_pending') }}</p>
            <div style="margin-block-start:1rem;display:flex;flex-wrap:wrap;gap:1rem">
                @if ($status->reportAvailable)
                    <x-filament::link :href="ReconciliationRunResource::getUrl('summary', ['record' => $run->id])">{{ __('reconciliation.report') }}</x-filament::link>
                @endif
                @if ($run->matchingStage === MatchingStage::Evaluated)
                    <x-filament::link :href="ReconciliationRunResource::getUrl('findings', ['record' => $run->id])">{{ __('reconciliation.findings') }}</x-filament::link>
                @endif
                @if ($run->acceptedCount > 0)
                    <x-filament::link :href="ReconciliationMatchResource::getUrl('index', ['run' => $run->id])">{{ __('reconciliation.matches') }}</x-filament::link>
                @endif
            </div>
            @endif
        </x-filament::section>
    </div>
    <x-filament::section :heading="__('reconciliation.policy_version')" collapsible collapsed>
        <x-filament::link :href="ReconciliationConfigurationResource::getUrl('view', ['record' => $run->configurationId])">{{ $configurationName }}</x-filament::link>
        <details style="margin-block-start:0.5rem">
            <summary class="cursor-pointer">{{ __('reconciliation.version_number', ['version' => $policyNumber]) }}</summary>
            @if ($policy)
                @include('filament.customer.reconciliation.policy')
            @endif
            <p class="mt-2 text-sm">{{ __('reconciliation.run_provenance', ['left' => $run->left['cutoff'], 'right' => $run->right['cutoff'], 'revision' => $run->allocationRevision, 'engine' => $run->engineVersion, 'projection' => $run->projectionEdition, 'limits' => $run->limitVersion]) }}</p>
        </details>
    </x-filament::section>
</x-filament-panels::page>
