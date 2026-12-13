<div tabindex="0" role="region" aria-label="{{ $showStatus ? __('Mapped sample rows') : __('Additional mapped fields') }}" style="overflow:auto">
    <table style="min-width:100%;border-collapse:separate;border-spacing:0.75rem 0.5rem">
        <thead>
            <tr>
                <th scope="col" style="text-align:start">{{ __('Source row') }}</th>
                @foreach ($columns as $field)
                    <th scope="col" style="text-align:start">{{ $fields[$field] }}</th>
                @endforeach
                @if ($showStatus)<th scope="col" style="text-align:start">{{ __('Validation status') }}</th>@endif
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                @php($rejected = collect($row['issues'])->where('severity', 'error')->pluck('field')->all())
                <tr>
                    <th scope="row" style="text-align:start">{{ $row['position'] }}</th>
                    @foreach ($columns as $field)
                        @php($value = $row['values'][$field] ?? null)
                        <td style="max-width:12rem;overflow-wrap:anywhere;font-variant-numeric:tabular-nums">
                            @if (in_array($field, $rejected, true))
                                {{ __('Invalid') }}
                            @elseif ($value !== null)
                                {{ mb_strimwidth(is_array($value) ? (string) $value['value'] : ($field === 'direction' ? \App\Filament\Customer\Ingestion\IngestionDisplay::direction($value) : (string) $value), 0, 90, '…') }}
                            @elseif (in_array($field, $unmapped ?? [], true))
                                {{ __('ingestion.mapping_unmapped') }}
                            @elseif (in_array($field, $row['missing'], true))
                                {{ __('ingestion.sample_value_missing') }}
                            @elseif ( in_array($field, ['transaction_date', 'amount', 'currency', 'direction'], true))
                                {{ __('Unavailable') }}
                            @else
                                {{ __('Empty') }}
                            @endif
                        </td>
                    @endforeach
                    @if ($showStatus)
                        <td>
                            <x-filament::badge :color="$row['errors'] ? 'danger' : ($row['warnings'] ? 'warning' : 'success')">
                                {{ $row['errors'] ? __('Invalid') : ($row['warnings'] ? __('Valid with warnings') : __('Valid')) }}
                            </x-filament::badge>
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
