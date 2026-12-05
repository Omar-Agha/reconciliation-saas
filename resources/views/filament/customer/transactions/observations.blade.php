@php
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Transactions\NormalizationActions as Actions;
@endphp
@if ($paginator->isEmpty())
    <p>{{ __($isIssue ? 'transactions.no_issues' : 'transactions.no_observations') }}</p>
@else
    <ul role="list" style="display:grid;gap:1rem">
        @foreach ($paginator as $row)
            <li wire:key="observation-{{ $row->observation_id }}" style="display:grid;gap:0.35rem">
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem">
                    <x-filament::badge :color="$isIssue ? 'warning' : 'gray'">{{ __('transactions.outcome.'.$row->outcome) }}</x-filament::badge>
                    <span>{{ __('transactions.observation_id', ['id' => $row->observation_id]) }}</span>
                    <span><bdi>{{ $row->source_name }}</bdi></span>
                    <x-filament::link :href="Actions::importUrl($row->import_batch_id)">{{ __('transactions.import_number', ['id' => $row->import_batch_id]) }}</x-filament::link>
                    <span>{{ __('transactions.row_position', ['position' => $row->source_position]) }}</span>
                </div>
                @if ($isIssue)
                    <p>
                        @foreach (json_decode($row->safe_reason_codes, true, flags: JSON_THROW_ON_ERROR) as $code)
                            {{ __('transactions.issue.'.$code) }} (<code><bdi>{{ $code }}</bdi></code>)@unless($loop->last) · @endunless
                        @endforeach
                    </p>
                    @if ($row->related_transaction_id !== null)
                        <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $row->related_transaction_id])">{{ __('transactions.numbered_transaction', ['id' => $row->related_transaction_id]) }}</x-filament::link>
                    @endif
                @endif
                <p>{{ __('transactions.observation_versions', ['parser' => $row->parser_version, 'parse' => $row->parsing_revision, 'validation' => $row->import_validation_id, 'evaluator' => $row->validator_version, 'mapping' => $row->mapping_version_id ?? __('transactions.inline_mapping'), 'normalizer' => $row->normalizer_version, 'catalog' => $row->catalog_version]) }}</p>
                @if ($original)
                    <div><x-filament::link :href="Actions::sourceEvidenceUrl($row->import_batch_id)">{{ __('transactions.inspect_evidence') }}</x-filament::link></div>
                @endif
            </li>
        @endforeach
    </ul>
@endif
@if ($paginator->previousPageUrl() || $paginator->nextPageUrl())
    <nav aria-label="{{ __($isIssue ? 'transactions.issue_pages' : 'transactions.lineage_pages') }}" style="display:flex;gap:0.75rem;margin-top:1rem">
        @if ($paginator->previousPageUrl())
            <x-filament::button tag="a" color="gray" :href="$paginator->previousPageUrl()">{{ __('transactions.previous') }}</x-filament::button>
        @endif
        @if ($paginator->nextPageUrl())
            <x-filament::button tag="a" color="gray" :href="$paginator->nextPageUrl()">{{ __('transactions.next') }}</x-filament::button>
        @endif
    </nav>
@endif
