@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Resources\DataSourceResource;
    use App\Filament\Customer\Transactions\TransactionDisplay;
    use App\Modules\Ingestion\Enums\ValidationStatus;

    $summary = $validation->summary;
    $sourceIdentity = $readiness['source'];
@endphp
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem">
    <div style="display:grid;align-content:start;gap:0.4rem">
        <h3><strong>{{ __('ingestion.readiness_validation') }}</strong></h3>
        <div><x-filament::badge :color="match ($validation->status) {
            ValidationStatus::Passed => ($summary['warnings'] ?? 0) > 0 ? 'warning' : 'success',
            ValidationStatus::Invalid, ValidationStatus::Failed => 'danger',
            default => 'gray',
        }" >{{ Display::outcome($validation->status) }}</x-filament::badge></div>
        @if ($summary)
            <dl style="display:grid;grid-template-columns:1fr auto;gap:0.25rem 0.75rem">
                @foreach (['valid' => 'Valid records', 'invalid' => 'Invalid records', 'blocking_errors' => 'Blocking errors', 'warnings' => 'ingestion.validation_warnings'] as $key => $label)
                    <dt>{{ __($label) }}</dt><dd>{{ number_format($summary[$key]) }}</dd>
                @endforeach
            </dl>
        @endif
    </div>
    <div style="display:grid;align-content:start;gap:0.4rem">
        <h3><strong>{{ __('ingestion.readiness_normalization') }}</strong></h3>
        @if ($sourceIdentity->mode)
            <div>{{ TransactionDisplay::identity($sourceIdentity->mode) }}</div>
        @endif
        @if ($readiness['normalization'])
            <div><x-filament::badge color="warning">{{ __('ingestion.readiness_normalization_blocked') }}</x-filament::badge></div>
            @foreach ($readiness['normalization'] as $message)
                <p>{{ __('ingestion.'.$message) }}</p>
            @endforeach
            @if ($sourceIdentity->canRegister)
                <x-filament::link :href="DataSourceResource::getUrl('view', ['record' => $sourceIdentity->sourceId])">{{ __('ingestion.configure_identity') }}</x-filament::link>
            @endif
        @else
            <div><x-filament::badge color="success">{{ __('ingestion.mapping_prerequisites_met') }}</x-filament::badge></div>
            <p>{{ __('ingestion.readiness_normalization_mapped') }}</p>
        @endif
    </div>
    <div style="display:grid;align-content:start;gap:0.4rem">
        <h3><strong>{{ __('ingestion.readiness_automatic') }}</strong></h3>
        @if ($readiness['automatic'])
            <div><x-filament::badge color="warning">{{ __('ingestion.readiness_matching_limited') }}</x-filament::badge></div>
            @foreach ($readiness['automatic'] as $message)
                <p>{{ __('ingestion.'.$message) }}</p>
            @endforeach
        @else
            <div><x-filament::badge color="success">{{ __('ingestion.mapping_prerequisites_met') }}</x-filament::badge></div>
            <p>{{ __('ingestion.readiness_reference_mapped') }}</p>
        @endif
    </div>
</div>
