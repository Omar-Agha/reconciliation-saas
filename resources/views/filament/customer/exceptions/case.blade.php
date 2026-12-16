@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ExceptionCaseResource;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    use App\Modules\Reconciliation\Financial\FinancialStage;
    $caseUrl = fn (array $params = []) => ExceptionCaseResource::getUrl('view', ['record' => $case] + $params);
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('exceptions.investigation')">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));gap:1rem">
            <div>{{ __('exceptions.status') }} <x-filament::badge>{{ __('exceptions.statuses.'.$case->status->value) }}</x-filament::badge></div>
            <div>{{ __('exceptions.assignee') }} <strong>{{ $case->getAttribute('assignee_name') ?? __($case->assignee_membership_id ? 'exceptions.needs_reassignment' : 'exceptions.unassigned') }}</strong></div>
            <div>{{ __('exceptions.classification') }} <strong>{{ $case->classification ? __('exceptions.classifications.'.$case->classification->value) : __('exceptions.unclassified') }}</strong></div>
        </div>
        @if ($resolution)
            <div style="margin-block-start:1rem;overflow-wrap:anywhere">
                <strong>{{ __('exceptions.reasons.'.$resolution->reason_code) }}</strong>
                <p dir="auto" style="white-space:pre-wrap">{{ $resolution->explanation }}</p>
                @if ($resolution->decision_id)
                    <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $resolution->decision_id])">{{ __('reconciliation.match_number', ['id' => $resolution->decision_id]) }}</x-filament::link>
                    <span>{{ __('exceptions.checked_revision', ['revision' => $resolution->checked_revision]) }}</span>
                @endif
            </div>
        @endif
        <p style="margin-block-start:0.75rem">{{ __('exceptions.administrative_help') }}</p>
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.evidence')">
        <div style="display:grid;gap:0.75rem">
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
            <div>
                <strong>{{ __('exceptions.historical_outcome') }}</strong>
                {{ $finding ? __('reconciliation.outcomes.'.$finding->outcome) : __('reconciliation.accepted_status') }}
                @if ($finding?->delta_minor !== null)
                    <bdi>{{ Display::amount((string) $finding->delta_minor, $finding->currency_scale, $finding->currency_code) }}</bdi>
                    <span>{{ __('exceptions.right_minus_left') }}</span>
                @endif
            </div>
            @if ($checked)
                <div>{{ __('exceptions.checked_revision', ['revision' => $checked->apply_checked_revision]) }}
                    · {{ __('exceptions.cutoffs', ['left' => $checked->apply_left_cutoff, 'right' => $checked->apply_right_cutoff]) }}</div>
                @foreach (json_decode($checked->apply_evidence, true, flags: JSON_THROW_ON_ERROR) as $side => $proof)
                    <div>
                        {{ __('exceptions.roles.'.$side) }}
                        @foreach (\App\Modules\Transactions\Enums\EligibilityReason::cases() as $reason)
                            @if ((($proof['hold_mask'] ?? 0) & \App\Modules\Reconciliation\Runs\CapturedInput::reasonBit($reason)) !== 0)
                                <span>{{ __('reconciliation.reason.'.$reason->value) }}</span>
                            @endif
                        @endforeach
                        <span>{{ __('exceptions.reference_states.'.($proof['reference_state'] ?? 'inconsistent')) }}</span>
                        @if ($proof['competing_match_id'] ?? null)
                            <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $proof['competing_match_id']])">{{ __('reconciliation.match_number', ['id' => $proof['competing_match_id']]) }}</x-filament::link>
                        @endif
                    </div>
                @endforeach
            @endif
            @if ($decision)
                <div>
                    <strong>{{ __('reconciliation.current_evidence_status') }}</strong>
                    <x-filament::badge :color="$currentStatus === 'disputed' ? 'warning' : 'gray'">{{ __('reconciliation.evidence_status.'.$currentStatus) }}</x-filament::badge>
                </div>
                <p>{{ __('exceptions.observed', ['date' => $selectedEvidence->observed_at]) }}
                    · {{ __('exceptions.cutoffs', ['left' => $selectedEvidence->left_cutoff, 'right' => $selectedEvidence->right_cutoff]) }}
                    · {{ __('exceptions.checked_revision', ['revision' => $selectedEvidence->allocation_revision]) }}</p>
                @foreach (json_decode($selectedEvidence->evidence, true, flags: JSON_THROW_ON_ERROR) as $side => $proof)
                    <p>{{ __('exceptions.roles.'.$side) }} · {{ __('exceptions.reference_states.'.$proof['reference_state']) }}
                        @foreach ($proof['holds'] as $reason)
                            · {{ __('reconciliation.reason.'.$reason) }}
                        @endforeach
                    </p>
                @endforeach
            @endif
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr));gap:1rem">
                @foreach ($inputs as $input)
                    <div style="overflow-wrap:anywhere;display:grid;gap:0.25rem">
                        <strong>{{ __('exceptions.roles.'.$input->side->value) }} · {{ ($input->side->value === 'left' ? $run->left['role'] : $run->right['role'])->label() }}</strong>
                        <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $input->transactionId])">
                            <bdi>{{ Display::amount($input->money['minor_units'], $input->money['scale'], $input->money['currency']) }}</bdi> · <bdi>{{ $input->civilDate }}</bdi>
                        </x-filament::link>
                        <div>{{ __('reconciliation.reference') }} <bdi>{{ $input->reference ?? __($input->referenceAmbiguous ? 'transactions.ambiguous' : 'transactions.missing') }}</bdi></div>
                        @foreach ($input->ineligibility as $reason)
                            <div>{{ __('reconciliation.reason.'.$reason->value) }}</div>
                        @endforeach
                        <div>{{ __('exceptions.current_eligibility') }}
                            @forelse ($eligibility[$input->transactionId] ?? [] as $reason)
                                <span>{{ __('reconciliation.reason.'.$reason->value) }}</span>
                            @empty
                                {{ __($eligibility[$input->transactionId] === null ? 'exceptions.evidence_unavailable' : 'exceptions.no_current_hold') }}
                            @endforelse
                        </div>
                        @foreach (['captured_allocation' => $capturedClaims, 'current_allocation' => $claims] as $label => $allocations)
                            <div>{{ __('exceptions.'.$label) }}
                                @if (isset($allocations[$input->transactionId]))
                                    <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $allocations[$input->transactionId]])">{{ __('reconciliation.match_number', ['id' => $allocations[$input->transactionId]]) }}</x-filament::link>
                                @else
                                    {{ __('exceptions.unallocated') }}
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.occurrences')">
        <ul style="display:grid;gap:0.5rem">
            @foreach ($occurrences as $item)
                <li><x-filament::link :href="$caseUrl(['occurrence' => $item->id])" :aria-current="$item->id === $selectedEvidence->id ? 'true' : null">
                    {{ __('exceptions.occurrence', ['id' => $item->id, 'run' => $item->run_id]) }}
                </x-filament::link></li>
            @endforeach
        </ul>
        @include('filament.customer.exceptions.pagination', ['page' => $occurrences])
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.activity')">
        <ol style="display:grid;gap:0.75rem">
            @foreach ($activities as $entry)
                @php $change = json_decode($entry->changes, true, flags: JSON_THROW_ON_ERROR); @endphp
                <li style="overflow-wrap:anywhere">
                    <strong>{{ __('exceptions.actions.'.$entry->action) }}</strong>
                    · {{ $entry->author }} · <bdi>{{ $entry->created_at }}</bdi>
                    @if ($entry->reason_code)
                        <div>{{ __('exceptions.reasons.'.$entry->reason_code) }}</div>
                    @endif
                    @if ($entry->action === 'classify')
                        <div>{{ __('exceptions.classifications.'.$change['after']['classification']) }}</div>
                    @elseif ($entry->action === 'assign')
                        <div>{{ $change['after']['assignee'] ? __('exceptions.member_number', ['id' => $change['after']['assignee']]) : __('exceptions.unassigned') }}</div>
                    @endif
                    @if ($entry->note || $entry->explanation)
                        <p dir="auto" style="white-space:pre-wrap">{{ $entry->note ?? $entry->explanation }}</p>
                    @endif
                    <x-filament::link :href="$caseUrl(['occurrence' => $entry->occurrence_id])">{{ __('exceptions.view_evidence') }}</x-filament::link>
                </li>
            @endforeach
        </ol>
        @include('filament.customer.exceptions.pagination', ['page' => $activities])
    </x-filament::section>
    <x-filament::section :heading="__('exceptions.related')">
        @forelse ($related as $other)
            <div><x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $other])">{{ __('exceptions.number', ['id' => $other->id]) }}</x-filament::link>
                · {{ __('exceptions.kinds.'.$other->kind) }} · {{ __('exceptions.statuses.'.$other->status->value) }}</div>
        @empty
            <p>{{ __('exceptions.no_related') }}</p>
        @endforelse
        @include('filament.customer.exceptions.pagination', ['page' => $related])
    </x-filament::section>
</x-filament-panels::page>
