@php
    use App\Filament\Customer\Transactions\NormalizationActions as Actions;
    use App\Filament\Customer\Transactions\TransactionDisplay as Display;
    use App\Modules\Transactions\Enums\TransactionIdentityMode;
@endphp
<div style="display:grid;gap:0.75rem">
    <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem">
        <div><dt>{{ __('Data source') }}</dt><dd><bdi>{{ $admission->source->sourceName }}</bdi></dd></div>
        <div><dt>{{ __('transactions.prepared_import') }}</dt><dd style="overflow-wrap:anywhere"><bdi>{{ $admission->importName }} · #{{ $admission->pin->batchId }}</bdi></dd></div>
        <div><dt>{{ __('transactions.confirmed_validation') }}</dt><dd><x-filament::link :href="Actions::importUrl($admission->pin->batchId, $admission->pin->validationId)" target="_blank"><bdi>#{{ $admission->pin->validationId }}</bdi></x-filament::link></dd></div>
        <div><dt>{{ __('transactions.verified_rows') }}</dt><dd>{{ $admission->rowCount }}</dd></div>
        <div><dt>{{ __('transactions.identity_mode') }}</dt><dd>{{ Display::identity($admission->source->mode) }}</dd></div>
    </dl>
    @if ($admission->source->mode === TransactionIdentityMode::StableExternal)
        <p>{{ __('transactions.stable_admission', ['position' => $admission->stablePosition]) }}</p>
        <p>{{ __('transactions.stable_limits') }}</p>
    @else
        <p>{{ __('transactions.row_explanation') }}</p>
    @endif
    <p>{{ __('transactions.admission_limits') }}</p>
</div>
