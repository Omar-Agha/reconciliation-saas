@php
    use App\Filament\Customer\Reconciliation\Display;
    $financialSides = ['left' => $leftName, 'right' => $rightName];
    $fullBreakdown = $fullBreakdown ?? false;
@endphp
@foreach ($report->comparison() as $comparison)
    @php
        $code = $comparison['currency'];
        $scale = $comparison['scale'];
        $unitLabel = $code.' · '.__('reconciliation.scale', ['scale' => $scale]);
        $outcomes = $comparison['outcomes'];
        $units = $comparison['sides'];
        $rows = ['accepted' => __('reconciliation.outcomes.accepted'), 'already_reconciled' => __('reconciliation.outcomes.already_reconciled')];
        if ($fullBreakdown) {
            foreach (array_diff(array_keys($outcomes), array_keys($rows)) as $label) {
                $rows[$label] = __('reconciliation.outcomes.'.$label);
            }
        }
        $rows += ['unresolved_total' => __($fullBreakdown ? 'reconciliation.unresolved_subtotal' : 'reconciliation.unresolved_total'), 'admitted_total' => __('reconciliation.admitted_total')];
    @endphp
    <x-filament::section :heading="$unitLabel" compact>
        <div tabindex="0" role="region" aria-label="{{ $unitLabel }}" style="overflow:auto">
            <table style="inline-size:100%;border-spacing:0;border-collapse:collapse;font-variant-numeric:tabular-nums">
                <thead>
                    <tr style="border-block-end:1px solid color-mix(in srgb,currentColor 22%,transparent)">
                        <th scope="col" rowspan="2" style="text-align:start;padding:0.5rem">{{ __('reconciliation.outcome') }}</th>
                        @foreach ($financialSides as $name)
                            <th scope="colgroup" colspan="2" style="text-align:start;padding:0.5rem;border-inline-start:1px solid color-mix(in srgb,currentColor 16%,transparent)">{{ $name }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($financialSides as $name)
                            <th scope="col" style="text-align:end;padding:0.5rem">{{ __('reconciliation.records') }}</th>
                            <th scope="col" style="text-align:end;padding:0.5rem">{{ __('reconciliation.amount') }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $outcome => $label)
                        <tr style="{{ match ($outcome) {
                            'unresolved_total' => 'border-block-start:2px solid color-mix(in srgb,currentColor 22%,transparent);background:color-mix(in srgb,currentColor 4%,transparent);font-weight:600',
                            'admitted_total' => 'border-block-start:2px solid color-mix(in srgb,currentColor 32%,transparent);background:color-mix(in srgb,currentColor 7%,transparent);font-weight:700',
                            'accepted' => 'border-block-start:1px solid color-mix(in srgb,currentColor 14%,transparent);font-weight:650',
                            default => 'border-block-start:1px solid color-mix(in srgb,currentColor 14%,transparent)',
                        } }}">
                            <th scope="row" style="text-align:start;padding:0.55rem 0.5rem">{{ $label }}</th>
                            @foreach ($financialSides as $side => $name)
                                @php
                                    [$records, $minor] = match ($outcome) {
                                        'unresolved_total' => [$units[$side]['unresolved'] ?? 0, $units[$side]['unresolved_minor'] ?? '0'],
                                        'admitted_total' => [$units[$side]['admitted'] ?? 0, $units[$side]['primary_minor'] ?? '0'],
                                        default => [$outcomes[$outcome][$side]['records'] ?? 0, $outcomes[$outcome][$side]['primary_minor'] ?? '0'],
                                    };
                                @endphp
                                <td style="text-align:end;padding:0.5rem">{{ number_format($records) }}</td>
                                <td style="text-align:end;padding:0.5rem;white-space:nowrap"><bdi>{{ Display::amount($minor, $scale, $code, groupThousands: true) }}</bdi></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (($units['left']['discrepancies'] ?? 0) > 0)
            <p style="margin-block-start:0.75rem">
                <strong>{{ __('reconciliation.pair_count') }} {{ number_format($units['left']['discrepancies']) }}</strong>
                · {{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}
                <bdi>{{ Display::amount($units['left']['signed_delta_minor'], $scale, $code, groupThousands: true) }}</bdi>
            </p>
        @endif
    </x-filament::section>
@endforeach
