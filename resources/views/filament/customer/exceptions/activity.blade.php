@php
    use App\Filament\Customer\Exceptions\InvestigationDisplay;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    $memberName = fn ($id) => $id === null ? __('exceptions.unassigned') : ($names[$id] ?? __('exceptions.former_member'));
@endphp
<x-filament::section :heading="__('exceptions.activity')">
    <ol style="display:grid;gap:1rem">
        @foreach ($activities as $entry)
            @php
                $before = $entry->change['before'];
                $after = $entry->change['after'];
                $event = $entry->action;
                if ($event === 'assign' && ! $after['assignee']) {
                    $event = 'remove';
                }
                if (in_array($entry->action, ['assign', 'classify'], true) && $before === $after) {
                    $event = 'unchanged';
                }
            @endphp
            <li style="display:grid;gap:0.3rem;overflow-wrap:anywhere;border-inline-start:3px solid color-mix(in srgb,currentColor 22%,transparent);padding-inline-start:1rem">
                <div style="display:flex;flex-wrap:wrap;align-items:baseline;gap:0.25rem 0.75rem">
                    <strong>{{ __('exceptions.events.'.$event) }}</strong>
                    <bdi>{{ $memberName($entry->membership_id) }}</bdi>
                    <small><bdi>{{ InvestigationDisplay::time($entry->created_at) }}</bdi></small>
                </div>
                @if ($entry->action === 'assign' || ($entry->action === 'reopen' && $before['assignee']))
                    <div>{{ __('exceptions.assignee') }} · <bdi>{{ $memberName($before['assignee']) }}</bdi> {{ app()->getLocale() === 'ar' ? '←' : '→' }} <bdi>{{ $memberName($after['assignee']) }}</bdi></div>
                @elseif ($entry->action === 'classify')
                    <div>{{ InvestigationDisplay::classification($before['classification']) }} {{ app()->getLocale() === 'ar' ? '←' : '→' }} {{ InvestigationDisplay::classification($after['classification']) }}</div>
                @endif
                @if (isset($before['status']) && $before['status'] !== $after['status'])
                    <div>{{ __('exceptions.statuses.'.$before['status']) }} {{ app()->getLocale() === 'ar' ? '←' : '→' }} {{ __('exceptions.statuses.'.$after['status']) }}</div>
                @endif
                @if (in_array($entry->action, ['resolve', 'reopen'], true))
                    <div>{{ __('exceptions.reasons.'.$entry->reason_code) }}</div>
                @endif
                @if ($entry->decision_id)
                    <div>
                        <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $entry->decision_id])">{{ __('reconciliation.match_number', ['id' => $entry->decision_id]) }}</x-filament::link>
                        {{ __('exceptions.checked_revision', ['revision' => $entry->checked_revision]) }}
                    </div>
                @endif
                @if ($entry->note !== null || $entry->explanation !== null)
                    <p dir="auto" style="white-space:pre-wrap">{{ $entry->note ?? $entry->explanation }}</p>
                @endif
                <div><x-filament::link :href="$caseUrl(['occurrence' => $entry->occurrence_id])">{{ __('exceptions.view_occurrence', ['id' => $entry->occurrence_id]) }}</x-filament::link></div>
            </li>
        @endforeach
    </ol>
    @include('filament.customer.exceptions.pagination', ['page' => $activities])
</x-filament::section>
