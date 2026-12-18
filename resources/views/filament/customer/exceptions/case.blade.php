@php
    use App\Filament\Customer\Exceptions\InvestigationDisplay;
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Reconciliation\FindingDetails;
    use App\Filament\Customer\Resources\ExceptionCaseResource;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    use App\Modules\Reconciliation\Financial\FinancialStage;
    $caseUrl = fn (array $params = []) => ExceptionCaseResource::getUrl('view', ['record' => $case] + $params);
    $sourceLabel = function (bool $onLeft) use ($leftName, $rightName, $run) {
        $name = $onLeft ? $leftName : $rightName;
        $role = ($onLeft ? $run->left['role'] : $run->right['role'])->label();

        return $name === $role ? $name : $name.' — '.$role;
    };
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('exceptions.investigation')">
        <div style="display:grid;gap:1rem;overflow-wrap:anywhere">
            <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:1rem">
                <div><dt>{{ __('exceptions.status') }}</dt>
                    <dd><x-filament::badge :color="InvestigationDisplay::color($case->status)">{{ __('exceptions.statuses.'.$case->status->value) }}</x-filament::badge></dd>
                </div>
                <div><dt>{{ __('exceptions.classification') }}</dt><dd><strong>{{ InvestigationDisplay::classification($case->classification?->value) }}</strong></dd></div>
                <div><dt>{{ __('exceptions.assignee') }}</dt><dd><strong><bdi>{{ InvestigationDisplay::assignee($case) }}</bdi></strong></dd></div>
                <div><dt>{{ __('reconciliation.purpose') }}</dt><dd><strong>{{ __('reconciliation.purposes.'.$case->purpose_code) }}</strong></dd></div>
            </dl>
            @if ($resolution)
                <div style="border-inline-start:3px solid currentColor;padding-inline-start:1rem">
                    @if ($reopened)
                        <strong>{{ __('exceptions.events.reopen') }} · {{ __('exceptions.reasons.'.$reopened->reason_code) }}</strong>
                        <p dir="auto" style="white-space:pre-wrap">{{ $reopened->explanation }}</p>
                    @endif
                    <strong>{{ __($reopened ? 'exceptions.previous' : 'exceptions.disposition') }} · {{ __('exceptions.reasons.'.$resolution->reason_code) }}</strong>
                    <p dir="auto" style="white-space:pre-wrap">{{ $resolution->explanation }}</p>
                    @if ($resolution->decision_id)
                        <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $resolution->decision_id])">{{ __('reconciliation.match_number', ['id' => $resolution->decision_id]) }}</x-filament::link>
                        {{ __('exceptions.checked_revision', ['revision' => $resolution->checked_revision]) }}
                    @endif
                </div>
            @endif
            <p>{{ __('exceptions.administrative_help') }}</p>
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.evidence').' · '.__('exceptions.occurrence', ['id' => $selectedEvidence->id, 'run' => $run->id])">
        <div style="display:grid;gap:1rem;overflow-wrap:anywhere">
            <nav aria-label="{{ __('exceptions.evidence') }}" style="display:flex;flex-wrap:wrap;gap:1rem">
                <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $run->id])">{{ __('reconciliation.run_number', ['id' => $run->id]) }}</x-filament::link>
                @if ($run->financialStage === FinancialStage::Completed)
                    <x-filament::link :href="ReconciliationRunResource::getUrl('summary', ['record' => $run->id])">{{ __('reconciliation.report') }}</x-filament::link>
                @else
                    <span>{{ __('exceptions.report_unpublished') }}</span>
                @endif
                @if ($finding)
                    <x-filament::link :href="ReconciliationRunResource::getUrl('findings', ['record' => $run->id, 'side' => $inputs[$selectedEvidence->anchor_id]->side->value, 'finding' => $selectedEvidence->anchor_id])">{{ __('exceptions.view_finding') }}</x-filament::link>
                @elseif ($decision)
                    <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $decision->id])">{{ __('reconciliation.match_number', ['id' => $decision->id]) }}</x-filament::link>
                @endif
            </nav>
            <div style="display:flex;flex-wrap:wrap;gap:0.6rem;align-items:center">
                <strong>{{ __('exceptions.historical_outcome') }}</strong>
                <x-filament::badge :color="Display::outcomeColor($finding?->outcome ?? 'accepted')">
                    {{ $finding ? __('reconciliation.outcomes.'.$finding->outcome) : __('reconciliation.accepted_status') }}
                </x-filament::badge>
                @if ($decision)
                    <strong>{{ __('exceptions.automated') }}</strong>
                    <x-filament::badge :color="$currentStatus === 'disputed' ? 'warning' : 'gray'">{{ __('reconciliation.evidence_status.'.$currentStatus) }}</x-filament::badge>
                @endif
            </div>
            @if ($finding)
                @php($details = new FindingDetails($finding))
                @foreach ($details->messages as $message)
                    <p>{{ __('reconciliation.'.$message) }}</p>
                @endforeach
            @elseif (isset($claims[$decision->left], $claims[$decision->right]) && $claims[$decision->left] === $decision->id && $claims[$decision->right] === $decision->id)
                <p>{{ __('exceptions.in_effect') }}</p>
            @endif
            @if ($finding?->delta_minor !== null)
                <div style="border-inline-start:3px solid currentColor;padding-inline-start:1rem">
                    {{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}
                    <strong style="display:block;font-size:1.75rem"><bdi dir="ltr">{{ Display::amount((string) $finding->delta_minor, $finding->currency_scale, $finding->currency_code) }}</bdi></strong>
                </div>
            @endif
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem">
                @foreach ($inputs as $input)
                    @php($leftSide = $input->side->value === 'left')
                    <x-filament::section compact :heading="$sourceLabel($leftSide)">
                        <div style="display:grid;gap:0.4rem">
                            <strong style="font-size:1.4rem"><bdi dir="ltr">{{ Display::amount($input->money['minor_units'], $input->money['scale'], $input->money['currency']) }}</bdi></strong>
                            <div>{{ __('reconciliation.date') }} · <bdi>{{ $input->civilDate }}</bdi></div>
                            <div>{{ __('reconciliation.reference') }} · <bdi>{{ $input->reference ?? __($input->referenceAmbiguous ? 'transactions.ambiguous' : 'transactions.missing') }}</bdi></div>
                            <div>{{ __('reconciliation.transaction') }} · <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $input->transactionId])">
                                <bdi>{{ $externalIds[$input->transactionId] ?? __('transactions.numbered_transaction', ['id' => $input->transactionId]) }}</bdi>
                            </x-filament::link></div>
                            @foreach ($input->ineligibility as $reason)
                                <div>{{ __('reconciliation.reason.'.$reason->value) }}</div>
                            @endforeach
                            @foreach (['current_allocation' => $claims, 'captured_allocation' => $capturedClaims] as $label => $allocations)
                                <div>{{ __('exceptions.'.$label) }} ·
                                    @if (isset($allocations[$input->transactionId]))
                                        <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $allocations[$input->transactionId]])">{{ __('reconciliation.match_number', ['id' => $allocations[$input->transactionId]]) }}</x-filament::link>
                                    @else
                                        {{ __('exceptions.unallocated') }}
                                    @endif
                                </div>
                            @endforeach
                            <div>{{ __('exceptions.current_eligibility') }} ·
                                @forelse ($eligibility[$input->transactionId] ?? [] as $reason)
                                    <span>{{ __('reconciliation.reason.'.$reason->value) }}</span>
                                @empty
                                    {{ __($eligibility[$input->transactionId] === null ? 'exceptions.evidence_unavailable' : 'exceptions.no_current_hold') }}
                                @endforelse
                            </div>
                        </div>
                    </x-filament::section>
                @endforeach
                @if ($finding?->outcome === 'unmatched')
                    <x-filament::section compact :heading="$sourceLabel(! $leftSide)">
                        <strong>{{ __('reconciliation.no_established_counterpart') }}</strong>
                        <p>{{ __('exceptions.missing_help') }}</p>
                    </x-filament::section>
                @endif
            </div>
            @if ($finding && (in_array($finding->outcome, ['ambiguous', 'search_incomplete'], true) || $candidates))
                <div>
                    <strong>{{ __('reconciliation.candidate_details') }}</strong>
                    <p>{{ __('exceptions.candidate_help') }}</p>
                    @include('filament.customer.reconciliation.candidate-sample', ['evidence' => $candidates])
                </div>
            @endif
            @if ($checked || $decision)
                @include('filament.customer.exceptions.technical')
            @endif
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.occurrences')">
        <ul>
            @foreach ($occurrences as $item)
                <li style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem 1rem;padding-block:0.6rem;border-block-end:1px solid color-mix(in srgb,currentColor 14%,transparent)">
                    <div style="flex:1 1 14rem">
                        <strong>{{ __('exceptions.occurrence', ['id' => $item->id, 'run' => $item->run_id]) }}</strong>
                        <div>{{ $item->match_id ? __('reconciliation.match_number', ['id' => $item->match_id]) : InvestigationDisplay::subject($item->outcome) }}</div>
                    </div>
                    <div style="flex:1 1 12rem">
                        <bdi>{{ InvestigationDisplay::amount($item) }}</bdi>
                        <div><bdi>{{ InvestigationDisplay::time($item->observed_at) }}</bdi></div>
                    </div>
                    @if ($item->id === $selectedEvidence->id)
                        <x-filament::badge color="info" aria-current="true">{{ __('exceptions.selected') }}</x-filament::badge>
                    @else
                        <x-filament::link :href="$caseUrl(['occurrence' => $item->id])">{{ __('exceptions.view_evidence') }}</x-filament::link>
                    @endif
                </li>
            @endforeach
        </ul>
        @include('filament.customer.exceptions.pagination', ['page' => $occurrences])
    </x-filament::section>
    @include('filament.customer.exceptions.activity')
    <x-filament::section :heading="__('exceptions.related')">
        @forelse ($related as $other)
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center;padding-block:0.5rem">
                <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $other])">{{ __('exceptions.number', ['id' => $other->id]) }} · {{ InvestigationDisplay::subject($other->outcome) }}</x-filament::link>
                <x-filament::badge :color="InvestigationDisplay::color($other->status)">{{ __('exceptions.statuses.'.$other->status->value) }}</x-filament::badge>
                <bdi>{{ InvestigationDisplay::assignee($other) }}</bdi>
            </div>
        @empty
            <p>{{ __('exceptions.no_related') }}</p>
        @endforelse
        @include('filament.customer.exceptions.pagination', ['page' => $related])
    </x-filament::section>
</x-filament-panels::page>
