@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Ingestion\MappingInputs;
    use App\Filament\Customer\Resources\ImportBatchResource;
    use App\Modules\Ingestion\Enums\ValidationDiagnostic;
    $fields = MappingInputs::fields();
@endphp
<div style="display:grid;gap:0.75rem;margin-top:1rem">
    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.75rem">
        <x-filament::badge color="danger">{{ __('ingestion.blocking_count', ['count' => $blocking['errors']]) }}</x-filament::badge>
        <span>{{ __('ingestion.affected_count', ['count' => $blocking['affectedRows']]) }}</span>
        <x-filament::link :href="ImportBatchResource::validationErrorsUrl($batch->id, $blocking['validation'])">{{ __('ingestion.view_errors') }}</x-filament::link>
    </div>
    @if ($blocking['batchCode'])
        @php($diagnostic = ValidationDiagnostic::from($blocking['batchCode']))
        <p>{{ $diagnostic->message() }} {{ Display::diagnosticGuidance($diagnostic) }}</p>
    @endif
    @if ($blocking['sample'])
        <p>{{ __('ingestion.error_sample') }}</p>
        <ul role="list" style="display:grid;gap:0.75rem">
            @foreach ($blocking['sample'] as $entry)
                <li>
                    <x-filament::link :href="ImportBatchResource::validationErrorsUrl($batch->id, $blocking['validation'], $entry['source_position'])">
                        {{ __('ingestion.source_row', ['position' => $entry['source_position']]) }}
                    </x-filament::link>
                    @foreach ($entry['issues'] as $issue)
                        <p>
                            @if (isset($fields[$issue['field']])) <strong>{{ $fields[$issue['field']] }}</strong> · @endif
                            {{ $issue['message'] }}
                            {{ Display::diagnosticGuidance(ValidationDiagnostic::from($issue['code']), $issue['field']) }}
                        </p>
                    @endforeach
                </li>
            @endforeach
        </ul>
    @endif
    @if ($blocking['truncated'])
        <p>{{ __('ingestion.truncated_errors') }}</p>
    @endif
</div>
