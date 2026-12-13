<x-filament-panels::page>
    <x-filament::section :heading="__('reconciliation.configuration')">
        <p>{{ __('reconciliation.purposes.' . $configuration->purpose->value) }} · {{ __('reconciliation.configuration_state.' . $configuration->status->value) }}</p>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem;margin-block-start:1rem">
            @foreach ([$configuration->left, $configuration->right] as $source)
                <div>
                    <dt class="text-sm text-gray-600 dark:text-gray-300">{{ $source['role']->label() }}</dt>
                    <dd style="font-weight:600">{{ $source['name'] }}</dd>
                    @if ($source['archived'] || ! $source['roleCompatible'])
                        <p class="text-sm">{{ __('reconciliation.source_unavailable') }}</p>
                    @endif
                    @if (isset($sourceModes[$source['id']]) && $sourceModes[$source['id']] === 'row_only')
                        <p class="text-sm">{{ __('reconciliation.row_only') }}</p>
                    @endif
                </div>
            @endforeach
        </dl>
        <p style="margin-block-start:1rem">{{ __('reconciliation.fixed_policy') }}</p>
        @if ($configuration->activePolicy === null)
            <p style="margin-block-start:0.5rem">{{ __('reconciliation.draft_help') }}</p>
        @elseif ($configuration->status === \App\Modules\Reconciliation\ConfigurationStatus::Archived)
            <p style="margin-block-start:0.5rem">{{ __('reconciliation.archived_help') }}</p>
        @endif
    </x-filament::section>
    <x-filament::section :heading="__('reconciliation.history')">
        @forelse ($versions as $version)
            <details class="border-b border-gray-200 py-3 dark:border-white/10">
                <summary class="cursor-pointer">
                    {{ __('reconciliation.version_number', ['version' => $version->number]) }}
                    · <bdi>{{ $version->publishedAt->toDateTimeString() }}</bdi>
                    @if ($configuration->activePolicy?->id === $version->id)
                        · {{ __('reconciliation.current_version') }}
                    @endif
                </summary>
                @include('filament.customer.reconciliation.policy', ['policy' => $version])
            </details>
        @empty
            <p>{{ __('reconciliation.no_policy') }}</p>
        @endforelse
        <div style="margin-block-start:1rem;display:flex;flex-wrap:wrap;gap:0.75rem">
            @if ($history > 0)
                <x-filament::link :href="request()->url()">{{ __('reconciliation.first_page') }}</x-filament::link>
            @endif
            @if ($next !== null)
                <x-filament::link :href="request()->fullUrlWithQuery(['history' => $next])">{{ __('reconciliation.next') }}</x-filament::link>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
