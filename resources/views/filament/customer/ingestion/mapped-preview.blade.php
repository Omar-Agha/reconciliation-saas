@if ($preview !== [])
    <x-filament::section :heading="__('Mapped sample')" compact>
        <p>{{ __('This sample is advisory. Full validation checks every row and repeated stable IDs.') }}</p>
        @foreach ($preview as $row)
            <div style="margin-top:0.75rem">
                <strong>{{ __('Row :row', ['row' => $row['position']]) }}</strong> · {{ trans_choice(':count blocking error|:count blocking errors', $row['errors']) }}
                <dl style="display:flex;gap:0.75rem;flex-wrap:wrap">
                    @foreach ($row['values'] as $field => $value)
                        <div><dt>{{ \App\Filament\Customer\Ingestion\MappingInputs::fields()[$field] ?? $field }}</dt>
                            <dd>{{ mb_strimwidth(is_array($value) ? (string) ($value['value'] ?? '') : (string) $value, 0, 150, '…') }}</dd></div>
                    @endforeach
                </dl>
            </div>
        @endforeach
    </x-filament::section>
@endif
