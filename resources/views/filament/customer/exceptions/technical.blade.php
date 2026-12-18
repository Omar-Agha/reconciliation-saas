@php
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
@endphp
<x-filament::section :heading="__('exceptions.technical')" collapsible collapsed compact>
    <div style="display:grid;gap:0.5rem">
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
    </div>
</x-filament::section>
