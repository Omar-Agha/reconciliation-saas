@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Ingestion\MappingInputs;
    use App\Modules\Transactions\Enums\TransactionIdentityMode;

    $labels = MappingInputs::fields();
    $columns = MappingInputs::columns($batch, true);
    $bind = $readiness['bindings'];
    $settings = $validation->effective_settings;
    $mappingFields = ['transaction_date', ...(($settings['amount_mode'] ?? null) === 'paired' ? ['debit', 'credit'] : ['amount']),
        'currency', 'direction', 'external_id', 'reference'];
    $directionFromAmount = match ($settings['amount_mode'] ?? null) {
        'signed' => __('ingestion.direction_from_sign'),
        'paired' => __('ingestion.direction_from_pair'),
        default => __('ingestion.mapping_unmapped'),
    };
@endphp
<div style="display:grid;gap:1rem">
    <div>
        <div style="font-size:1.125rem;overflow-wrap:anywhere"><strong>{{ $batch->original_filename }}</strong></div>
        <p>{{ $batch->dataSource?->name }}</p>
    </div>
    <x-filament::section :heading="__('ingestion.readiness_title')" compact>
        @include('filament.customer.ingestion.readiness')
    </x-filament::section>
    <x-filament::section :heading="__('ingestion.financial_mapping')" compact>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem">
            @foreach ($mappingFields as $field)
                <div>
                    <dt>{{ $labels[$field] }}</dt>
                    <dd><strong>{{ isset($bind[$field]) ? ($columns[$bind[$field]] ?? __('Column :position', ['position' => $bind[$field]])) : match ($field) {
                        'currency' => $settings['currency'] ?? __('ingestion.mapping_unmapped'),
                        'direction' => $directionFromAmount,
                        default => __('ingestion.mapping_unmapped'),
                    } }}</strong></dd>
                </div>
            @endforeach
            @foreach (Display::settings(\Illuminate\Support\Arr::only($settings, ['amount_mode', 'positive_direction', 'debit_code', 'credit_code', 'pair_policy'])) as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
            @if ($readiness['source']->mode === TransactionIdentityMode::StableExternal)
                <div><dt>{{ __('ingestion.stable_assertion') }}</dt><dd>{{ ($settings['stable_external_id'] ?? false) ? __('Yes') : __('No') }}</dd></div>
            @endif
        </dl>
    </x-filament::section>
    @if ($preview !== [])
        <x-filament::section :heading="__('ingestion.validated_sample')" compact>
            @include('filament.customer.ingestion.mapped-preview-table', [
                'rows' => $preview['rows'], 'fields' => $labels, 'showStatus' => true,
                'columns' => ['external_id', 'reference', 'transaction_date', 'amount', 'currency', 'direction'],
                'unmapped' => array_diff(['external_id', 'reference'], $preview['fields']),
            ])
        </x-filament::section>
    @endif
    <details>
        <summary style="cursor:pointer">{{ __('ingestion.preparation_technical') }}</summary>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem;margin-top:0.5rem">
            <div><dt>{{ __('Validation revision') }}</dt><dd>{{ $validation->revision }}</dd></div>
            <div><dt>{{ __('Mapping') }}</dt><dd>{{ Display::mappingName($validation) }}</dd></div>
            @foreach (Display::settings(\Illuminate\Support\Arr::only($settings, ['date_format', 'date_system', 'timezone', 'decimal_separator', 'grouping_separator'])) as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
    </details>
    <p><strong>{{ __('ingestion.preparation_freeze') }}</strong></p>
    @if ($revise)
        <div><x-filament::button color="gray" wire:click="replaceMountedAction('mapping')">{{ __('Revise mapping') }}</x-filament::button></div>
    @endif
</div>
