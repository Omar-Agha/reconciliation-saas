@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Modules\Ingestion\Enums\ValidationDiagnostic;
    $summary = $validation->summary;
@endphp
<x-filament-panels::page>
    <div style="display:grid;gap:1.5rem">
        <x-filament::section :heading="__('Revision :revision', ['revision' => $validation->revision])">
            <div style="display:flex;flex-wrap:wrap;gap:0.65rem;align-items:center">
                <x-filament::badge>{{ Display::outcome($validation->status) }}</x-filament::badge>
                <span>{{ Display::mappingName($validation) }}</span>
                <span>{{ ($validation->completed_at ?? $validation->created_at)->format('Y-m-d H:i T') }}</span>
                <span>{{ $validation->id === $batch->current_validation_id ? __('Current validation') : __('Historical validation') }}</span>
                <x-filament::link :href="ImportBatchResource::getUrl('view', ['record' => $batch])">{{ __('Return to import') }}</x-filament::link>
            </div>
            @if ($summary)
                <dl style="margin-top:1rem;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:1rem">
                    @foreach (['inspected' => __('Inspected rows'), 'valid' => __('Valid rows'), 'invalid' => __('Invalid rows'), 'blocking_errors' => __('Blocking errors'), 'warnings' => __('Warnings')] as $key => $label)
                        <div><dt>{{ $label }}</dt><dd>{{ number_format($summary[$key]) }}</dd></div>
                    @endforeach
                </dl>
                @if ($summary['batch_code'])
                    <p style="margin-top:0.75rem">{{ ValidationDiagnostic::from($summary['batch_code'])->message() }}</p>
                @endif
            @else
                <p style="margin-top:0.75rem">{{ __('This revision has no completed validation result.') }}</p>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('Pinned mapping and interpretation')" collapsible>
            @php($configuration = $validation->inline_mapping ?? $validation->mappingVersion?->configuration)
            <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr));gap:0.75rem">
                @foreach ($configuration['bindings'] ?? [] as $field => $position)
                    <div><dt>{{ $fields[$field] ?? $field }}</dt><dd>{{ __('Column :position', ['position' => $position]) }}</dd></div>
                @endforeach
                @foreach (Display::settings($validation->effective_settings) as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        </x-filament::section>

        @if ($summary)
            <x-filament::section :heading="__('Row diagnostics')">
                <p>{{ __(':total total issues across the validation. Details were retained for :rows rows.', [
                    'total' => number_format($summary['blocking_errors'] + $summary['warnings']), 'rows' => number_format($summary['retained_rows']),
                ]) }}</p>
                @if ($summary['details_truncated'])
                    <p role="status" style="margin-top:0.5rem"><strong>{{ __('Additional diagnostic details were omitted. The totals include every issue.') }}</strong></p>
                @endif
                @if ($summary['blocking_errors'])
                    <p style="margin-top:0.5rem">{{ __('Correct the mapping or upload corrected source values, then run a new validation. All blocking errors must be resolved before confirmation.') }}</p>
                @endif
                <form method="get" style="margin:1rem 0;display:flex;flex-wrap:wrap;align-items:end;gap:0.85rem">
                    @foreach (['severity' => [__('Severity'), $severities], 'field' => [__('Field'), $fields], 'code' => [__('Error code'), array_combine(array_keys($codes), array_keys($codes))]] as $key => [$label, $options])
                        <label>{{ $label }}
                            <x-filament::input.wrapper>
                                <x-filament::input.select :name="$key">
                                    <option value="">{{ __('All') }}</option>
                                    @foreach ($options as $option => $description)
                                        <option value="{{ $option }}" @selected(($filters[$key] ?? null) === $option)>{{ $description }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                    @endforeach
                    <x-filament::button type="submit" color="gray">{{ __('Filter') }}</x-filament::button>
                </form>
                @forelse ($diagnostics as $row)
                    <div style="padding:0.65rem 0">
                        <strong>{{ __('Source row :position', ['position' => $row['source_position']]) }}</strong>
                        @foreach ($row['issues'] as $issue)
                            <p style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem;margin-top:0.4rem">
                                <x-filament::badge :color="$issue['severity'] === 'error' ? 'danger' : 'warning'">{{ $severities[$issue['severity']] }}</x-filament::badge>
                                @if ($issue['field'])<span>{{ $fields[$issue['field']] ?? $issue['field'] }}</span>@endif
                                @if ($issue['column'])<span>{{ __('Column :position', ['position' => $issue['column']]) }}</span>@endif
                                <code>{{ $issue['code'] }}</code>
                                <span>{{ $issue['message'] }}</span>
                            </p>
                        @endforeach
                    </div>
                @empty
                    <p>{{ __('No retained diagnostics match these filters.') }}</p>
                @endforelse
                @include('filament.customer.ingestion.pager', ['paginator' => $diagnostics, 'label' => __('Diagnostic pages')])
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
