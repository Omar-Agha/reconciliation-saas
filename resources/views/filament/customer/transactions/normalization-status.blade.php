@php
    use App\Filament\Customer\Resources\DataSourceResource;
    use App\Filament\Customer\Transactions\NormalizationActions as Actions;
    use App\Modules\Transactions\Enums\CustomerNormalizationState as State;
@endphp
<div @if ($run?->poll) wire:poll.5s.visible @endif>
    <x-filament::section :heading="__('transactions.normalization')">
        @if ($run === null)
            <x-filament::badge color="gray">{{ __('transactions.not_started') }}</x-filament::badge>
            @if ($admission->rowCount !== null)
                <p>{{ __('transactions.verified_total', ['total' => $admission->rowCount]) }}</p>
            @endif
            @if ($admission->source->archived)
                <p>{{ __('transactions.archived_admission') }}</p>
            @elseif ($admission->source->mode === null)
                <p>{{ __('transactions.ask_admin') }}</p>
                @if ($admission->source->canRegister)
                    <x-filament::link :href="DataSourceResource::getUrl('view', ['record' => $admission->source->sourceId])">{{ __('transactions.configure_source') }}</x-filament::link>
                @endif
            @elseif ($admission->canStart)
                <p>{{ __('transactions.ready') }}</p>
            @else
                <p>{{ __('transactions.approval_required') }}</p>
            @endif
        @else
            <div style="display:grid;gap:0.75rem">
                <div role="status" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
                    @include('filament.customer.components.processing-indicator', ['mode' => match ($run->state) {
                        State::Processing => 'active', State::Waiting => 'queued', State::WaitingRetry, State::Blocked => 'retry', default => null,
                    }])
                    <x-filament::badge :color="$run->state->color()">{{ __('transactions.state.'.$run->state->value) }}</x-filament::badge>
                    <span>{{ __('transactions.progress', ['count' => $run->processedRows, 'total' => $run->expectedRows, 'percent' => $run->percentage()]) }}</span>
                </div>
                @if ($run->state === State::Processing)
                    <p>{{ __('transactions.active_normalization') }}</p>
                @elseif ($run->state === State::Waiting)
                    <p>{{ __('reconciliation.queued_help') }}</p>
                @endif
                <progress aria-label="{{ __('transactions.committed_progress') }}" max="{{ $run->expectedRows }}" value="{{ $run->processedRows }}" style="width:min(100%,26rem)"></progress>
                <dl>
                    <dt>{{ __('transactions.request_time') }}</dt><dd><bdi>{{ $run->requestedAt->format('Y-m-d H:i:s T') }}</bdi></dd>
                    @if ($run->publishedAt)
                        <dt>{{ __('transactions.publication_time') }}</dt><dd><bdi>{{ $run->publishedAt->format('Y-m-d H:i:s T') }}</bdi></dd>
                    @endif
                </dl>
                @if ($run->blockingId !== null)
                    <p>{{ __($run->poll ? 'transactions.blocked' : 'transactions.blocked_failed') }}
                        <x-filament::link :href="Actions::runUrl($run->blockingId)">{{ __('transactions.blocking_run', ['id' => $run->blockingId]) }}</x-filament::link>
                    </p>
                @endif
                @if ($run->failure)
                    <p>{{ __('transactions.failure.'.$run->failure->value) }}</p>
                @elseif ($run->publishedAt === null && $run->processedRows === $run->expectedRows)
                    <p>{{ __('transactions.finalizing') }}</p>
                @endif
                @if ($run->publishedAt === null)
                    <p>{{ __('transactions.unpublished') }}</p>
                    @if ($run->state === State::Blocked && ! $run->poll)
                        <div><x-filament::button color="gray" size="sm" wire:click="$refresh">{{ __('Refresh status') }}</x-filament::button></div>
                    @endif
                @endif
                @if ($fromImport)
                    <p><x-filament::link :href="Actions::runUrl($run->id)">{{ __('transactions.open_run') }}</x-filament::link></p>
                @endif
            </div>
        @endif
    </x-filament::section>
</div>
@if ($run?->publishedCounts !== null)
    <x-filament::section :heading="__('transactions.published_results')">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:1rem">
            @foreach ($run->publishedCounts as $key => $count)
                <div><dt>{{ __('transactions.'.$key) }}</dt><dd><strong>{{ $count }}</strong></dd><dd>{{ __('transactions.'.$key.'_meaning') }}</dd></div>
            @endforeach
            <div><dt>{{ __('transactions.processed_total') }}</dt><dd><strong>{{ $run->processedRows }}</strong></dd></div>
            @if ($run->fallbackCount !== null)
                <div><dt>{{ __('transactions.fallback_count') }}</dt><dd><strong>{{ $run->fallbackCount }}</strong></dd><dd>{{ __('transactions.fallback_count_meaning') }}</dd></div>
            @endif
        </dl>
    </x-filament::section>
@endif
