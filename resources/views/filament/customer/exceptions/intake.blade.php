@php
    use App\Filament\Customer\Exceptions\InvestigationDisplay;
    use App\Filament\Customer\Resources\ExceptionCaseResource;
    use App\Modules\Exceptions\CaseStatus;
    $attached = $reviewCase?->getAttribute('attached_id');
    $closed = $reviewCase?->status === CaseStatus::Resolved;
    $available = ! isset($decision) || ($decision->leftCurrent && $decision->rightCurrent && $decision->leftCurrentCutoff && $decision->rightCurrentCutoff);
@endphp
<x-filament::section :compact="true">
    <div style="display:grid;gap:0.65rem;overflow-wrap:anywhere">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.75rem">
            <strong>{{ __('exceptions.investigation') }}</strong>
            @if ($reviewCase)
                <x-filament::badge :color="InvestigationDisplay::color($reviewCase->status)">{{ __('exceptions.states.'.$reviewCase->status->value) }}</x-filament::badge>
                <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $reviewCase, 'occurrence' => $attached])">
                    {{ __('exceptions.view_case', ['id' => $reviewCase->id]) }}
                </x-filament::link>
                @if ($attached)
                    <span>{{ __('exceptions.attached') }}</span>
                @elseif ($available)
                    <span>{{ __('exceptions.unattached') }}</span>
                @endif
            @else
                <span>{{ __('exceptions.unopened') }}</span>
            @endif
        </div>
        @if ($reviewCase && ! $closed)
            <div>{{ __('exceptions.classification') }} · {{ InvestigationDisplay::classification($reviewCase->classification?->value) }}
                &nbsp; {{ __('exceptions.assignee') }} · <bdi>{{ InvestigationDisplay::assignee($reviewCase) }}</bdi></div>
            @isset($decision)
                <p>{{ __('exceptions.in_effect') }}</p>
            @endisset
        @endif
        @if ($closed)
            <p>{{ __('exceptions.closed_help') }}</p>
        @elseif (! $available)
            <p>{{ __('exceptions.evidence_unavailable') }}</p>
        @elseif (! $attached)
            <div>{{ $this->investigateAction->label($reviewCase ? __('exceptions.attach_to', ['id' => $reviewCase->id]) : __('exceptions.start_review')) }}</div>
        @endif
        @if ($relatedReviews !== [])
            <div style="display:flex;flex-wrap:wrap;gap:0.75rem">
                <span>{{ __('exceptions.related') }}</span>
                @foreach ($relatedReviews as $relatedReview)
                    <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $relatedReview])">
                        {{ __('exceptions.number', ['id' => $relatedReview->id]) }} · {{ InvestigationDisplay::subject($relatedReview->outcome) }}
                    </x-filament::link>
                @endforeach
            </div>
        @endif
    </div>
</x-filament::section>
