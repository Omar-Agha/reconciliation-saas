@php
    use App\Filament\Customer\Reconciliation\Display;
    use App\Filament\Customer\Resources\ExceptionCaseResource;
    use App\Filament\Customer\Resources\FinancialTransactionResource;
    use App\Filament\Customer\Resources\ReconciliationMatchResource;
    use App\Filament\Customer\Resources\ReconciliationRunResource;
    use App\Modules\Reconciliation\Runs\RunSide;
    $url = ReconciliationRunResource::getUrl('findings', ['record' => $runId]);
@endphp
<x-filament-panels::page>
    <nav aria-label="{{ __('reconciliation.run_navigation') }}" style="display:flex;flex-wrap:wrap;gap:1rem">
        <x-filament::link :href="ReconciliationRunResource::getUrl('view', ['record' => $runId])">{{ __('reconciliation.run_overview') }}</x-filament::link>
        @if ($published)
            <x-filament::link :href="ReconciliationRunResource::getUrl('summary', ['record' => $runId])">{{ __('reconciliation.report') }}</x-filament::link>
        @endif
    </nav>
    @if (! $ready)
        <p>{{ __('reconciliation.findings_pending') }}</p>
    @else
        <form method="get" action="{{ $url }}" style="display:flex;flex-wrap:wrap;align-items:end;gap:0.75rem">
            <label style="display:grid;gap:0.25rem">
                {{ __('reconciliation.side') }}
                <x-filament::input.wrapper><x-filament::input.select name="side">
                    <option value="left" @selected($selectedSide->value === 'left')>{{ $leftName }}</option>
                    <option value="right" @selected($selectedSide->value === 'right')>{{ $rightName }}</option>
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
        @if ($details !== null)
            @include('filament.customer.reconciliation.finding-detail')
            @if ($reviewable)
                @include('filament.customer.exceptions.intake')
            @endif
        @endif
        <x-filament::section :heading="$sourceName">
            @if ($findings->isEmpty())
                <p>{{ __('reconciliation.no_findings') }}</p>
            @else
                <p style="margin-block-end:0.75rem">{{ __('reconciliation.finding_scope') }}</p>
                <style>
                    .finding-results .finding-label { display:none }
                    @container findings (width < 46rem) {
                        .finding-results thead { position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden }
                        .finding-results :is(table,tbody,tr,td) { display:block }
                        .finding-results td { overflow-wrap:anywhere;white-space:normal !important }
                        .finding-results .finding-label { display:block;font-weight:600 }
                    }
                </style>
                <div class="finding-results" style="container:findings / inline-size;overflow-x:auto;max-inline-size:100%" tabindex="0" role="region" aria-label="{{ __('reconciliation.findings') }}">
                    <table style="inline-size:100%;text-align:start;font-size:0.875rem">
                        <caption class="sr-only">{{ __('reconciliation.findings') }}</caption>
                        <thead><tr class="text-start">
                            @foreach ([__('reconciliation.reference'), $leftName, $rightName, __('reconciliation.difference'), __('reconciliation.outcome')] as $name)
                                <th scope="col" style="padding:0.5rem 0.75rem;text-align:start">{{ $name }}
                                    @if ($loop->iteration === 4)
                                        <span style="display:block;font-weight:400">{{ __('reconciliation.difference_order', ['left' => $leftName, 'right' => $rightName]) }}</span>
                                    @endif
                                </th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($findings as $result)
                                @php
                                    $own = [$result->transaction_id, $result->civil_date, $result->amount_minor, $result->currency_scale, $result->currency_code];
                                    $mate = [$result->counterpart_id, $result->counterpart_date, $result->counterpart_minor, $result->counterpart_scale, $result->counterpart_currency];
                                @endphp
                                <tr style="border-block-start:1px solid color-mix(in srgb,currentColor 14%,transparent)">
                                    <td style="padding:0.5rem 0.75rem;overflow-wrap:anywhere"><span class="finding-label" aria-hidden="true">{{ __('reconciliation.reference') }}</span><bdi>{{ $result->reference_value ?? ($result->reference_ambiguous ? __('transactions.ambiguous') : __('transactions.missing')) }}</bdi></td>
                                    @foreach ($selectedSide === RunSide::Left ? [$own, $mate] : [$mate, $own] as [$transactionId, $date, $minor, $scale, $code])
                                        <td style="padding:0.5rem 0.75rem;white-space:nowrap">
                                            <span class="finding-label" aria-hidden="true">{{ $loop->first ? $leftName : $rightName }}</span>
                                            @if ($transactionId !== null)
                                                <x-filament::link :href="FinancialTransactionResource::getUrl('view', ['record' => $transactionId])"><bdi>{{ Display::amount((string) $minor, $scale, $code) }}</bdi></x-filament::link>
                                                <div><bdi>{{ $date }}</bdi></div>
                                            @else
                                                <span aria-label="{{ __('reconciliation.no_established_counterpart') }}">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td style="padding:0.5rem 0.75rem;white-space:nowrap">
                                        <span class="finding-label" aria-hidden="true">{{ __('reconciliation.delta_orientation', ['left' => $leftName, 'right' => $rightName]) }}</span>
                                        @if ($result->delta_minor !== null)
                                            <bdi dir="ltr">{{ Display::amount((string) $result->delta_minor, $result->currency_scale, $result->currency_code) }}</bdi>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td style="padding:0.5rem 0.75rem">
                                        <x-filament::link :href="request()->fullUrlWithQuery(['finding' => $result->transaction_id])"><x-filament::badge :color="Display::outcomeColor($result->outcome)">
                                            <span style="text-decoration:underline;text-underline-offset:0.15em">{{ __('reconciliation.outcomes.' . $result->outcome) }}</span>
                                        </x-filament::badge></x-filament::link>
                                        @php($investigation = $reviews[$result->transaction_id] ?? $matchReviews[$result->applied_match_id ?? $result->previous_match_id] ?? null)
                                        @if ($investigation)
                                            <div>{{ __('exceptions.states.'.$investigation->status->value) }}</div>
                                            <x-filament::link :href="ExceptionCaseResource::getUrl('view', ['record' => $investigation, 'occurrence' => $investigation->attached_id])">
                                                {{ __('exceptions.view_case', ['id' => $investigation->id]) }}
                                            </x-filament::link>
                                            @if ($investigation->attached_id)
                                                <div>{{ __('exceptions.attached') }}</div>
                                            @endif
                                        @elseif ($mayReview && in_array($result->outcome, ['unmatched', 'ambiguous', 'search_incomplete', 'ineligible', 'discrepancy', 'eligibility_changed', 'required_reference_changed', 'allocation_unavailable'], true))
                                            <div>{{ __('exceptions.unopened') }}</div>
                                        @endif
                                        @if ($result->previous_match_id)
                                            <div><x-filament::link :href="ReconciliationMatchResource::getUrl('view', ['record' => $result->previous_match_id])">{{ __('reconciliation.previous_match_link') }}</x-filament::link></div>
                                        @endif
                                    </td>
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
