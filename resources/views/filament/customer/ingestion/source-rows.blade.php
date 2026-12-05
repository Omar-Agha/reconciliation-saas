@php
    use App\Filament\Customer\Resources\ImportBatchResource;
    $headers = array_column($batch->parser_metadata['header']['cells'] ?? [], 'value', 'column');
    $width = $batch->parser_metadata['column_count'] ?? 0;
@endphp
@if ($rows->isEmpty())
    <p>{{ __('No published rows on this page.') }}</p>
@else
    <div tabindex="0" role="region" aria-label="{{ __('Published source rows') }}" style="overflow:auto">
        <table style="width:max-content;min-width:100%;border-collapse:separate;border-spacing:0.75rem">
            <thead>
                <tr>
                    <th scope="col" style="text-align:start">{{ __('Source position') }}</th>
                    @for ($column = 1; $column <= $width; $column++)
                        <th scope="col" style="text-align:start;min-width:7rem;max-width:16rem;overflow-wrap:anywhere">
                            <span>{{ __('Column :position', ['position' => $column]) }}</span>
                            <br><small>{{ isset($headers[$column]) && $headers[$column] !== '' ? mb_strimwidth($headers[$column], 0, 120, '…') : __('Empty header') }}</small>
                        </th>
                    @endfor
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php
                        $positions = array_column($row->cells, null, 'column');
                        $rowIssues = $blocking['preview'][$row->id]['issues'] ?? [];
                        $affectedColumns = array_column($rowIssues, 'column');
                    @endphp
                    <tr>
                        <th scope="row" style="text-align:start;vertical-align:top">
                            {{ $row->source_position }}
                            @if ($rowIssues)
                                <div><x-filament::badge color="danger">{{ __('ingestion.blocking_count', ['count' => count($rowIssues)]) }}</x-filament::badge></div>
                                <x-filament::link :href="ImportBatchResource::validationErrorsUrl($batch->id, $blocking['validation'], $row->source_position)">
                                    {{ __('ingestion.view_errors') }}
                                </x-filament::link>
                            @endif
                        </th>
                        @for ($column = 1; $column <= $width; $column++)
                            @php($cell = $positions[$column] ?? null)
                            <td style="vertical-align:top;max-width:16rem;overflow-wrap:anywhere">
                                @if ($cell === null)
                                    <small>{{ __('Missing cell') }}</small>
                                @elseif ($cell['type'] === 'formula')
                                    <small>{{ __('Formula marker') }}</small>
                                @elseif ($cell['type'] === 'error')
                                    <small>{{ __('Spreadsheet error') }}</small> {{ $cell['value'] }}
                                @elseif ($cell['value'] === null || $cell['value'] === '')
                                    <small>{{ __('Empty cell') }}</small>
                                @else
                                    <span style="white-space:pre-wrap">{{ mb_strimwidth($cell['value'], 0, 200, '…') }}</span>
                                    <br><small>{{ __(\Illuminate\Support\Str::headline($cell['type'])) }}</small>
                                @endif
                                @if (in_array($column, $affectedColumns, true))
                                    <div><x-filament::badge color="danger" size="sm">{{ __('ingestion.field_error') }}</x-filament::badge></div>
                                @endif
                            </td>
                        @endfor
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p>{{ __('The preview shows up to ten rows per page. Long cell values are shortened here.') }}</p>
    @include('filament.customer.ingestion.pager', ['paginator' => $rows, 'label' => __('Source row pages')])
@endif
