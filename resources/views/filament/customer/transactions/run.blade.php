@php
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Transactions\NormalizationActions as Actions;
    use App\Filament\Customer\Transactions\TransactionDisplay as Display;
@endphp
<x-filament-panels::page>
    @include('filament.customer.transactions.normalization-status', ['fromImport' => false])

    <x-filament::section :heading="__('transactions.run_details')">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));gap:1rem">
            <div><dt>{{ __('Data source') }}</dt><dd><bdi>{{ $run->sourceName }}</bdi></dd></div>
            <div><dt>{{ __('transactions.prepared_import') }}</dt><dd><x-filament::link :href="Actions::importUrl($run->batchId)"><bdi>{{ $run->importName }} · #{{ $run->batchId }}</bdi></x-filament::link></dd></div>
            <div><dt>{{ __('transactions.confirmed_validation') }}</dt><dd><x-filament::link :href="Actions::importUrl($run->batchId, $run->validationId)"><bdi>#{{ $run->validationId }}</bdi> · {{ __('Revision :revision', ['revision' => $run->validationRevision]) }}</x-filament::link></dd></div>
            <div><dt>{{ __('transactions.identity_mode') }}</dt><dd>{{ Display::identity($run->mode) }}</dd></div>
            <div><dt>{{ __('transactions.source_sequence') }}</dt><dd>{{ $run->sourceSequence }}</dd></div>
            <div><dt>{{ __('transactions.requested_by') }}</dt><dd>{{ __('transactions.member_id', ['id' => $run->requestedBy]) }}</dd></div>
            @if ($run->attestedBy !== null)
                <div><dt>{{ __('transactions.attested_by') }}</dt><dd>{{ __('transactions.member_id', ['id' => $run->attestedBy]) }} · <bdi>{{ $run->attestedAt?->format('Y-m-d H:i T') }}</bdi></dd></div>
            @endif
            @if ($run->publishedAt !== null)
                <div><dt>{{ __('transactions.published_by') }}</dt><dd>{{ __('transactions.normalization_worker') }}</dd></div>
            @endif
        </dl>
        <p style="margin-top:0.75rem">{{ __('transactions.run_versions', ['contract' => $run->contractVersion, 'parser' => $run->parserVersion, 'parse' => $run->parseRevision, 'evaluator' => $run->evaluatorVersion, 'mapping' => $run->mappingVersion ?? __('transactions.inline_mapping'), 'normalizer' => $run->normalizerVersion, 'catalog' => $run->catalogVersion]) }}</p>
    </x-filament::section>
    @if ($run->publishedAt !== null && ($run->publishedCounts['materialized_count'] + $run->publishedCounts['observed_count']) > 0)
        <div><x-filament::link :href="FinancialTransactionResource::getUrl('index', ['filters' => ['import' => ['id' => $run->batchId]]])">{{ __('transactions.open_import_transactions') }}</x-filament::link></div>
    @endif
    @if ($issues !== null)
        <x-filament::section id="published-issues" :heading="__('transactions.published_issues')">
            @include('filament.customer.transactions.observations', ['paginator' => $issues, 'isIssue' => true])
        </x-filament::section>
    @endif
</x-filament-panels::page>
