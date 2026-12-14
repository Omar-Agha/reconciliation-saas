@php
    use App\Filament\Customer\Transactions\NormalizationActions as Actions;
    use App\Filament\Customer\Transactions\TransactionDisplay as Display;
    use App\Modules\Transactions\Enums\TransactionIdentityMode;
    $stable = $admission->source->mode === TransactionIdentityMode::StableExternal;
@endphp
<div style="display:grid;gap:1rem">
    <x-filament::section :heading="$admission->importName" compact>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem">
            <div><dt>{{ __('Data source') }}</dt><dd><strong><bdi>{{ $admission->source->sourceName }}</bdi></strong></dd></div>
            <div><dt>{{ __('transactions.verified_rows') }}</dt><dd><strong>{{ number_format($admission->rowCount) }}</strong></dd></div>
            <div><dt>{{ __('transactions.identity_mode') }}</dt><dd><strong>{{ Display::identity($admission->source->mode) }}</strong></dd></div>
            @if ($stable)
                <div>
                    <dt>{{ $admission->source->basis['identifier_meaning'] ?? __('transactions.external_id') }}</dt>
                    <dd><bdi>{{ __('Column :position', ['position' => $admission->stablePosition]) }}@if ($identifierColumn) · {{ $identifierColumn }}@endif</bdi></dd>
                </div>
            @endif
        </dl>
    </x-filament::section>
    @if ($stable)
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:1rem">
            @foreach (['new', 'existing', 'conflicts'] as $outcome)
                <div><dt><strong>{{ __('transactions.review_'.$outcome) }}</strong></dt><dd>{{ __('transactions.review_'.$outcome.'_help') }}</dd></div>
            @endforeach
        </dl>
        <p>{{ __('transactions.review_missing_id') }}</p>
    @else
        <p>{{ __('transactions.row_explanation') }}</p>
    @endif
    <div>
        <x-filament::badge :color="$referenceMapped && $stable ? 'success' : 'warning'">
            {{ __($referenceMapped ? ($stable ? 'transactions.review_reference_mapped' : 'ingestion.readiness_matching_limited') : 'transactions.review_reference_missing') }}
        </x-filament::badge>
        <p style="margin-block-start:0.4rem">{{ __($stable ? ($referenceMapped ? 'ingestion.readiness_reference_mapped' : 'transactions.review_missing_reference_help') : 'ingestion.readiness_row_matching') }}</p>
    </div>
    <p><strong>{{ __('transactions.review_cannot_cancel') }}</strong> {{ __('transactions.review_pinned_input') }}</p>
    <details>
        <summary style="cursor:pointer">{{ __('ingestion.preparation_technical') }}</summary>
        <dl style="display:grid;gap:0.4rem;margin-block-start:0.5rem">
            <div><dt>{{ __('transactions.prepared_import') }}</dt><dd><x-filament::link :href="Actions::importUrl($admission->pin->batchId)" target="_blank">#{{ $admission->pin->batchId }}</x-filament::link></dd></div>
            <div><dt>{{ __('transactions.confirmed_validation') }}</dt><dd><x-filament::link :href="Actions::importUrl($admission->pin->batchId, $admission->pin->validationId)" target="_blank">{{ __('Revision :revision', ['revision' => $validationRevision]) }}</x-filament::link></dd></div>
            <div><dt>{{ __('transactions.review_contracts') }}</dt><dd>{{ __('transactions.review_contract_versions', ['contract' => $admission->source->version, 'publication' => $admission->pin->parsingRevision, 'evaluator' => $admission->pin->evaluatorVersion]) }}</dd></div>
        </dl>
    </details>
</div>
