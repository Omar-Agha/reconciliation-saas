@php
    use App\Filament\Customer\Ingestion\IngestionDisplay as Display;
    use App\Filament\Customer\Ingestion\MappingInputs;
    use App\Modules\Ingestion\Enums\ValidationDiagnostic;
@endphp
@if ($preview !== [])
    @php
        $rows = collect($preview['rows']);
        $fields = MappingInputs::fields();
        $primary = array_values(array_intersect(
            ['external_id', 'reference', 'transaction_date', 'amount', 'currency', 'direction'],
            [...$preview['fields'], 'transaction_date', 'amount', 'currency', 'direction'],
        ));
        $additional = array_values(array_diff($preview['fields'], $primary));
        $invalid = $rows->where('errors', '>', 0)->count();
        $warnings = $rows->sum('warnings');
        $diagnostics = $rows->flatMap(fn ($row) => array_map(
            fn ($issue) => $issue + ['position' => $row['position']], $row['issues'],
        ))->groupBy(fn ($issue) => $issue['code'].'|'.$issue['field'].'|'.$issue['column']);
    @endphp
    <x-filament::section :heading="__('Mapped sample')" compact>
        <div style="display:grid;gap:1rem">
            <p>{{ __('This sample is advisory. Full validation checks the entire file, including whether declared stable IDs repeat across rows.') }}</p>
            <dl style="display:flex;gap:1.5rem;flex-wrap:wrap">
                @foreach ([
                    __('Sample rows') => $rows->count(),
                    __('Valid sample rows') => $rows->count() - $invalid,
                    __('Invalid sample rows') => $invalid,
                    __('Blocking errors') => $rows->sum('errors'),
                ] + ($warnings ? [__('Warnings') => $warnings] : []) as $label => $count)
                    <div><dt>{{ $label }}</dt><dd><strong>{{ $count }}</strong></dd></div>
                @endforeach
            </dl>

            @if ($rows->isEmpty())
                <p>{{ __('There are no published data rows to preview.') }}</p>
            @else
                @include('filament.customer.ingestion.mapped-preview-table', ['columns' => $primary, 'showStatus' => true])
                @if ($additional !== [])
                    <details>
                        <summary style="cursor:pointer">{{ __('Additional mapped fields') }}</summary>
                        @include('filament.customer.ingestion.mapped-preview-table', ['columns' => $additional, 'showStatus' => false])
                    </details>
                @endif
            @endif

            @if ($diagnostics->isNotEmpty())
                <div style="display:grid;gap:0.75rem">
                    <h4><strong>{{ __('Sample diagnostics') }}</strong></h4>
                    @foreach ($diagnostics as $occurrences)
                        @php
                            $issue = $occurrences->first();
                            $diagnostic = ValidationDiagnostic::from($issue['code']);
                            $error = $issue['severity'] === 'error';
                        @endphp
                        <div>
                            <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap">
                                <x-filament::badge :color="$error ? 'danger' : 'warning'">{{ $error ? __('Blocking error') : __('Warning') }}</x-filament::badge>
                                @if ($issue['field']) <strong>{{ $fields[$issue['field']] }}</strong> @endif
                                <span>{{ trans_choice('Source row :rows|Source rows :rows', $occurrences->count(), ['rows' => $occurrences->pluck('position')->implode(', ')]) }}</span>
                            </div>
                            <p>{{ $diagnostic->message() }}</p>
                            @if ($guidance = Display::diagnosticGuidance($diagnostic, $issue['field']))
                                <p>{{ $guidance }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </x-filament::section>
@endif
