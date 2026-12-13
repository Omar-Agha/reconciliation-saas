<div>
    <x-filament::section :heading="__('transactions.source_identity')">
        <p><x-filament::badge :color="$identity->mode ? 'success' : 'gray'">
            {{ $identity->mode ? \App\Filament\Customer\Transactions\TransactionDisplay::identity($identity->mode) : __('transactions.unconfigured') }}
        </x-filament::badge></p>
        @if ($identity->archived)
            <p>{{ __('transactions.archived') }}</p>
        @endif
        @if ($identity->mode)
            <p>{{ __('transactions.registered_provenance', ['actor' => $identity->approvedBy, 'date' => $identity->approvedAt?->format('Y-m-d H:i T'), 'version' => $identity->version]) }}</p>
            @if ($identity->basis)
                <dl>
                    @foreach (['namespace', 'identifier_meaning', 'lifetime'] as $field)
                        <dt>{{ __($field === 'namespace' ? 'transactions.issuer' : 'transactions.'.$field) }}</dt>
                        <dd style="overflow-wrap:anywhere"><bdi>{{ $field === 'lifetime' && $identity->basis[$field] === \App\Filament\Customer\Transactions\SourceIdentityAction::CONFIRMED_ASSURANCE ? __('transactions.confirmed_id_guarantees') : $identity->basis[$field] }}</bdi></dd>
                    @endforeach
                </dl>
            @endif
            <p>{{ __($identity->mode === \App\Modules\Transactions\Enums\TransactionIdentityMode::StableExternal ? 'transactions.stable_explanation' : 'transactions.row_explanation') }}</p>
        @elseif (! $identity->archived && ! $identity->canRegister)
            <p>{{ __('transactions.ask_admin') }}</p>
        @endif
        <p>{{ __('transactions.immutable') }}</p>
    </x-filament::section>
</div>
