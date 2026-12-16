@php
    use App\Filament\Customer\Resources\ExceptionCaseResource;
    use App\Modules\Exceptions\CaseStatus;
@endphp
<div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.75rem">
    @if ($reviewCase)
        <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $reviewCase])">
            {{ __($reviewCase->status === CaseStatus::Resolved ? 'exceptions.previously_resolved' : 'exceptions.continue') }}
        </x-filament::link>
    @endif
    @if ($reviewCase?->status !== CaseStatus::Resolved)
        {{ $this->investigateAction->label(__($reviewCase ? 'exceptions.attach_evidence' : 'exceptions.start_review')) }}
    @endif
</div>

@if ($relatedReviews !== [])
    <div style="display:flex;flex-wrap:wrap;gap:0.75rem">
        <span>{{ __('exceptions.related') }}</span>
        @foreach ($relatedReviews as $relatedReview)
            <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $relatedReview])">
                {{ __('exceptions.number', ['id' => $relatedReview->id]) }}
            </x-filament::link>
        @endforeach
    </div>
@endif
