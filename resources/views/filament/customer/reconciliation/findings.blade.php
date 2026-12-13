@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    use App\Modules\Reconciliation\Matching\CompetitorBlocker;
    use App\Modules\Reconciliation\Runs\CapturedInput;
    use App\Modules\Transactions\Enums\EligibilityReason;
    $url = ReconciliationRunResource::getUrl('findings', ['record' => $runId]);
@endphp
<x-filament-panels::page>
    <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $runId])">{{ __('reconciliation.back_run') }}</x-filament::link>
    @if (! $ready)
        <p>{{ __('reconciliation.findings_pending') }}</p>
    @else
        <form method="get" action="{{ $url }}" style="display:flex;flex-wrap:wrap;align-items:end;gap:0.75rem">
            <label style="display:grid;gap:0.25rem">
                {{ __('reconciliation.side') }}
                <x-filament::input.wrapper><x-filament::input.select name="side">
                    <option value="left" @selected($selectedSide->value === 'left')>{{ __('reconciliation.left_source') }}</option>
                    <option value="right" @selected($selectedSide->value === 'right')>{{ __('reconciliation.right_source') }}</option>
                </x-filament::input.select></x-filament::input.wrapper>
            </label>
            <label style="display:grid;gap:0.25rem">
                {{ __('reconciliation.outcome') }}
                <x-filament::input.wrapper><x-filament::input.select name="outcome">
                    <option value="">{{ __('reconciliation.all_outcomes') }}</option>
                    @foreach ($options as $key => $label)
                        <option value="{{ $key }}" @selected($selectedOutcome === $key)>{{ $label }}</option>
                    @endforeach
                </x-filament::input.select></x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit">{{ __('reconciliation.filter') }}</x-filament::button>
        </form>
        @if ($selected !== null)
            <x-filament::section :heading="__('reconciliation.finding_detail')">
                <p>{{ __('reconciliation.outcomes.' . $selected->outcome) }} · {{ $sourceName }} · <bdi dir="ltr">{{ $selected->civil_date }}</bdi></p>
                <p>{{ __('reconciliation.amount') }} <bdi dir="ltr">{{ Display::amount((string) $selected->amount_minor, $selected->currency_scale, $selected->currency_code) }}</bdi></p>
                @if ($selected->reference_ambiguous)
                    <p>{{ __('reconciliation.reference_ambiguous') }}</p>
                @endif
                @if (($selected->blockers & CompetitorBlocker::OutsideReportingScope->value) !== 0)
                    <p>{{ __('reconciliation.outside_period') }}</p>
                @endif
                @foreach (EligibilityReason::cases() as $reason)
                    @if (($selected->ineligibility_mask & CapturedInput::reasonMask([$reason])) !== 0)
                        <p>{{ __('reconciliation.reason.' . $reason->value) }}</p>
                    @endif
                @endforeach
                @if ($selected->counterpart_id !== null)
                    <p>{{ __('reconciliation.counterpart') }} <bdi dir="ltr">{{ $selected->counterpart_date }}</bdi>
                        · <bdi dir="ltr">{{ Display::amount((string) $selected->counterpart_minor, $selected->counterpart_scale, $selected->counterpart_currency) }}</bdi></p>
                    <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $selected->counterpart_id])">{{ __('reconciliation.counterpart_transaction') }}</x-filament::link>
                @endif
                @if ($selected->delta_minor !== null)
                    <p>{{ __('reconciliation.signed_difference') }} <bdi dir="ltr">{{ Display::amount((string) $selected->delta_minor, $selected->currency_scale, $selected->currency_code) }}</bdi></p>
                @endif
                @if ($selected->applied_match_id !== null)
                    <x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $selected->applied_match_id])">{{ __('reconciliation.match') }}</x-filament::link>
                @endif
                @php $samples = json_decode($selected->samples, true, flags: JSON_THROW_ON_ERROR); @endphp
                @if ($samples !== [])
                    <p style="margin-block-start:0.5rem">{{ __('reconciliation.candidate_samples') }}</p>
                    <div style="display:flex;flex-wrap:wrap;gap:0.75rem">
                        @foreach ($samples as $candidate)
                            <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $candidate])">{{ __('reconciliation.sample_number', ['number' => $loop->iteration]) }}</x-filament::link>
                        @endforeach
                    </div>
                @endif
            </x-filament::section>
        @endif
        <x-filament::section :heading="$sourceName">
            @if ($findings->isEmpty())
                <p>{{ __('reconciliation.no_findings') }}</p>
            @else
                <div style="overflow-x:auto;max-inline-size:100%" tabindex="0" role="region" aria-label="{{ __('reconciliation.findings') }}">
                    <table style="inline-size:100%;text-align:start;font-size:0.875rem">
                        <caption class="sr-only">{{ __('reconciliation.findings') }}</caption>
                        <thead><tr class="text-start">
                            @foreach (['date', 'amount', 'reference', 'outcome', 'transaction'] as $name)
                                <th scope="col" style="padding:0.5rem 0.75rem;text-align:start">{{ __('reconciliation.' . $name) }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($findings as $finding)
                                <tr style="border-block-start:1px solid color-mix(in srgb,currentColor 14%,transparent)">
                                    <td style="white-space:nowrap;padding:0.5rem 0.75rem"><bdi dir="ltr">{{ $finding->civil_date }}</bdi></td>
                                    <td style="white-space:nowrap;padding:0.5rem 0.75rem"><bdi dir="ltr">{{ Display::amount((string) $finding->amount_minor, $finding->currency_scale, $finding->currency_code) }}</bdi></td>
                                    <td style="padding:0.5rem 0.75rem"><bdi>{{ $finding->reference_value ?? '—' }}</bdi></td>
                                    <td style="padding:0.5rem 0.75rem"><x-filament::link :href="request()->fullUrlWithQuery(['finding' => $finding->transaction_id])">{{ __('reconciliation.outcomes.' . $finding->outcome) }}</x-filament::link></td>
                                    <td style="padding:0.5rem 0.75rem"><x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $finding->transaction_id])">{{ __('reconciliation.transaction') }}</x-filament::link></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <nav aria-label="{{ __('reconciliation.findings') }}" style="margin-block-start:1rem;display:flex;gap:1rem">
                    @if ($findings->previousPageUrl())
                        <x-filament::link :href="$findings->previousPageUrl()">{{ __('reconciliation.previous') }}</x-filament::link>
                    @endif
                    @if ($findings->nextPageUrl())
                        <x-filament::link :href="$findings->nextPageUrl()">{{ __('reconciliation.next') }}</x-filament::link>
                    @endif
                </nav>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
